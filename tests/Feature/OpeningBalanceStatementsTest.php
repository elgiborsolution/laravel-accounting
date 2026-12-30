<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Services\OpeningBalanceService;
use ESolution\LaravelAccounting\Services\ReportService;
use ESolution\LaravelAccounting\Services\StatementService;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Support\Facades\File;

/**
 * Release review B1: an opening balance dated ON the cut-over date (the documented `--date=2026-01-01`) is the
 * saldo awal of every report whose period contains that date, never period activity.
 */
class OpeningBalanceStatementsTest extends TestCase
{
    protected function tearDown(): void
    {
        File::delete(config_path('accounting.php'));

        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('accounting:install', ['--industry' => 'dagang', '--entity' => 'pt', '--tier' => 'sak_ep', '--no-interaction' => true])->assertSuccessful();
        app(OpeningBalanceService::class)->import([
            ['account_code' => '110101', 'debit' => '5000000', 'credit' => '0'],      // kas
            ['account_code' => '110103', 'debit' => '100000000', 'credit' => '0'],    // bank
            ['account_code' => '110401', 'debit' => '30000000', 'credit' => '0'],     // persediaan
            ['account_code' => '120104', 'debit' => '50000000', 'credit' => '0'],     // aset tetap
            ['account_code' => '120204', 'debit' => '0', 'credit' => '10000000'],     // akumulasi penyusutan
            ['account_code' => '210101', 'debit' => '0', 'credit' => '15000000'],     // utang usaha
            ['account_code' => '3101', 'debit' => '0', 'credit' => '150000000'],      // modal saham
            ['account_code' => '3104', 'debit' => '0', 'credit' => '10000000'],       // saldo laba
        ], '2025-01-01');
    }

    public function test_first_year_cash_flow_starts_from_the_opening_cash_and_has_no_opening_activity(): void
    {
        foreach (['indirect', 'direct'] as $method) {
            $cf = app(StatementService::class)->cashFlow('2025-01-01', '2025-12-31', $method);
            $this->assertSame('105000000.00', $cf['totals']['kas_awal']['current'], $method);
            foreach (['net_operating', 'net_investing', 'net_financing', 'kenaikan_bersih'] as $key) {
                $this->assertSame('0.00', $cf['totals'][$key]['current'], "$method $key");
            }
            $this->assertTrue($cf['checks']['is_reconciled']['current'], $method);
        }

        // Next year: the comparative column (2025) is clean too.
        $next = app(StatementService::class)->cashFlow('2026-01-01', '2026-12-31');
        $this->assertSame('105000000.00', $next['totals']['kas_awal']['current']);
        $this->assertSame('105000000.00', $next['totals']['kas_awal']['comparative']);
        $this->assertSame('0.00', $next['totals']['net_financing']['comparative']);

        // Legacy 4.x-shape report agrees.
        $legacy = app(ReportService::class)->cashFlow(null, null, '2025-01-01', '2025-01-31');
        $this->assertSame('105000000.00', $legacy['reconciliation']['opening_cash']);
        $this->assertSame('0.00', $legacy['net_change_in_cash']);
        $this->assertTrue($legacy['reconciliation']['is_reconciled']);
    }

    public function test_changes_in_equity_shows_the_opening_as_saldo_awal(): void
    {
        $eq = app(StatementService::class)->changesInEquity('2025-01-01', '2025-12-31');
        $rows = collect($eq['rows'])->keyBy('key');

        $this->assertSame('150000000.00', $rows['saldo_awal']['amounts']['current']['modal']);
        $this->assertSame('10000000.00', $rows['saldo_awal']['amounts']['current']['saldo_laba']);
        $this->assertSame('0.00', $rows['setoran_modal']['amounts']['current']['total']);
        $this->assertSame('0.00', $rows['mutasi_lainnya']['amounts']['current']['total']);
        $this->assertSame('160000000.00', $rows['saldo_akhir']['amounts']['current']['total']);
        $this->assertTrue($eq['checks']['matches_financial_position']['current']);
    }

    public function test_trial_balance_and_general_ledger_carry_the_opening_in_the_opening_columns(): void
    {
        $st = app(StatementService::class);
        $tb = $st->trialBalance('2025-01-01', '2025-01-31');
        $this->assertSame('185000000.00', $tb['totals']['opening_debit']);
        $this->assertSame('185000000.00', $tb['totals']['opening_credit']);
        $this->assertSame('0.00', $tb['totals']['movement_debit']);
        $this->assertSame('185000000.00', $tb['totals']['closing_debit']);
        $this->assertTrue($tb['checks']['is_balanced']);

        $bank = collect($tb['rows'])->firstWhere('code', '110103');
        $gl = $st->generalLedger($bank['account_id'], '2025-01-01', '2025-01-31');
        $this->assertSame('100000000.00', $gl['opening_balance']);
        $this->assertSame('100000000.00', $gl['closing_balance']);
        $this->assertSame([], $gl['rows']);
        $this->assertSame('0.00', $gl['totals']['debit']);
    }
}
