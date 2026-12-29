<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Database\Seeders\AccountingSeeder;
use ESolution\LaravelAccounting\Facades\Accounting;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\AuditLog;
use ESolution\LaravelAccounting\Models\TaxCode;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;

/** Tax reports, tax calendar, tax code API, permissions and CSV export. */
class TaxReportsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        (new AccountingSeeder)->withOptions(['industry' => 'dagang', 'entity' => 'pt', 'tier' => 'sak_ep', 'locale' => 'id'])->run();
    }

    private function seedMarch(): void
    {
        $post = Accounting::taxPosting();
        $post->salesWithPpn(['trx_date' => '2026-03-10', 'price' => 2000000, 'document_number' => '04002600000000001']);
        $post->salesWithPpn(['trx_date' => '2026-03-11', 'price' => 1000000, 'tax_code' => 'PPN_PEMUNGUT_LAINNYA']);
        $post->salesReturn(['trx_date' => '2026-03-20', 'price' => 200000, 'reference_document_number' => '04002600000000001', 'document_number' => 'NR-1']);
        $post->purchaseWithPpn(['trx_date' => '2026-03-12', 'price' => 500000, 'withholding' => ['tax_code' => 'PPH23_JASA_TEKNIK', 'document_number' => 'BP-1'], 'counterparty' => ['name' => '=HYPERLINK("x")', 'npwp' => '0987654321098000']]);
        $post->purchaseWithPpn(['trx_date' => '2026-03-13', 'price' => 400000, 'creditable' => false]);
        $post->vendorPaymentWithholding(['trx_date' => '2026-03-15', 'amount' => 10000000, 'withholding' => ['tax_code' => 'PPH42_SEWA_TANAH_BANGUNAN', 'gross' => 10000000, 'document_number' => 'BP-2']]);
        $post->customerPaymentWithholding(['trx_date' => '2026-03-20', 'amount' => 5000000, 'withholding' => ['tax_code' => 'PPH23_JASA_TEKNIK', 'document_number' => 'BP-9']]);
    }

    public function test_rekap_ppn_masa_sections_and_netting(): void
    {
        $this->seedMarch();
        $report = Accounting::taxReports()->ppnMasa('2026-03');

        $rows = collect($report['rows'])->map(fn ($r) => [$r['section_key'], $r['kode_transaksi'], $r['dpp'], $r['dpp_nilai_lain'], $r['ppn']])->all();
        $this->assertSame([
            ['keluaran', '03', '1000000.00', '916667.00', '110000.00'],
            ['keluaran', '04', '2000000.00', '1833333.00', '220000.00'],
            ['retur_keluaran', '04', '200000.00', '183333.00', '22000.00'],
            ['masukan', '04', '500000.00', '458333.00', '55000.00'],
            ['masukan_tidak_dikreditkan', '04', '400000.00', '366667.00', '44000.00'],
        ], $rows);
        $this->assertSame(['330000.00', '22000.00', '308000.00', '110000.00', '55000.00', '143000.00'], array_values(array_intersect_key($report['totals'], array_flip(['keluaran', 'retur_keluaran', 'keluaran_net', 'dipungut_pemungut_net', 'masukan_net', 'kurang_lebih_bayar']))));
    }

    public function test_rekap_pph_and_bupot_register(): void
    {
        $this->seedMarch();
        $pph = Accounting::taxReports()->pphMasa('2026-03');
        $this->assertSame([['pph23', '24-104-01', '500000.00', '10000.00'], ['pph4_2', '28-403-02', '10000000.00', '1000000.00']], collect($pph['rows'])->map(fn ($r) => [$r['tax_type_key'], $r['coretax_object_code'], $r['dpp'], $r['amount']])->all());
        $this->assertSame('1010000.00', $pph['totals']['amount']);
        $this->assertSame('100000.00', Accounting::taxReports()->pphMasa('2026-03', 'input')['totals']['amount']);

        $register = Accounting::taxReports()->bupotRegister('2026-03');
        $this->assertSame(['BP-1', 'BP-2', 'BP-9'], collect($register['rows'])->pluck('document_number')->sort()->values()->all());
        $this->assertSame(['BP-1'], collect(Accounting::taxReports()->bupotRegister('2026-03', 'pph23')['rows'])->where('direction_key', 'output')->pluck('document_number')->all());
    }

    public function test_fiscal_reconciliation_from_fiscal_treatment(): void
    {
        $book = fn (string $date, string $debit, string $credit, int $amount) => Accounting::journal()->journalManual(['trx_date' => $date, 'details' => [
            ['account_id' => Account::where('code', $debit)->value('id'), 'type' => 'D', 'amount' => $amount],
            ['account_id' => Account::where('code', $credit)->value('id'), 'type' => 'K', 'amount' => $amount],
        ]]);
        $book('2026-02-01', '110103', '4101', 10000000);   // taxable revenue
        $book('2026-02-02', '110103', '7101', 1000000);    // deposit interest: final income
        $book('2026-02-03', '6210', '110103', 500000);     // donation: non-deductible
        $book('2026-02-04', '6206', '120204', 300000);     // depreciation: timing
        $book('2026-02-05', '6201', '110103', 2000123);    // salaries: deductible

        $report = Accounting::taxReports()->fiscalReconciliation(2026);
        $this->assertSame(['8199877.00', '500000.00', '1000000.00', '7699877.00', '-300000.00', '7699000.00'], array_values($report['totals']));
        $this->assertTrue(collect($report['rows'])->firstWhere('code', '6206')['needs_review']);
    }

    public function test_tax_calendar_deadlines_with_weekend_shift(): void
    {
        $rows = collect(Accounting::taxReports()->calendar(2026)['rows']);
        $find = fn ($key, $action, $period) => $rows->first(fn ($r) => $r['obligation_key'] === $key && $r['action_key'] === $action && $r['period'] === $period);

        $this->assertSame(['2026-02-15', '2026-02-16'], array_values(array_intersect_key($find('pph21_26', 'setor', '2026-01'), array_flip(['statutory_date', 'due_date']))));
        $this->assertSame('2026-02-20', $find('pph_unifikasi', 'lapor', '2026-01')['due_date']);
        $this->assertSame(['2026-02-28', '2026-03-02'], array_values(array_intersect_key($find('ppn', 'lapor', '2026-01'), array_flip(['statutory_date', 'due_date']))));
        $this->assertSame('2027-01-15', $find('pph25', 'setor', '2026-12')['due_date']);
        $this->assertSame('2027-04-30', $find('spt_tahunan_badan', 'lapor', '2026')['due_date']);
        $this->assertSame('2027-01-31', $find('bpa1', 'serah', '2026')['statutory_date']);
        $this->assertSame('2027-03-31', $find('spt_tahunan_op', 'lapor', '2026')['statutory_date']);
        $this->assertSame(12 * 8 + 4, $rows->count());

        app()->setLocale('en');   // labels follow accounting.default_language (id), like the CSV headers
        $this->assertSame('SPT Tahunan PPh Orang Pribadi', collect(Accounting::taxReports()->calendar(2026)['rows'])->firstWhere('obligation_key', 'spt_tahunan_op')['obligation']);
        app()->setLocale('id');

        $old = collect(Accounting::taxReports()->calendar(2024)['rows']);
        $this->assertSame('2024-12-10', $old->first(fn ($r) => $r['obligation_key'] === 'pph21_26' && $r['action_key'] === 'setor' && $r['period'] === '2024-11')['statutory_date'], 'PMK 242/2014 before 2025');
        $this->assertSame('2025-01-15', $old->first(fn ($r) => $r['obligation_key'] === 'pph21_26' && $r['action_key'] === 'setor' && $r['period'] === '2024-12')['statutory_date']);
    }

    public function test_http_reports_json_and_injection_safe_csv_with_indonesian_headers(): void
    {
        $this->seedMarch();
        $this->getJson('/api/accounting/tax/reports/ppn-masa?masa=2026-03')->assertOk()->assertJsonPath('data.totals.kurang_lebih_bayar', '143000.00');
        $this->getJson('/api/accounting/tax/reports/ppn-masa?masa=2026-3')->assertStatus(422);
        $this->getJson('/api/accounting/tax/reports/calendar?year=2026')->assertOk()->assertJsonPath('data.holiday_shift_applied', false);
        $this->getJson('/api/accounting/tax/reports/fiscal-reconciliation?year=2026')->assertOk();

        $csv = $this->get('/api/accounting/tax/reports/bupot?masa=2026-03&format=csv');
        $csv->assertOk();
        $body = $csv->streamedContent();
        $lines = explode("\n", trim(substr($body, 3)));
        $this->assertSame('"Masa Pajak",Arah,"Jenis Pajak","Kode Pajak","Kode Objek Pajak","Jenis Dokumen","Nomor Dokumen","Tanggal Dokumen","Nama Lawan Transaksi",NPWP,NIK,NITKU,Negara,Fasilitas,DPP,"Tarif (%)","Jumlah Pajak","Nomor Jurnal"', $lines[0]);
        $this->assertStringContainsString("\"'=HYPERLINK(\"\"x\"\")\"", $body);

        $ppnCsv = $this->get('/api/accounting/tax/reports/ppn-masa?masa=2026-03&format=csv')->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBFBagian,\"Kode Transaksi\"", $ppnCsv);
        $this->assertStringNotContainsString('section_key', $ppnCsv);
        $this->assertStringContainsString('"Kurang (Lebih) Bayar"', $ppnCsv);
        $this->assertStringContainsString('143000.00', $ppnCsv);
    }

    public function test_tax_routes_require_their_permissions(): void
    {
        $this->grantAllAbilities = false;
        $granted = [];
        Gate::before(function ($user, string $ability) use (&$granted) {
            return str_starts_with($ability, 'Accounting.') ? in_array($ability, $granted, true) : null;
        });

        $this->getJson('/api/accounting/tax-codes')->assertForbidden();
        $this->getJson('/api/accounting/tax/reports/ppn-masa?masa=2026-03')->assertForbidden();

        $granted = ['Accounting.TaxCodes.View', 'Accounting.TaxReports.View'];
        $this->getJson('/api/accounting/tax-codes')->assertOk();
        $this->postJson('/api/accounting/tax-codes', [])->assertForbidden();
        $this->getJson('/api/accounting/tax/reports/ppn-masa?masa=2026-03')->assertOk();
        $this->get('/api/accounting/tax/reports/ppn-masa?masa=2026-03&format=csv')->assertForbidden();

        $granted[] = 'Accounting.TaxReports.Export';
        $this->get('/api/accounting/tax/reports/ppn-masa?masa=2026-03&format=csv')->assertOk();
    }

    public function test_tax_code_api_is_date_effective_and_versions_used_codes(): void
    {
        $this->getJson('/api/accounting/tax-codes?code=PPN_UMUM&date=2024-06-01')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.rate', '11.0000');

        $current = TaxCode::effective('PPN_UMUM', '2026-06-01');
        Accounting::taxPosting()->salesWithPpn(['trx_date' => '2026-06-10', 'price' => 1000]);
        $this->getJson("/api/accounting/tax-codes/{$current->id}")->assertOk()->assertJsonPath('data.is_used', true);
        $this->putJson("/api/accounting/tax-codes/{$current->id}", ['rate' => 13])->assertStatus(409)->assertJsonPath('code', 'TAX_CODE_IN_USE');

        $version = ['code' => 'PPN_UMUM', 'tax_type' => 'ppn', 'scheme' => 'umum', 'name' => 'PPN Umum 2027', 'rate' => 12, 'dpp_numerator' => 11, 'dpp_denominator' => 12, 'kode_transaksi' => '04', 'document_type' => 'faktur', 'ppn_creditable' => true, 'gl_role' => 'ppn_keluaran', 'gl_role_input' => 'ppn_masukan'];
        $this->postJson('/api/accounting/tax-codes', $version + ['effective_from' => '2026-06-01'])->assertStatus(422)->assertJsonValidationErrors('effective_from');
        $this->postJson('/api/accounting/tax-codes', $version + ['effective_from' => '2025-01-01'])->assertStatus(422);
        $this->postJson('/api/accounting/tax-codes', array_merge($version, ['effective_from' => '2027-01-01', 'gl_role' => 'no_such_role']))->assertStatus(422)->assertJsonValidationErrors('gl_role');
        $this->postJson('/api/accounting/tax-codes', $version + ['effective_from' => '2027-01-01'])->assertCreated();

        $this->assertSame('2026-12-31', $current->fresh()->effective_to->toDateString());
        $this->assertSame('PPN Umum 2027', TaxCode::effective('PPN_UMUM', '2027-02-01')->name);
        $this->assertSame($current->id, TaxCode::effective('PPN_UMUM', '2026-12-31')->id);

        $unused = TaxCode::effective('PPH15_CHARTER_PENERBANGAN_DN', '2026-01-01');
        $this->putJson("/api/accounting/tax-codes/{$unused->id}", ['coretax_object_code' => '28-410-99'])->assertOk()->assertJsonPath('data.coretax_object_code', '28-410-99');
        $this->putJson("/api/accounting/tax-codes/{$unused->id}", ['effective_from' => '2020-01-01'])->assertStatus(422);

        // No gaps or overlaps between versions; the tax type is fixed per code.
        $this->postJson('/api/accounting/tax-codes', array_merge($version, ['tax_type' => 'pph23', 'effective_from' => '2028-01-01']))->assertStatus(422)->assertJsonValidationErrors('tax_type');
        $this->putJson('/api/accounting/tax-codes/'.TaxCode::effective('PPN_UMUM', '2027-02-01')->id, ['effective_to' => '2027-12-31'])->assertOk();
        $this->postJson('/api/accounting/tax-codes', $version + ['effective_from' => '2028-03-01'])->assertStatus(422)->assertJsonValidationErrors('effective_from');
        $this->putJson('/api/accounting/tax-codes/'.TaxCode::effective('PPN_UMUM', '2024-06-01')->id, ['effective_to' => '2025-06-30'])->assertStatus(422)->assertJsonValidationErrors('effective_to');
    }

    public function test_tax_code_changes_are_audited(): void
    {
        $version = ['code' => 'PPH23_JASA_TEKNIK', 'tax_type' => 'pph23', 'scheme' => 'tarif', 'name' => 'Jasa Teknik 2027', 'rate' => 2, 'no_npwp_multiplier' => 2, 'coretax_object_code' => '24-104-01', 'document_type' => 'bupot_bppu', 'gl_role' => 'utang_pph23', 'effective_from' => '2027-01-01'];
        $id = $this->postJson('/api/accounting/tax-codes', $version)->assertCreated()->json('data.id');
        $this->putJson("/api/accounting/tax-codes/{$id}", ['name' => 'Jasa Teknik (2027)'])->assertOk();

        $previous = TaxCode::effective('PPH23_JASA_TEKNIK', '2026-06-01');
        $logs = AuditLog::query()->where('auditable_type', (new TaxCode)->getMorphClass());
        $this->assertSame(['created', 'updated'], $logs->clone()->where('auditable_id', $id)->pluck('event')->sort()->values()->all());
        $closed = $logs->clone()->where('auditable_id', $previous->id)->where('event', 'updated')->sole();   // previous version closed
        $this->assertStringStartsWith('2026-12-31', (string) $closed->after['effective_to']);
    }
}
