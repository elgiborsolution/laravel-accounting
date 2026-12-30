<?php
namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Facades\Accounting;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Services\ClosingService;
use ESolution\LaravelAccounting\Services\DoctorService;
use ESolution\LaravelAccounting\Services\JournalService;
use ESolution\LaravelAccounting\Services\OpeningBalanceService;
use ESolution\LaravelAccounting\Services\StatementService;
use ESolution\LaravelAccounting\Services\TaxReportService;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Support\Facades\File;

/**
 * Release review scenario (kept as a permanent test): fresh install, opening balance on the cut-over day, one month of
 * typical trading with tax, month and year close. The doctor stays clean and every statement reconciles.
 */
class FreshInstallScenarioTest extends TestCase
{
    protected function tearDown(): void { File::delete(config_path('accounting.php')); parent::tearDown(); }

    protected function id(string $key): string { return (string) Account::query()->where('template_key', $key)->value('id'); }

    protected function doctorClean(string $step): void
    {
        $bad = array_values(array_filter(app(DoctorService::class)->run(true), fn ($f) => $f['severity'] !== 'ok'));
        $this->assertSame([], $bad, "doctor findings after $step: ".json_encode($bad));
    }

    protected function manual(string $date, array $lines, string $desc = 'manual'): JournalEntry
    {
        $details = [];
        foreach ($lines as [$key, $side, $amount]) { $details[] = ['account_id' => $this->id($key), 'type' => $side, 'amount' => $amount]; }
        return app(JournalService::class)->journalManual(['trx_date' => $date, 'description' => $desc, 'details' => $details]);
    }

    public function test_fresh_install_full_year(): void
    {
        $this->artisan('accounting:install', ['--industry' => 'dagang', '--entity' => 'pt', '--tier' => 'sak_ep', '--no-interaction' => true])->assertSuccessful();
        $this->doctorClean('install');

        app(OpeningBalanceService::class)->import([
            ['account_code' => '110101', 'debit' => '5000000', 'credit' => '0'],
            ['account_code' => '110103', 'debit' => '100000000', 'credit' => '0'],
            ['account_code' => '110401', 'debit' => '30000000', 'credit' => '0'],
            ['account_code' => '120104', 'debit' => '50000000', 'credit' => '0'],
            ['account_code' => '120204', 'debit' => '0', 'credit' => '10000000'],
            ['account_code' => '210101', 'debit' => '0', 'credit' => '15000000'],
            ['account_code' => '3101', 'debit' => '0', 'credit' => '150000000'],
            ['account_code' => '3104', 'debit' => '0', 'credit' => '10000000'],
        ], '2025-01-01');
        $this->doctorClean('opening');

        $tp = Accounting::taxPosting();
        $buyer = ['name' => 'PT Pembeli Jaya', 'npwp' => '0123456789012345'];
        $vendor = ['name' => 'CV Pemasok', 'npwp' => '0987654321098765'];

        // 1 credit sale 30jt, PPN 12% x 11/12
        $sale = $tp->salesWithPpn(['trx_date' => '2025-01-10', 'price' => '30000000', 'cost' => '18000000', 'counterparty' => $buyer, 'document_number' => '04002500000000001', 'document_date' => '2025-01-10', 'idempotency_key' => 'inv-1']);
        // 2 cash sale
        $tp->salesWithPpn(['trx_date' => '2025-01-11', 'price' => '2500000', 'cost' => '1500000', 'receivable_account_id' => $this->id('kas_besar'), 'counterparty' => ['name' => 'Pembeli Eceran'], 'idempotency_key' => 'inv-2']);
        // 3 purchase inventory, creditable
        $tp->purchaseWithPpn(['trx_date' => '2025-01-05', 'price' => '20000000', 'counterparty' => $vendor, 'document_number' => '04002500000000101', 'document_date' => '2025-01-05', 'idempotency_key' => 'po-1']);
        // 4 purchase of service, PPh 23 withheld at accrual
        $tp->purchaseWithPpn(['trx_date' => '2025-01-12', 'price' => '5000000', 'cost_account_id' => $this->id('beban_jasa_profesional'), 'counterparty' => $vendor, 'document_number' => '04002500000000102', 'document_date' => '2025-01-12', 'withholding' => ['tax_code' => 'PPH23_JASA_TEKNIK'], 'idempotency_key' => 'po-2']);
        $this->manual('2025-01-20', [['utang_usaha_pihak_ketiga', 'D', '5450000'], ['bank_idr', 'K', '5450000']], 'bayar po-2');
        // 5 service accrued without wht, paid net of PPh 23
        $tp->purchaseWithPpn(['trx_date' => '2025-01-13', 'price' => '3000000', 'cost_account_id' => $this->id('beban_jasa_profesional'), 'counterparty' => $vendor, 'document_number' => '04002500000000103', 'document_date' => '2025-01-13', 'idempotency_key' => 'po-3']);
        $tp->vendorPaymentWithholding(['trx_date' => '2025-01-21', 'amount' => '3330000', 'counterparty' => $vendor, 'withholding' => ['tax_code' => 'PPH23_JASA_TEKNIK', 'gross' => '3000000'], 'idempotency_key' => 'pay-3']);
        // 6 service sale on credit, customer pays with PPh 23 withheld
        $tp->salesWithPpn(['trx_date' => '2025-01-14', 'price' => '8000000', 'revenue_account_id' => $this->id('pendapatan_jasa'), 'counterparty' => $buyer, 'idempotency_key' => 'inv-3']);
        $tp->customerPaymentWithholding(['trx_date' => '2025-01-25', 'amount' => '8880000', 'counterparty' => $buyer, 'withholding' => ['tax_code' => 'PPH23_JASA_TEKNIK', 'gross' => '8000000', 'document_number' => 'BP2500001'], 'idempotency_key' => 'rcv-3']);
        // 7 payroll TER
        $tp->payroll(['trx_date' => '2025-01-31', 'idempotency_key' => 'pay-jan', 'employees' => [
            ['name' => 'Andi', 'nik' => '3171000000000001', 'ptkp_status' => 'TK/0', 'gross' => '10000000', 'bpjs_employee' => '200000', 'bpjs_employer' => '400000'],
            ['name' => 'Budi', 'nik' => '3171000000000002', 'ptkp_status' => 'K/0', 'gross' => '7000000'],
        ]]);
        $this->manual('2025-01-31', [['utang_gaji', 'D', '16512500'], ['bank_idr', 'K', '16512500']], 'bayar gaji');
        // 8 PPh 25
        $tp->pph25Installment(['trx_date' => '2025-01-15', 'amount' => '1000000', 'idempotency_key' => 'pph25-jan']);
        // 9 reversal of a wrong cash sale (same masa)
        $wrong = $tp->salesWithPpn(['trx_date' => '2025-01-16', 'price' => '1000000', 'receivable_account_id' => $this->id('kas_besar'), 'idempotency_key' => 'inv-wrong']);
        app(JournalService::class)->reverse($wrong->id, 'salah input', 'original');
        // 10 nota retur on the credit sale
        $tp->salesReturn(['trx_date' => '2025-01-28', 'price' => '1000000', 'cost' => '600000', 'counterparty' => $buyer, 'reference_document_number' => '04002500000000001', 'idempotency_key' => 'ret-1']);
        $this->doctorClean('january');

        $netting = $tp->ppnNetting('2025-01');
        $this->assertNotNull($netting);
        $summary = app(TaxReportService::class)->ppnSummary('2025-01');
        $this->assertNotSame('0.00', $summary['keluaran']);

        $closing = app(ClosingService::class);
        $closing->closeMonth(2025, 1);
        $this->doctorClean('close-jan');

        $st = app(StatementService::class);
        $this->assertStatementsReconcile($st, '2025-01-01', '2025-01-31');

        for ($m = 2; $m <= 12; $m++) {
            $closing->closeMonth(2025, $m);
        }
        $closing->closeYear(2025);
        $this->doctorClean('close-year');

        $this->assertStatementsReconcile($st, '2025-01-01', '2025-12-31');
        $this->assertStatementsReconcile($st, '2026-01-01', '2026-01-31');
        $fp = $st->financialPosition('2026-01-31');
        $this->assertNull(collect($fp['rows'])->firstWhere('key', 'saldo_laba_belum_ditutup'));
        $profit = $st->profitOrLoss('2025-01-01', '2025-12-31')['totals']['laba_tahun_berjalan']['current'];
        $this->assertSame(\ESolution\LaravelAccounting\Support\Money::add('10000000', $profit), collect($fp['rows'])->firstWhere('code', '3104')['amounts']['current']);
        $this->assertSame('105000000.00', $st->cashFlow('2025-01-01', '2025-12-31')['totals']['kas_awal']['current']);
        $this->assertSame('150000000.00', collect($st->changesInEquity('2025-01-01', '2025-12-31')['rows'])->firstWhere('key', 'saldo_awal')['amounts']['current']['modal']);
    }

    private function assertStatementsReconcile(StatementService $st, string $from, string $to): void
    {
        $indirect = $st->cashFlow($from, $to);
        $direct = $st->cashFlow($from, $to, 'direct');
        foreach (['current', 'comparative'] as $c) {
            $this->assertTrue($indirect['checks']['is_reconciled'][$c], "indirect $from $c");
            $this->assertTrue($direct['checks']['is_reconciled'][$c], "direct $from $c");
            $this->assertSame($indirect['totals']['kenaikan_bersih'][$c], $direct['totals']['kenaikan_bersih'][$c], "direct = indirect $from $c");
            $this->assertTrue($st->changesInEquity($from, $to)['checks']['matches_financial_position'][$c], "equity $from $c");
            $this->assertTrue($st->financialPosition($to)['checks']['is_balanced'][$c], "position $to $c");
        }
        $this->assertTrue($st->trialBalance($from, $to)['checks']['is_balanced'], "trial balance $from");
    }

    public function test_opening_dated_day_before(): void
    {
        $this->artisan('accounting:install', ['--industry' => 'dagang', '--entity' => 'pt', '--tier' => 'sak_ep', '--no-interaction' => true])->assertSuccessful();
        app(OpeningBalanceService::class)->import([
            ['account_code' => '110103', 'debit' => '100000000', 'credit' => '0'],
            ['account_code' => '3101', 'debit' => '0', 'credit' => '100000000'],
        ], '2024-12-31');
        $cf = app(StatementService::class)->cashFlow('2025-01-01', '2025-01-31');
        $eq = app(StatementService::class)->changesInEquity('2025-01-01', '2025-01-31');
        $cfy = app(StatementService::class)->cashFlow('2025-01-01', '2025-12-31');
        $this->assertSame('100000000.00', $cf['totals']['kas_awal']['current']);
        $this->assertSame('100000000.00', $cfy['totals']['kas_awal']['current']);
        $this->assertSame('100000000.00', $eq['rows'][0]['amounts']['current']['total']);
    }
}
