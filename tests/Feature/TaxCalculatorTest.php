<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Database\Seeders\TaxCodeSeeder;
use ESolution\LaravelAccounting\Exceptions\TaxCodeNotFoundException;
use ESolution\LaravelAccounting\Facades\Accounting;
use ESolution\LaravelAccounting\Models\TaxCode;
use ESolution\LaravelAccounting\Services\TaxService;
use ESolution\LaravelAccounting\Support\Coa\CoaTemplate;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;

/** Exact-number tax calculator cases (compliance reference §3, §5.10). */
class TaxCalculatorTest extends TestCase
{
    use RefreshDatabase;

    private TaxService $tax;

    protected function setUp(): void
    {
        parent::setUp();
        (new TaxCodeSeeder)->run();
        $this->tax = Accounting::tax();
    }

    public function test_ppn_umum_11_12_matches_the_compliance_example(): void
    {
        $r = $this->tax->ppn('1000000', 'PPN_UMUM', '2026-03-10');

        $this->assertSame(['1000000.00', '916667.00', '12', '110000.00', '04', '1110000.00'], [$r['dpp'], $r['dpp_nilai_lain'], $r['rate'], $r['ppn'], $r['kode_transaksi'], $r['total']]);
        $this->assertTrue($r['ppn_creditable']);
        $this->assertFalse($r['collected_by_buyer']);
    }

    public function test_dpp_nilai_lain_and_ppn_are_rounded_to_whole_rupiah(): void
    {
        // 11/12 x 1.000.005 = 916.671,25 -> 916.671; 12% = 110.000,52 -> 110.001
        $r = $this->tax->ppn('1000005', 'PPN_UMUM', '2026-01-01');
        $this->assertSame(['916671.00', '110001.00'], [$r['dpp_nilai_lain'], $r['ppn']]);

        // 11/12 x 18 = 16,5: half_up -> 17, half_down -> 16
        $this->assertSame('17.00', $this->tax->ppn('18', 'PPN_UMUM', '2026-01-01')['dpp_nilai_lain']);
        config()->set('accounting.tax.rounding', 'half_down');
        $this->assertSame('16.00', $this->tax->ppn('18', 'PPN_UMUM', '2026-01-01')['dpp_nilai_lain']);
    }

    public function test_rounding_modes(): void
    {
        $this->assertSame(['11.00', '10.00', '-11.00', '0.00'], [$this->tax->round('10.50'), $this->tax->round('10.49'), $this->tax->round('-10.50'), $this->tax->round('0.4')]);
        config()->set('accounting.tax.rounding', 'half_down');
        $this->assertSame(['10.00', '11.00'], [$this->tax->round('10.50'), $this->tax->round('10.51')]);
        config()->set('accounting.tax.rounding', 'down');
        $this->assertSame('10.00', $this->tax->round('10.99'));
        config()->set('accounting.tax.rounding', 'up');
        $this->assertSame(['11.00', '10.00'], [$this->tax->round('10.01'), $this->tax->round('10.00')]);
        $this->assertSame('48722000.00', $this->tax->floorThousand('48722999.99'));
    }

    public function test_date_effective_selection_picks_the_version_in_force(): void
    {
        $before = $this->tax->ppn('1000000', 'PPN_UMUM', '2024-12-31');
        $this->assertSame(['11', null, '110000.00', '01'], [$before['rate'], $before['dpp_nilai_lain'], $before['ppn'], $before['kode_transaksi']]);

        // Luxury goods: January 2025 transition at 11/12, full price from 1 Feb 2025.
        $this->assertSame(['916667.00', '110000.00'], array_values(array_intersect_key($this->tax->ppn('1000000', 'PPN_MEWAH', '2025-01-31'), array_flip(['dpp_nilai_lain', 'ppn']))));
        $lux = $this->tax->ppn('1000000', 'PPN_MEWAH', '2025-02-01', ['ppnbm_rate' => 20]);
        $this->assertSame(['1000000.00', '120000.00', '200000.00', '1320000.00'], [$lux['dpp_nilai_lain'], $lux['ppn'], $lux['ppnbm'], $lux['total']]);

        $this->expectException(TaxCodeNotFoundException::class);
        $this->tax->ppn('1000000', 'PPN_UMUM', '2021-06-01');
    }

    public function test_special_ppn_schemes(): void
    {
        $nl = $this->tax->ppn('50000000', 'PPN_NILAI_LAIN_KHUSUS', '2026-01-01', ['dpp_ratio' => '10/100']);
        $this->assertSame(['5000000.00', '600000.00'], [$nl['dpp_nilai_lain'], $nl['ppn']]);

        $fixed = $this->tax->ppn('2000000', 'PPN_BESARAN_TERTENTU', '2026-01-01', ['rate' => '1.1']);
        $this->assertSame([null, '22000.00', '05'], [$fixed['dpp_nilai_lain'], $fixed['ppn'], $fixed['kode_transaksi']]);

        $exempt = $this->tax->ppn('1000000', 'PPN_DIBEBASKAN', '2026-01-01');
        $this->assertSame(['110000.00', '0.00', '1000000.00', '08'], [$exempt['ppn'], $exempt['ppn_collected'], $exempt['total'], $exempt['kode_transaksi']]);
        $this->assertFalse($exempt['ppn_creditable']);
        $this->assertTrue($this->tax->ppn('1000000', 'PPN_TIDAK_DIPUNGUT', '2026-01-01')['ppn_creditable']);
        $this->assertTrue($this->tax->ppn('1000000', 'PPN_PEMUNGUT_PEMERINTAH', '2026-01-01')['collected_by_buyer']);

        config()->set('accounting.tax.ppn_umum_kode_transaksi', '01');
        $this->assertSame('01', $this->tax->ppn('1000000', 'PPN_UMUM', '2026-01-01')['kode_transaksi']);
    }

    public function test_withholding_rates_and_no_npwp_surcharges(): void
    {
        $this->assertSame('200000.00', $this->tax->withholding('PPH23_JASA_TEKNIK', '10000000', true, '2026-01-01')['amount']);
        $noNpwp = $this->tax->withholding('PPH23_JASA_TEKNIK', '10000000', false, '2026-01-01');
        $this->assertSame(['400000.00', '4', '24-104-01'], [$noNpwp['amount'], $noNpwp['effective_rate'], $noNpwp['coretax_object_code']]);

        // Final PPh 4(2): no surcharge
        $this->assertSame('2500000.00', $this->tax->withholding('PPH42_SEWA_TANAH_BANGUNAN', '25000000', false, '2026-01-01')['amount']);
        $this->assertSame('437500.00', $this->tax->withholding('PPH42_KONSTRUKSI_KECIL', '25000000', true, '2026-01-01')['amount']);
        // PPh 15: 2,64% x 12.345.678 = 325.925,90 -> 325.926
        $this->assertSame('325926.00', $this->tax->withholding('PPH15_PELAYARAN_PENERBANGAN_LN', '12345678', true, '2026-01-01')['amount']);
        // PPh 22 bendahara without NPWP: 1,5% x 2 = 3%
        $this->assertSame('300000.00', $this->tax->withholding('PPH22_BENDAHARA', '10000000', false, '2026-01-01')['amount']);
        // PPh 26: 20%, treaty rate with an SKD
        $this->assertSame('2000000.00', $this->tax->withholding('PPH26_ROYALTI', '10000000', true, '2026-01-01')['amount']);
        $this->assertSame('1000000.00', $this->tax->withholding('PPH26_ROYALTI', '10000000', true, '2026-01-01', ['rate' => '10', 'facility_code' => 'SKD-2026-1'])['amount']);

        $this->expectException(InvalidArgumentException::class);
        $this->tax->withholding('PPH26_ROYALTI', '10000000', true, '2026-01-01', ['rate' => '10']);
    }

    public function test_pph21_non_employee_uses_progressive_rates_on_half_the_gross(): void
    {
        $r = $this->tax->withholding('PPH21_BUKAN_PEGAWAI', '10000000', true, '2026-01-01');
        $this->assertSame(['5000000.00', '250000.00'], [$r['base'], $r['amount']]);
        $this->assertSame('300000.00', $this->tax->withholding('PPH21_BUKAN_PEGAWAI', '10000000', false, '2026-01-01')['amount']);
        // base 100.000.000: 60 jt x 5% + 40 jt x 15% = 9.000.000
        $this->assertSame('9000000.00', $this->tax->withholding('PPH21_BUKAN_PEGAWAI', '200000000', true, '2026-01-01')['amount']);
    }

    public function test_pph21_ter_monthly_categories_and_boundaries(): void
    {
        $this->assertSame(['A', '2', '200000.00'], $this->pick($this->tax->pph21Monthly('10000000', 'TK/0', true, '2026-05-01'), ['category', 'rate', 'amount']));
        $this->assertSame(['B', '1.5', '150000.00'], $this->pick($this->tax->pph21Monthly('10000000', 'K/1', true, '2026-05-01'), ['category', 'rate', 'amount']));
        $this->assertSame(['C', '1.5', '150000.00'], $this->pick($this->tax->pph21Monthly('10000000', 'K/3', true, '2026-05-01'), ['category', 'rate', 'amount']));
        $this->assertSame('240000.00', $this->tax->pph21Monthly('10000000', 'TK/0', false, '2026-05-01')['amount']);
        $this->assertSame('0.00', $this->tax->pph21Monthly('5400000', 'TK/0', true, '2026-05-01')['amount']);
        $this->assertSame('13500.00', $this->tax->pph21Monthly('5400001', 'TK/0', true, '2026-05-01')['amount']);
        $this->assertSame(['A', 'A', 'B', 'B', 'C'], array_map(fn ($s) => $this->tax->terCategory($s), ['TK/1', 'K/0', 'TK/2', 'K/2', 'K/3']));
    }

    public function test_pph21_daily(): void
    {
        $this->assertSame('0.00', $this->tax->pph21Daily('450000', true, '2026-01-01')['amount']);
        $this->assertSame('5000.00', $this->tax->pph21Daily('1000000', true, '2026-01-01')['amount']);
        $above = $this->tax->pph21Daily('3000000', true, '2026-01-01');
        // Above Rp2.500.000/day: Ps. 17 on 50% of the daily gross (PMK 168/2023 Ps. 12(2)(b)): 5% x 1.500.000.
        $this->assertSame(['75000.00', '2.5', '21-100-30'], [$above['amount'], $above['rate'], $above['coretax_object_code']]);
    }

    public function test_pph21_december_true_up_rounds_pkp_down_to_thousands(): void
    {
        $r = $this->tax->pph21Annual(['gross' => '120000000', 'ptkp_status' => 'TK/0', 'withheld' => '2200000', 'date' => '2026-12-31']);
        $this->assertSame(['6000000.00', '114000000.00', '54000000.00', '60000000.00', '3000000.00', '800000.00'], $this->pick($r, ['biaya_jabatan', 'neto', 'ptkp', 'pkp', 'annual_tax', 'last_masa_amount']));

        // K/2: PTKP 67,5 jt; neto 116.222.222 -> PKP 48.722.222 -> 48.722.000; 5% = 2.436.100; over-withheld 63.900
        $r = $this->tax->pph21Annual(['gross' => '123456789', 'pension_contribution' => '1234567', 'ptkp_status' => 'K/2', 'withheld' => '2500000', 'date' => '2026-12-31']);
        $this->assertSame(['67500000.00', '48722000.00', '2436100.00', '-63900.00'], $this->pick($r, ['ptkp', 'pkp', 'annual_tax', 'last_masa_amount']));

        // Leaver after 6 months: biaya jabatan capped at 6 x 500.000; no NPWP +20%
        $r = $this->tax->pph21Annual(['gross' => '90000000', 'ptkp_status' => 'TK/0', 'months' => 6, 'has_npwp' => false, 'date' => '2026-06-30']);
        $this->assertSame(['3000000.00', '33000000.00', '1980000.00'], $this->pick($r, ['biaya_jabatan', 'pkp', 'annual_tax']));
    }

    public function test_corporate_income_tax_with_article_31e(): void
    {
        $this->assertSame(['1000000000.00', '110000000.00'], $this->pick($this->tax->corporateIncomeTax('1000000500', '4000000000', '2026-12-31'), ['pkp', 'amount']));
        $mid = $this->tax->corporateIncomeTax('1000000000', '10000000000', '2026-12-31');
        $this->assertSame(['480000000.00', '520000000.00', '52800000.00', '114400000.00', '167200000.00'], $this->pick($mid, ['pkp_facility', 'pkp_non_facility', 'tax_facility', 'tax_non_facility', 'amount']));
        $this->assertSame('220000000.00', $this->tax->corporateIncomeTax('1000000000', '60000000000', '2026-12-31')['amount']);
        $this->assertSame('220000000.00', $this->tax->corporateIncomeTax('1000000000', '4000000000', '2026-12-31', false)['amount']);
    }

    public function test_pph25_and_deferred_tax(): void
    {
        $this->assertSame('8000000.00', $this->tax->pph25Installment('120000000', '24000000'));
        $this->assertSame('0.00', $this->tax->pph25Installment('1000000', '5000000'));
        $this->assertSame('220000.00', $this->tax->deferredTax('1000000', '2026-12-31'));
        $this->assertSame('-110000.00', $this->tax->deferredTax('-500000', '2026-12-31'));
    }

    public function test_seed_is_insert_missing_and_every_code_is_named_and_mapped(): void
    {
        $count = TaxCode::query()->count();
        TaxCode::query()->where('code', 'PPH23_JASA_TEKNIK')->update(['name' => 'Custom']);
        (new TaxCodeSeeder)->run();
        $this->assertSame($count, TaxCode::query()->count());
        $this->assertSame('Custom', TaxCode::query()->where('code', 'PPH23_JASA_TEKNIK')->value('name'));

        $roles = array_keys(CoaTemplate::data('roles'));
        foreach (TaxCodeSeeder::rows('id') as $row) {
            foreach (['id', 'en'] as $locale) {
                $this->assertNotSame('accounting::tax.codes.'.$row['code'], __('accounting::tax.codes.'.$row['code'], [], $locale), "{$row['code']} has no {$locale} name");
            }
            foreach (['gl_role', 'gl_role_input'] as $field) {
                $this->assertTrue($row[$field] === null || in_array($row[$field], $roles, true), "{$row['code']} {$field} {$row[$field]} is not a role");
            }
            $this->assertNotEmpty($row['source'], "{$row['code']} cites no source");
        }
    }

    private function pick(array $result, array $keys): array
    {
        return array_map(fn ($k) => $result[$k], $keys);
    }
}
