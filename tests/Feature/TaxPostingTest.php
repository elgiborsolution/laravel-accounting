<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Database\Seeders\AccountingSeeder;
use ESolution\LaravelAccounting\Exceptions\JournalImmutableException;
use ESolution\LaravelAccounting\Facades\Accounting;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Models\JournalTaxLine;
use ESolution\LaravelAccounting\Services\StatementService;
use ESolution\LaravelAccounting\Services\TaxPostingService;
use ESolution\LaravelAccounting\Tests\TestCase;
use ESolution\LaravelAccounting\Exceptions\InvalidJournalLineException;
use ESolution\LaravelAccounting\Exceptions\TaxLinesRequiredException;
use ESolution\LaravelAccounting\Exceptions\TaxSettlementOutdatedException;
use ESolution\LaravelAccounting\Support\Tax\TaxLineData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/** Tax posting templates with exact journals (compliance reference §3.1-§3.8), dagang / PT / SAK EP template. */
class TaxPostingTest extends TestCase
{
    use RefreshDatabase;

    private TaxPostingService $post;

    private const BUYER = ['name' => 'PT Pembeli', 'npwp' => '01.234.567.8-901.000'];

    protected function setUp(): void
    {
        parent::setUp();
        (new AccountingSeeder)->withOptions(['industry' => 'dagang', 'entity' => 'pt', 'tier' => 'sak_ep', 'locale' => 'id'])->run();
        $this->post = Accounting::taxPosting();
    }

    /** [account code => [debit, credit]] of a journal. */
    private function lines(JournalEntry $journal): array
    {
        $result = [];
        foreach ($journal->details()->get() as $detail) {
            $code = Account::query()->whereKey($detail->account_id)->value('code');
            $result[$code] = [bcadd($result[$code][0] ?? '0', (string) $detail->debit, 2), bcadd($result[$code][1] ?? '0', (string) $detail->credit, 2)];
        }
        ksort($result, SORT_STRING);

        return $result;
    }

    private function id(string $code): string
    {
        return (string) Account::query()->where('code', $code)->value('id');
    }

    private function balance(string $code, string $to = '2026-12-31'): string
    {
        return bcadd(app(StatementService::class)->totals(null, \Illuminate\Support\Carbon::parse($to))[$this->id($code)] ?? '0', '0', 2);
    }

    public function test_sale_with_ppn_matches_the_compliance_example_and_writes_the_faktur_line(): void
    {
        $journal = $this->post->salesWithPpn(['trx_date' => '2026-03-10', 'price' => 1000000, 'counterparty' => self::BUYER, 'document_number' => '04002600000000001', 'document_date' => '2026-03-10']);

        $this->assertSame(['110201' => ['1110000.00', '0.00'], '210501' => ['0.00', '110000.00'], '4101' => ['0.00', '1000000.00']], $this->lines($journal));
        $line = JournalTaxLine::query()->where('journal_entry_id', $journal->id)->sole();
        $this->assertSame(['PPN_UMUM', 'output', '1000000.00', '916667.00', '110000.00', '04', '2026-03', '0012345678901000', 'TIN', 'faktur', '04002600000000001'], [
            $line->tax_code, $line->direction, (string) $line->dpp, (string) $line->dpp_nilai_lain, (string) $line->amount, $line->kode_transaksi, $line->masa,
            $line->counterparty_npwp, $line->counterparty_id_type, $line->document_type, $line->document_number,
        ]);
        $this->assertSame($this->id('4101'), (string) $line->detail->account_id);
    }

    public function test_sale_to_a_collector_excludes_ppn_from_the_receivable(): void
    {
        $journal = $this->post->salesWithPpn(['trx_date' => '2026-03-10', 'price' => 1000000, 'tax_code' => 'PPN_PEMUNGUT_PEMERINTAH']);

        $this->assertSame(['110201' => ['1000000.00', '0.00'], '210501' => ['0.00', '110000.00'], '210512' => ['110000.00', '0.00'], '4101' => ['0.00', '1000000.00']], $this->lines($journal));
        $this->assertSame('02', JournalTaxLine::query()->sole()->kode_transaksi);
    }

    public function test_exempt_sale_posts_no_ppn_but_records_it(): void
    {
        $journal = $this->post->salesWithPpn(['trx_date' => '2026-03-10', 'price' => 1000000, 'tax_code' => 'PPN_DIBEBASKAN', 'facility_code' => 'TD.01108', 'cost' => 600000]);

        $this->assertSame(['110201' => ['1000000.00', '0.00'], '110401' => ['0.00', '600000.00'], '4101' => ['0.00', '1000000.00'], '5101' => ['600000.00', '0.00']], $this->lines($journal));
        $line = JournalTaxLine::query()->sole();
        $this->assertSame(['08', '110000.00', 'TD.01108'], [$line->kode_transaksi, (string) $line->amount, $line->facility_code]);
    }

    public function test_luxury_sale_with_ppnbm(): void
    {
        $journal = $this->post->salesWithPpn(['trx_date' => '2026-03-10', 'price' => 1000000, 'tax_code' => 'PPN_MEWAH', 'ppnbm_rate' => 20]);

        $this->assertSame(['110201' => ['1320000.00', '0.00'], '210501' => ['0.00', '120000.00'], '210503' => ['0.00', '200000.00'], '4101' => ['0.00', '1000000.00']], $this->lines($journal));
        $this->assertSame(['PPNBM' => '200000.00', 'PPN_MEWAH' => '120000.00'], JournalTaxLine::query()->pluck('amount', 'tax_code')->map(fn ($a) => (string) $a)->sortKeys()->all());
    }

    public function test_purchase_with_pph23_matches_the_compliance_example(): void
    {
        $journal = $this->post->purchaseWithPpn([
            'trx_date' => '2026-03-12', 'price' => 10000000, 'cost_account_id' => $this->id('6216'),
            'counterparty' => ['name' => 'CV Konsultan', 'npwp' => '0987654321098000'], 'document_number' => '04002600000000777',
            'withholding' => ['tax_code' => 'PPH23_JASA_TEKNIK', 'document_number' => 'BPPU-0001'],
        ]);

        $this->assertSame(['110701' => ['1100000.00', '0.00'], '210101' => ['0.00', '10900000.00'], '210505' => ['0.00', '200000.00'], '6216' => ['10000000.00', '0.00']], $this->lines($journal));
        $ppn = JournalTaxLine::query()->where('tax_type', 'ppn')->sole();
        $this->assertSame(['input', true, '2026-03', '1100000.00'], [$ppn->direction, $ppn->ppn_creditable, $ppn->credit_masa, (string) $ppn->amount]);
        $pph = JournalTaxLine::query()->where('tax_type', 'pph23')->sole();
        $this->assertSame(['output', '10000000.00', '2', '200000.00', '24-104-01', 'bupot_bppu', 'BPPU-0001'], [$pph->direction, (string) $pph->dpp, rtrim(rtrim((string) $pph->rate, '0'), '.'), (string) $pph->amount, $pph->coretax_object_code, $pph->document_type, $pph->document_number]);
    }

    public function test_purchase_non_creditable_ppn_is_capitalised_and_no_npwp_doubles_pph23(): void
    {
        $journal = $this->post->purchaseWithPpn(['trx_date' => '2026-03-12', 'price' => 10000000, 'creditable' => false, 'cost_account_id' => $this->id('6216'), 'withholding' => ['tax_code' => 'PPH23_JASA_TEKNIK', 'has_npwp' => false]]);

        $this->assertSame(['210101' => ['0.00', '10700000.00'], '210505' => ['0.00', '400000.00'], '6216' => ['11100000.00', '0.00']], $this->lines($journal));
        $this->assertFalse(JournalTaxLine::query()->where('tax_type', 'ppn')->sole()->ppn_creditable);
    }

    public function test_credit_masa_outside_the_three_masa_window_is_rejected_without_posting(): void
    {
        $this->post->purchaseWithPpn(['trx_date' => '2026-03-12', 'price' => 1000000, 'credit_masa' => '2026-06']);
        $this->assertSame(1, JournalEntry::query()->count());

        try {
            $this->post->purchaseWithPpn(['trx_date' => '2026-03-12', 'price' => 1000000, 'credit_masa' => '2026-07']);
            $this->fail('credit masa 4 masa later must be rejected');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('items.0.tax_lines.0.credit_masa', $e->errors());
        }
        try {
            $this->post->purchaseWithPpn(['trx_date' => '2026-03-12', 'price' => 1000000, 'credit_masa' => '2026-02']);
            $this->fail('credit masa before the faktur masa must be rejected');
        } catch (ValidationException) {
        }
        $this->assertSame(1, JournalEntry::query()->count());
    }

    public function test_invalid_identity_rolls_the_journal_back(): void
    {
        try {
            $this->post->salesWithPpn(['trx_date' => '2026-03-10', 'price' => 1000, 'counterparty' => ['npwp' => '12345'], 'document_number' => '01002600000000001']);
            $this->fail('invalid NPWP and kode mismatch must be rejected');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('items.2.tax_lines.0.counterparty_npwp', $e->errors());
            $this->assertArrayHasKey('items.2.tax_lines.0.document_number', $e->errors());
        }
        $this->assertSame(0, JournalEntry::query()->count());
    }

    public function test_nota_retur_reverses_ppn_in_the_retur_masa(): void
    {
        $sale = $this->post->salesReturn(['trx_date' => '2026-04-05', 'price' => 200000, 'reference_document_number' => '04002600000000001', 'document_number' => 'NR-2026-0001', 'counterparty' => self::BUYER]);
        $this->assertSame(['110201' => ['0.00', '222000.00'], '210501' => ['22000.00', '0.00'], '4103' => ['200000.00', '0.00']], $this->lines($sale));
        $line = JournalTaxLine::query()->sole();
        $this->assertSame(['nota_retur', '2026-04', '04002600000000001', 'output'], [$line->document_type, $line->masa, $line->reference_document_number, $line->direction]);

        $purchase = $this->post->purchaseReturn(['trx_date' => '2026-04-06', 'price' => 1000000, 'reference_document_number' => '04002600000000777']);
        $this->assertSame(['110401' => ['0.00', '1000000.00'], '110701' => ['0.00', '110000.00'], '210101' => ['1110000.00', '0.00']], $this->lines($purchase));
    }

    public function test_ppn_netting_kurang_bayar_with_collector_and_retur(): void
    {
        $this->post->salesWithPpn(['trx_date' => '2026-03-10', 'price' => 2000000]);                                         // 220.000
        $this->post->salesWithPpn(['trx_date' => '2026-03-11', 'price' => 1000000, 'tax_code' => 'PPN_PEMUNGUT_LAINNYA']);  // 110.000 collected by buyer
        $this->post->salesWithPpn(['trx_date' => '2026-03-11', 'price' => 1000000, 'tax_code' => 'PPN_TIDAK_DIPUNGUT']);    // reported only
        $this->post->salesReturn(['trx_date' => '2026-03-20', 'price' => 200000, 'reference_document_number' => '04002600000000001']); // -22.000
        $this->post->purchaseWithPpn(['trx_date' => '2026-03-12', 'price' => 500000]);                                       // 55.000
        $this->post->purchaseWithPpn(['trx_date' => '2026-03-12', 'price' => 900000, 'credit_masa' => '2026-04']);          // credited next masa

        $journal = $this->post->ppnNetting('2026-03');

        // Keluaran 330.000 - 22.000 = 308.000; dipungut 110.000; masukan 55.000; kurang bayar 143.000
        $this->assertSame(['110701' => ['0.00', '55000.00'], '210501' => ['308000.00', '0.00'], '210502' => ['0.00', '143000.00'], '210512' => ['0.00', '110000.00']], $this->lines($journal));
        $this->assertSame('2026-03-31', $journal->trx_date->toDateString());
        $this->assertSame('0.00', $this->balance('210501'));
        $this->assertSame('0.00', $this->balance('210512'));
        $this->assertSame('99000.00', $this->balance('110701'), 'PPN Masukan credited in April stays');
        $this->assertSame($journal->id, $this->post->ppnNetting('2026-03')->id, 'idempotent per masa');
    }

    public function test_ppn_netting_lebih_bayar_is_carried_forward(): void
    {
        $this->post->salesWithPpn(['trx_date' => '2026-04-10', 'price' => 1000000]);     // 110.000
        $this->post->purchaseWithPpn(['trx_date' => '2026-04-12', 'price' => 3000000]);  // 330.000
        $april = $this->post->ppnNetting('2026-04');
        $this->assertSame(['110701' => ['0.00', '330000.00'], '110703' => ['220000.00', '0.00'], '210501' => ['110000.00', '0.00']], $this->lines($april));

        $this->post->salesWithPpn(['trx_date' => '2026-05-10', 'price' => 4000000]);     // 440.000
        $may = $this->post->ppnNetting('2026-05');
        $this->assertSame(['110703' => ['0.00', '220000.00'], '210501' => ['440000.00', '0.00'], '210502' => ['0.00', '220000.00']], $this->lines($may));
        $this->assertSame('0.00', $this->balance('110703'));
    }

    public function test_vendor_payment_net_of_final_and_treaty_withholding(): void
    {
        $rent = $this->post->vendorPaymentWithholding(['trx_date' => '2026-03-15', 'amount' => 10000000, 'withholding' => ['tax_code' => 'PPH42_SEWA_TANAH_BANGUNAN', 'gross' => 10000000]]);
        $this->assertSame(['110103' => ['0.00', '9000000.00'], '210101' => ['10000000.00', '0.00'], '210507' => ['0.00', '1000000.00']], $this->lines($rent));

        $royalty = $this->post->vendorPaymentWithholding(['trx_date' => '2026-03-15', 'amount' => 5000000, 'counterparty' => ['name' => 'Foreign Ltd', 'country' => 'SGP'], 'withholding' => ['tax_code' => 'PPH26_ROYALTI', 'gross' => 5000000, 'rate' => 10, 'facility_code' => 'SKD-1']]);
        $this->assertSame(['110103' => ['0.00', '4500000.00'], '210101' => ['5000000.00', '0.00'], '210506' => ['0.00', '500000.00']], $this->lines($royalty));
        $this->assertSame(['SGP', 'SKD-1'], [JournalTaxLine::query()->where('tax_type', 'pph26')->sole()->counterparty_country, JournalTaxLine::query()->where('tax_type', 'pph26')->sole()->facility_code]);

        $this->expectException(ValidationException::class);
        $this->post->vendorPaymentWithholding(['trx_date' => '2026-03-15', 'amount' => 5000000, 'withholding' => ['tax_code' => 'PPH26_ROYALTI', 'gross' => 5000000]]);
    }

    public function test_customer_payment_with_pph23_becomes_prepaid_tax_and_final_tax_an_expense(): void
    {
        $journal = $this->post->customerPaymentWithholding(['trx_date' => '2026-03-20', 'amount' => 11100000, 'withholding' => ['tax_code' => 'PPH23_JASA_TEKNIK', 'gross' => 10000000, 'document_number' => '2600012345', 'document_date' => '2026-03-20']]);
        $this->assertSame(['110103' => ['10900000.00', '0.00'], '110201' => ['0.00', '11100000.00'], '110705' => ['200000.00', '0.00']], $this->lines($journal));
        $this->assertSame(['input', '2600012345'], [JournalTaxLine::query()->sole()->direction, JournalTaxLine::query()->sole()->document_number]);

        $final = $this->post->customerPaymentWithholding(['trx_date' => '2026-03-21', 'amount' => 10000000, 'withholding' => ['tax_code' => 'PPH42_SEWA_TANAH_BANGUNAN', 'gross' => 10000000]]);
        $this->assertSame(['110103' => ['9000000.00', '0.00'], '110201' => ['0.00', '10000000.00'], '8105' => ['1000000.00', '0.00']], $this->lines($final));
    }

    public function test_payroll_with_ter_bpjs_and_no_npwp_surcharge(): void
    {
        $journal = $this->post->payroll(['trx_date' => '2026-05-25', 'employees' => [
            ['name' => 'Ani', 'nik' => '3201012345678901', 'ptkp_status' => 'TK/0', 'gross' => 10000000, 'bpjs_employee' => 200000, 'bpjs_employer' => 400000],
            ['name' => 'Budi', 'ptkp_status' => 'K/3', 'gross' => 10000000],
        ]]);

        // Ani 2% = 200.000; Budi (no NPWP/NIK) 1,5% x 120% = 180.000
        $this->assertSame(['210504' => ['0.00', '380000.00'], '2106' => ['0.00', '19420000.00'], '2107' => ['0.00', '600000.00'], '6201' => ['20400000.00', '0.00']], $this->lines($journal));
        $this->assertSame(['PPH21_TER_A' => '200000.00', 'PPH21_TER_C' => '180000.00'], JournalTaxLine::query()->orderBy('tax_code')->pluck('amount', 'tax_code')->map(fn ($a) => (string) $a)->all());
        $this->assertSame('National ID', JournalTaxLine::query()->where('tax_code', 'PPH21_TER_A')->value('counterparty_id_type'));
    }

    public function test_payroll_december_true_up_refund_and_dtp(): void
    {
        $journal = $this->post->payroll(['trx_date' => '2026-12-25', 'employees' => [
            ['name' => 'Citra', 'nik' => '3201012345678902', 'ptkp_status' => 'K/2', 'gross' => 10000000, 'annual' => ['gross' => 123456789, 'pension_contribution' => 1234567, 'withheld' => 2500000]],
        ]]);
        $this->assertSame(['210504' => ['63900.00', '0.00'], '2106' => ['0.00', '10063900.00'], '6201' => ['10000000.00', '0.00']], $this->lines($journal));
        $line = JournalTaxLine::query()->sole();
        $this->assertSame(['PPH21_PASAL17', 'bupot_bpa1', '-63900.00', '123456789.00'], [$line->tax_code, $line->document_type, (string) $line->amount, (string) $line->dpp]);

        // PPh 21 DTP (PMK 105/2025): computed and reported, paid to the employee instead of the state.
        $dtp = $this->post->payroll(['trx_date' => '2026-06-25', 'employees' => [['name' => 'Dedi', 'nik' => '3201012345678903', 'ptkp_status' => 'TK/0', 'gross' => 8000000, 'dtp' => true]]]);
        $this->assertSame(['2106' => ['0.00', '8000000.00'], '6201' => ['8000000.00', '0.00']], $this->lines($dtp));
        $this->assertSame(['120000.00', 'DTP'], [(string) JournalTaxLine::query()->where('journal_entry_id', $dtp->id)->sole()->amount, JournalTaxLine::query()->where('journal_entry_id', $dtp->id)->sole()->facility_code]);
    }

    public function test_pph25_installment_and_year_end_pph29_with_credits(): void
    {
        foreach (['2026-02-15', '2026-03-15', '2026-04-15'] as $date) {
            $this->post->pph25Installment(['trx_date' => $date, 'amount' => 8000000, 'document_number' => 'A1B2C3D4E5F6G7H8']);
        }
        $this->assertSame(['110103' => ['0.00', '8000000.00'], '110706' => ['8000000.00', '0.00']], $this->lines(JournalEntry::query()->orderBy('trx_date')->first()));
        $this->post->customerPaymentWithholding(['trx_date' => '2026-03-20', 'amount' => 10000000, 'withholding' => ['tax_code' => 'PPH23_JASA_TEKNIK']]);

        $journal = $this->post->currentIncomeTax(['year' => 2026, 'current_tax' => 30000000]);
        $this->assertSame(['110705' => ['0.00', '200000.00'], '110706' => ['0.00', '24000000.00'], '210511' => ['0.00', '5800000.00'], '9101' => ['30000000.00', '0.00']], $this->lines($journal));
        $this->assertSame('2026-12-31', $journal->trx_date->toDateString());
        $this->assertSame($journal->id, $this->post->currentIncomeTax(['year' => 2026, 'current_tax' => 30000000])->id, 'idempotent per year');
    }

    public function test_pph29_overpayment_and_computed_corporate_tax(): void
    {
        $this->post->pph25Installment(['trx_date' => '2025-02-15', 'amount' => 24000000]);
        // PKP 1 miliar, turnover 10 miliar -> 167.200.000 (Ps. 31E); credits 24.000.000
        $journal = $this->post->currentIncomeTax(['year' => 2025, 'pkp' => 1000000000, 'turnover' => 10000000000]);
        $this->assertSame(['110706' => ['0.00', '24000000.00'], '210511' => ['0.00', '143200000.00'], '9101' => ['167200000.00', '0.00']], $this->lines($journal));

        $this->post->pph25Installment(['trx_date' => '2026-02-15', 'amount' => 24000000]);
        $over = $this->post->currentIncomeTax(['year' => 2026, 'current_tax' => 10000000]);
        $this->assertSame(['110706' => ['0.00', '24000000.00'], '110709' => ['14000000.00', '0.00'], '9101' => ['10000000.00', '0.00']], $this->lines($over));
    }

    public function test_deferred_tax_asset_and_liability(): void
    {
        $asset = $this->post->deferredTax(['trx_date' => '2026-12-31', 'kind' => 'asset', 'temporary_difference' => 1000000]);
        $this->assertSame(['1209' => ['220000.00', '0.00'], '9102' => ['0.00', '220000.00']], $this->lines($asset));
        $reverse = $this->post->deferredTax(['trx_date' => '2026-12-31', 'kind' => 'liability', 'temporary_difference' => -500000]);
        $this->assertSame(['2204' => ['110000.00', '0.00'], '9102' => ['0.00', '110000.00']], $this->lines($reverse));
        $dtl = $this->post->deferredTax(['trx_date' => '2026-12-31', 'kind' => 'liability', 'amount' => 50000]);
        $this->assertSame(['2204' => ['0.00', '50000.00'], '9102' => ['50000.00', '0.00']], $this->lines($dtl));
    }

    public function test_idempotent_template_and_reversal_drop_out_of_reports(): void
    {
        $first = $this->post->salesWithPpn(['trx_date' => '2026-03-10', 'price' => 1000000, 'idempotency_key' => 'inv-1']);
        $again = $this->post->salesWithPpn(['trx_date' => '2026-03-10', 'price' => 1000000, 'idempotency_key' => 'inv-1']);
        $this->assertSame($first->id, $again->id);
        $this->assertSame(1, JournalTaxLine::query()->count());
        $this->assertSame('110000.00', Accounting::taxReports()->ppnSummary('2026-03')['keluaran']);

        Carbon::setTestNow('2026-03-25 10:00:00');
        try {
            Accounting::journal()->reverse($first->id, 'salah input');
        } finally {
            Carbon::setTestNow();
        }
        $this->assertSame('0.00', Accounting::taxReports()->ppnSummary('2026-03')['keluaran'], 'a reversal in the same masa nets out');
    }

    public function test_posted_tax_lines_are_immutable_except_filling_the_document_number_once(): void
    {
        $this->post->salesWithPpn(['trx_date' => '2026-03-10', 'price' => 1000000]);
        $line = JournalTaxLine::query()->sole();

        $filled = $this->post->attachDocument($line->id, '04.00-26.00000000123', '2026-03-15');
        $this->assertSame(['04002600000000123', '2026-03-15'], [$filled->document_number, $filled->document_date->toDateString()]);

        try {
            $this->post->attachDocument($line->id, '04002600000000999');
            $this->fail('a filled document number cannot change');
        } catch (ValidationException) {
        }
        try {
            $this->post->attachDocument($line->id, '01002600000000999');
            $this->fail('kode must match');
        } catch (ValidationException) {
        }

        $this->expectException(JournalImmutableException::class);
        $fresh = JournalTaxLine::query()->find($line->id);
        $fresh->amount = '1.00';
        $fresh->save();
    }

    public function test_kode_07_purchase_is_not_credited_as_ppn_masukan(): void
    {
        $this->post->salesWithPpn(['trx_date' => '2026-03-10', 'price' => 2000000]);                                         // 220.000
        $this->post->purchaseWithPpn(['trx_date' => '2026-03-12', 'price' => 1000000, 'tax_code' => 'PPN_TIDAK_DIPUNGUT']); // no PPN paid

        $summary = Accounting::taxReports()->ppnSummary('2026-03');
        $this->assertSame(['0.00', '220000.00'], [$summary['masukan_net'], $summary['kurang_lebih_bayar']]);
        $sections = collect(Accounting::taxReports()->ppnMasa('2026-03')['rows'])->map(fn ($r) => [$r['section_key'], $r['kode_transaksi']])->all();
        $this->assertContains(['masukan_tidak_dikreditkan', '07'], $sections);
        $this->assertNotContains(['masukan', '07'], $sections);

        $netting = $this->post->ppnNetting('2026-03');
        $this->assertSame(['210501' => ['220000.00', '0.00'], '210502' => ['0.00', '220000.00']], $this->lines($netting));
        $this->assertSame('0.00', $this->balance('110701'));
    }

    public function test_zero_amount_item_carrying_tax_lines_is_rejected(): void
    {
        try {
            Accounting::journal()->journalByMapping(['service_code' => 'TAX_SALES_PPN', 'trx_date' => '2026-03-10', 'items' => [
                ['mapping_key' => 'tax_sales_receivable_d', 'amount' => 1000000],
                ['mapping_key' => 'tax_sales_revenue_k', 'amount' => 1000000],
                ['mapping_key' => 'tax_sales_ppn_k', 'amount' => 0, 'tax_lines' => [['tax_code' => 'PPN_UMUM', 'direction' => 'output', 'dpp' => 1000000, 'amount' => 110000]]],
            ]]);
            $this->fail('tax lines on a zero item must not be dropped');
        } catch (InvalidJournalLineException) {
        }
        $this->assertSame(0, JournalTaxLine::query()->count());
        $this->assertSame(0, JournalEntry::query()->count());
    }

    public function test_reversal_in_a_later_masa_negates_the_tax_in_its_own_masa(): void
    {
        $sale = $this->post->salesWithPpn(['trx_date' => '2026-03-10', 'price' => 1000000, 'document_number' => '04002600000000001', 'document_date' => '2026-03-10']);
        $original = JournalTaxLine::query()->sole();
        $this->post->ppnNetting('2026-03');

        Carbon::setTestNow('2026-05-20 10:00:00');
        try {
            $reversal = Accounting::journal()->reverse($sale->id, 'batal', 'today');
        } finally {
            Carbon::setTestNow();
        }

        $cancel = JournalTaxLine::query()->where('journal_entry_id', $reversal->id)->sole();
        $this->assertSame(['-110000.00', '-1000000.00', '-916667.00', '2026-05', 'faktur', '04002600000000001', $original->id], [
            (string) $cancel->amount, (string) $cancel->dpp, (string) $cancel->dpp_nilai_lain, $cancel->masa, $cancel->document_type, $cancel->reference_document_number, $cancel->cancels_tax_line_id,
        ]);
        $this->assertSame('110000.00', Accounting::taxReports()->ppnSummary('2026-03')['keluaran_net'], 'the filed masa is not restated');
        $this->assertSame('-110000.00', Accounting::taxReports()->ppnSummary('2026-05')['keluaran_net']);

        $may = $this->post->ppnNetting('2026-05');
        $this->assertSame(['110703' => ['110000.00', '0.00'], '210501' => ['0.00', '110000.00']], $this->lines($may));
        $this->assertSame('0.00', $this->balance('210501'));
        $this->assertSame('110000.00', $this->balance('110703'), 'lebih bayar carried forward');
    }

    public function test_tax_reversal_without_a_date_stays_in_the_original_masa_or_the_next_open_period(): void
    {
        // Release review m1: "today" would put a January cancellation into whatever masa today is.
        $open = $this->post->salesWithPpn(['trx_date' => '2026-01-10', 'price' => 1000000]);
        $closed = $this->post->salesWithPpn(['trx_date' => '2026-02-10', 'price' => 1000000]);
        $plain = Accounting::journal()->journalManual(['trx_date' => '2026-01-12', 'details' => [
            ['account_id' => (string) Account::where('code', '110101')->value('id'), 'type' => 'D', 'amount' => 1000],
            ['account_id' => (string) Account::where('code', '110103')->value('id'), 'type' => 'K', 'amount' => 1000],
        ]]);
        app(\ESolution\LaravelAccounting\Services\ClosingService::class)->softCloseMonth(2026, 2);

        Carbon::setTestNow('2026-12-15 10:00:00');
        try {
            $first = Accounting::journal()->reverse($open->id, 'batal');
            $second = Accounting::journal()->reverse($closed->id, 'batal');
            $third = Accounting::journal()->reverse($plain->id, 'salah');
        } finally {
            Carbon::setTestNow();
        }

        $this->assertSame('2026-01-10', $first->trx_date->toDateString());
        // m7: taxLines() relations on the journal and its lines.
        $this->assertSame(1, JournalEntry::query()->find($first->id)->taxLines()->count());
        $this->assertSame(1, JournalEntry::query()->find($first->id)->details->sum(fn ($d) => $d->taxLines->count()));
        $this->assertSame('2026-01', JournalTaxLine::query()->where('journal_entry_id', $first->id)->value('masa'));
        $this->assertSame('2026-03-01', $second->trx_date->toDateString(), 'February is soft-closed: first open period after it');
        $this->assertSame('2026-12-15', $third->trx_date->toDateString(), 'journals without tax lines keep the "today" default');
    }

    public function test_reversal_can_be_documented_by_a_nota_retur(): void
    {
        $sale = $this->post->salesWithPpn(['trx_date' => '2026-03-10', 'price' => 1000000, 'document_number' => '04002600000000001']);
        Carbon::setTestNow('2026-05-20 10:00:00');
        try {
            $reversal = Accounting::journal()->reverse($sale->id, 'retur', 'today', ['tax_document' => ['type' => 'nota_retur', 'number' => 'NR-0001', 'date' => '2026-05-20']]);
        } finally {
            Carbon::setTestNow();
        }

        $line = JournalTaxLine::query()->where('journal_entry_id', $reversal->id)->sole();
        $this->assertSame(['110000.00', 'nota_retur', 'NR-0001', '04002600000000001', '2026-05'], [(string) $line->amount, $line->document_type, $line->document_number, $line->reference_document_number, $line->masa]);
        $summary = Accounting::taxReports()->ppnSummary('2026-05');
        $this->assertSame(['110000.00', '-110000.00'], [$summary['retur_keluaran'], $summary['keluaran_net']]);

        $this->expectException(ValidationException::class);
        Accounting::journal()->reverse($this->post->salesWithPpn(['trx_date' => '2026-03-11', 'price' => 1000])->id, 'x', null, ['tax_document' => ['type' => 'nota_retur']]);
    }

    public function test_filling_the_document_validates_its_format_and_the_credit_window(): void
    {
        $this->post->purchaseWithPpn(['trx_date' => '2026-03-12', 'price' => 1000000]);
        $line = JournalTaxLine::query()->sole();

        $line->document_number = 'garbage!!';
        try {
            $line->save();
            $this->fail('the fill-once path must validate the number');
        } catch (ValidationException) {
        }

        try {
            $this->post->attachDocument($line->id, '04002500000000777', '2025-10-15');   // faktur Oct 2025, credited Mar 2026
            $this->fail('credit window counts from the faktur date');
        } catch (ValidationException) {
        }
        $this->assertNull($line->fresh()->document_number);

        $this->post->attachDocument($line->id, '04002600000000777', '2026-01-15');
        $this->assertSame('04002600000000777', $line->fresh()->document_number);
    }

    public function test_credit_window_counts_from_the_faktur_date(): void
    {
        $this->post->purchaseWithPpn(['trx_date' => '2026-06-05', 'price' => 1000000, 'document_date' => '2026-04-10']);   // 2 masa: ok
        $this->expectException(ValidationException::class);
        $this->post->purchaseWithPpn(['trx_date' => '2026-06-05', 'price' => 1000000, 'document_date' => '2026-01-10']);   // 5 masa
    }

    public function test_masa_override_rules(): void
    {
        $date = Carbon::parse('2026-03-10');
        $line = ['tax_code' => 'PPN_UMUM', 'dpp' => 1000000, 'amount' => 110000];
        $this->assertSame('2026-04', TaxLineData::normalize($line + ['direction' => 'output', 'masa' => '2026-04'], $date)['masa']);
        $this->assertSame('2026-01', TaxLineData::normalize($line + ['direction' => 'input', 'masa' => '2026-01'], $date)['masa']);
        foreach ([['output', '2026-02'], ['input', '2025-11']] as [$direction, $masa]) {
            try {
                TaxLineData::normalize($line + ['direction' => $direction, 'masa' => $masa], $date);
                $this->fail("{$direction} masa {$masa} must be refused");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('tax_lines.0.masa', $e->errors());
            }
        }
    }

    public function test_object_code_is_required_when_the_code_has_none(): void
    {
        $line = ['tax_code' => 'PPH23_JASA_LAIN', 'direction' => 'output', 'dpp' => 1000000, 'amount' => 20000];
        $this->assertSame('24-104-14', TaxLineData::normalize($line + ['coretax_object_code' => '24-104-14'], Carbon::parse('2026-03-10'))['coretax_object_code']);
        $this->expectException(ValidationException::class);
        TaxLineData::normalize($line, Carbon::parse('2026-03-10'));
    }

    public function test_vendor_payment_requires_an_explicit_withholding_base(): void
    {
        try {
            $this->post->vendorPaymentWithholding(['trx_date' => '2026-03-15', 'amount' => 11100000, 'withholding' => ['tax_code' => 'PPH23_JASA_TEKNIK']]);
            $this->fail('the payable may include PPN; gross must be given');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('withholding.gross', $e->errors());
        }
    }

    public function test_netting_and_reports_per_entity(): void
    {
        $this->post->salesWithPpn(['trx_date' => '2026-03-10', 'price' => 1000000, 'entity_id' => 'E1']);   // 110.000
        $this->post->salesWithPpn(['trx_date' => '2026-03-10', 'price' => 2000000, 'entity_id' => 'E2']);   // 220.000
        $reports = Accounting::taxReports();
        $this->assertSame(['110000.00', '220000.00', '330000.00'], [
            $reports->ppnSummary('2026-03', ['entity_id' => 'E1'])['keluaran'], $reports->ppnSummary('2026-03', ['entity_id' => 'E2'])['keluaran'], $reports->ppnSummary('2026-03')['keluaran'],
        ]);

        $e1 = $this->post->ppnNetting('2026-03', ['entity_id' => 'E1']);
        $e2 = $this->post->ppnNetting('2026-03', ['entity_id' => 'E2']);
        $this->assertNotSame($e1->id, $e2->id, 'the idempotency key includes the entity');
        $this->assertSame(['E1', 'tax:ppn-netting:2026-03:E1'], [$e1->entity_id, $e1->idempotency_key]);
        $this->assertSame(['210501' => ['110000.00', '0.00'], '210502' => ['0.00', '110000.00']], $this->lines($e1));
        $this->assertSame($e1->id, $this->post->ppnNetting('2026-03', ['entity_id' => 'E1'])->id);
    }

    public function test_reversal_dated_in_the_original_masa_nets_out_there(): void
    {
        $sale = $this->post->salesWithPpn(['trx_date' => '2026-03-10', 'price' => 1000000]);
        $reversal = Accounting::journal()->reverse($sale->id, 'salah', 'original');
        $this->assertSame('2026-03', JournalTaxLine::query()->where('journal_entry_id', $reversal->id)->sole()->masa);
        $this->assertSame('0.00', Accounting::taxReports()->ppnSummary('2026-03')['keluaran']);
    }

    public function test_tax_templates_replay_with_the_same_idempotency_key(): void
    {
        $data = ['trx_date' => '2026-03-12', 'price' => 1000000, 'idempotency_key' => 'bill-7', 'withholding' => ['tax_code' => 'PPH23_JASA_TEKNIK']];
        $first = $this->post->purchaseWithPpn($data);
        $this->assertSame($first->id, $this->post->purchaseWithPpn($data)->id);
        $this->assertSame(2, JournalTaxLine::query()->count());
    }

    public function test_import_pph22_paid_through_customs_needs_no_object_code(): void
    {
        foreach (['PPH22_IMPOR_API', 'PPH22_IMPOR_NON_API'] as $code) {
            $line = TaxLineData::normalize(['tax_code' => $code, 'direction' => 'input', 'dpp' => 10000000, 'amount' => 250000], Carbon::parse('2026-03-10'));
            $this->assertSame(['ssp', null], [$line['document_type'], $line['coretax_object_code']]);
        }
    }

    public function test_kode_07_override_on_a_collecting_scheme_posts_no_ppn(): void
    {
        $ppn = Accounting::tax()->ppn('1000000', 'PPN_MEWAH', '2026-03-10', ['kode_transaksi' => '07']);
        $this->assertSame(['0.00', '1000000.00'], [$ppn['ppn_collected'], $ppn['total']]);

        $journal = $this->post->purchaseWithPpn(['trx_date' => '2026-03-12', 'price' => 1000000, 'tax_code' => 'PPN_MEWAH', 'kode_transaksi' => '07']);
        $this->assertSame(['0.00', '0.00'], [$this->balance('110701'), Accounting::taxReports()->ppnSummary('2026-03')['masukan_net']]);
        $this->assertArrayNotHasKey('110701', $this->lines($journal));
    }

    public function test_updating_a_draft_never_drops_its_tax_lines_silently(): void
    {
        $line = ['tax_code' => 'PPN_UMUM', 'direction' => 'output', 'dpp' => 1000000, 'amount' => 110000];
        $draft = Accounting::journal()->journalByMapping(['service_code' => 'TAX_SALES_PPN', 'trx_date' => '2026-03-10', 'post' => false, 'items' => [
            ['mapping_key' => 'tax_sales_receivable_d', 'amount' => 1110000],
            ['mapping_key' => 'tax_sales_revenue_k', 'amount' => 1000000, 'tax_lines' => [$line]],
            ['mapping_key' => 'tax_sales_ppn_k', 'amount' => 110000],
        ]]);
        $details = [
            ['account_id' => $this->id('110201'), 'type' => 'D', 'amount' => 2220000],
            ['account_id' => $this->id('4101'), 'type' => 'K', 'amount' => 2000000],
            ['account_id' => $this->id('210501'), 'type' => 'K', 'amount' => 220000],
        ];

        try {
            Accounting::journal()->updateDraft($draft->id, ['trx_date' => '2026-03-10', 'details' => $details]);
            $this->fail('tax lines must not be dropped by a draft update');
        } catch (TaxLinesRequiredException $e) {
            $this->assertSame([409, 'TAX_LINES_REQUIRED'], [$e->status(), $e->errorCode()]);
        }
        $this->assertSame(1, JournalTaxLine::query()->count());

        $details[1]['tax_lines'] = [['dpp' => 2000000, 'amount' => 220000] + $line];
        Accounting::journal()->updateDraft($draft->id, ['trx_date' => '2026-03-10', 'details' => $details]);
        Accounting::journal()->post($draft->id);
        $this->assertSame('220000.00', (string) JournalTaxLine::query()->sole()->amount);
        $this->assertSame('220000.00', Accounting::taxReports()->ppnSummary('2026-03')['keluaran']);

        $this->expectException(ValidationException::class);
        $other = Accounting::journal()->journalByMapping(['service_code' => 'TAX_SALES_PPN', 'trx_date' => '2026-03-10', 'post' => false, 'items' => [
            ['mapping_key' => 'tax_sales_receivable_d', 'amount' => 1000],
            ['mapping_key' => 'tax_sales_revenue_k', 'amount' => 1000],
        ]]);
        $details[1]['tax_lines'] = [['counterparty_npwp' => '123'] + $line];
        Accounting::journal()->updateDraft($other->id, ['trx_date' => '2026-03-10', 'details' => $details]);
    }

    public function test_netting_is_recomputed_outdated_figures_are_refused_and_a_reversed_netting_is_redone(): void
    {
        $this->post->salesWithPpn(['trx_date' => '2026-03-10', 'price' => 1000000]);
        $first = $this->post->ppnNetting('2026-03');
        $this->assertSame($first->id, $this->post->ppnNetting('2026-03')->id, 'same figures: the posted netting');

        $this->post->salesWithPpn(['trx_date' => '2026-03-20', 'price' => 1000000]);   // late posting
        try {
            $this->post->ppnNetting('2026-03');
            $this->fail('stale netting returned');
        } catch (TaxSettlementOutdatedException $e) {
            $this->assertSame([409, 'TAX_NETTING_OUTDATED'], [$e->status(), $e->errorCode()]);
            $this->assertSame(['110000.00', '-110000.00'], [$e->delta['ppn_keluaran'], $e->delta['ppn_kurang_bayar']]);
            $this->assertSame('110000.00', $e->posted['ppn_keluaran']);
            $this->assertStringContainsString('Balik jurnal', $e->getMessage());
        }

        Accounting::journal()->reverse($first->id, 'netting ulang', 'original');
        $again = $this->post->ppnNetting('2026-03');
        $this->assertSame('tax:ppn-netting:2026-03:v2', $again->idempotency_key);
        $this->assertSame(['210501' => ['220000.00', '0.00'], '210502' => ['0.00', '220000.00']], $this->lines($again));
        $this->assertSame($again->id, $this->post->ppnNetting('2026-03')->id);
    }

    public function test_current_income_tax_is_recomputed_the_same_way(): void
    {
        $this->post->pph25Installment(['trx_date' => '2026-02-15', 'amount' => 8000000]);
        $first = $this->post->currentIncomeTax(['year' => 2026, 'current_tax' => 30000000]);
        $this->assertSame($first->id, $this->post->currentIncomeTax(['year' => 2026, 'current_tax' => 30000000])->id);

        $this->post->pph25Installment(['trx_date' => '2026-03-15', 'amount' => 8000000]);   // late credit
        try {
            $this->post->currentIncomeTax(['year' => 2026, 'current_tax' => 30000000]);
            $this->fail('stale current tax returned');
        } catch (TaxSettlementOutdatedException $e) {
            $this->assertSame('-8000000.00', $e->delta['pph25_dibayar_di_muka']);
        }

        Accounting::journal()->reverse($first->id, 'hitung ulang', 'original');
        $again = $this->post->currentIncomeTax(['year' => 2026, 'current_tax' => 30000000]);
        $this->assertSame('tax:current-income-tax:2026:v2', $again->idempotency_key);
        $this->assertSame(['110706' => ['0.00', '16000000.00'], '210511' => ['0.00', '14000000.00'], '9101' => ['30000000.00', '0.00']], $this->lines($again));
    }

    public function test_netting_refuses_a_branch(): void
    {
        $this->post->salesWithPpn(['trx_date' => '2026-03-10', 'price' => 1000000, 'branch_id' => 'B1']);
        try {
            $this->post->ppnNetting('2026-03', ['branch_id' => 'B1']);
            $this->fail('PPN is netted per entity (NPWP), not per branch');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('branch_id', $e->errors());
        }
    }

    public function test_re_netting_after_a_later_dated_reversal_keeps_the_earlier_carry_forward(): void
    {
        $this->post->purchaseWithPpn(['trx_date' => '2026-02-10', 'price' => 1000000]);   // Feb: lebih bayar 110.000
        $this->post->ppnNetting('2026-02');
        $this->post->salesWithPpn(['trx_date' => '2026-03-10', 'price' => 2000000]);     // 220.000
        $first = $this->post->ppnNetting('2026-03');                                      // uses 110.000 -> KB 110.000
        $this->assertSame(['110703' => ['0.00', '110000.00'], '210501' => ['220000.00', '0.00'], '210502' => ['0.00', '110000.00']], $this->lines($first));

        $this->post->salesWithPpn(['trx_date' => '2026-03-20', 'price' => 1000000]);     // late: +110.000
        Carbon::setTestNow('2026-04-10 09:00:00');
        try {
            Accounting::journal()->reverse($first->id, 'netting ulang');                  // default date: April
        } finally {
            Carbon::setTestNow();
        }

        $again = $this->post->ppnNetting('2026-03');
        $this->assertSame(['110703' => ['0.00', '110000.00'], '210501' => ['330000.00', '0.00'], '210502' => ['0.00', '220000.00']], $this->lines($again));
        $this->assertSame('0.00', $this->balance('110703'));
    }

    public function test_current_tax_after_a_later_dated_reversal_keeps_the_credits(): void
    {
        $this->post->pph25Installment(['trx_date' => '2026-02-15', 'amount' => 8000000]);
        $first = $this->post->currentIncomeTax(['year' => 2026, 'current_tax' => 30000000]);
        $this->post->pph25Installment(['trx_date' => '2026-03-15', 'amount' => 8000000]);
        Carbon::setTestNow('2027-01-15 09:00:00');
        try {
            Accounting::journal()->reverse($first->id, 'hitung ulang');                  // default date: January
        } finally {
            Carbon::setTestNow();
        }

        $again = $this->post->currentIncomeTax(['year' => 2026, 'current_tax' => 30000000]);
        $this->assertSame(['110706' => ['0.00', '16000000.00'], '210511' => ['0.00', '14000000.00'], '9101' => ['30000000.00', '0.00']], $this->lines($again));
    }

    public function test_outdated_settlement_figures_are_in_the_http_error_body(): void
    {
        $this->post->salesWithPpn(['trx_date' => '2026-03-10', 'price' => 1000000]);
        $this->post->ppnNetting('2026-03');
        $this->post->salesWithPpn(['trx_date' => '2026-03-20', 'price' => 1000000]);
        try {
            $this->post->ppnNetting('2026-03');
            $this->fail('outdated');
        } catch (TaxSettlementOutdatedException $e) {
            $body = app(\ESolution\LaravelAccounting\Support\AccountingExceptionResponder::class)->domainResponse($e)->getData(true);
            $this->assertSame([409, 'TAX_NETTING_OUTDATED', '110000.00', '220000.00', '110000.00'], [$body['status'], $body['code'], $body['posted']['ppn_keluaran'], $body['current']['ppn_keluaran'], $body['delta']['ppn_keluaran']]);

            config(['elgibor.responses.envelope' => true]);
            $request = \Illuminate\Http\Request::create('/api/accounting/tax/reports/ppn-masa');
            $request->setRouteResolver(fn () => app('router')->getRoutes()->match($request));
            $enveloped = $e->render($request)?->getData(true);
            $this->assertSame(['110000.00', 'TAX_NETTING_OUTDATED'], [$enveloped['delta']['ppn_keluaran'] ?? null, $enveloped['code'] ?? null]);
        }
    }
}
