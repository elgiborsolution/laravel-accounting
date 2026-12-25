<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Tests\Support\SeedsLedger;
use ESolution\LaravelAccounting\Tests\TestCase;
use ESolution\LaravelAccounting\Models\MonthlyBalance;
use ESolution\LaravelAccounting\Services\ClosingService;
use Illuminate\Foundation\Testing\RefreshDatabase;

class ReportsTest extends TestCase
{
    use RefreshDatabase;
    use SeedsLedger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedLedgerAccounts();

        // 2025: capital 1000, sales 300, rent 100  => 2025 earnings 200
        $this->postJournal('2025-03-01', 'cash', 'capital', 1000);
        $this->postJournal('2025-06-01', 'cash', 'revenue', 300);
        $this->postJournal('2025-06-02', 'expense', 'cash', 100);
        // 2026 (open months, nothing closed): sales 500 in Jan, rent 50 in Feb
        $this->postJournal('2026-01-15', 'cash', 'revenue', 500);
        $this->postJournal('2026-02-10', 'expense', 'cash', 50);
    }

    public function test_trial_balance_includes_open_month_postings(): void
    {
        $this->getJson('/api/accounting/reports/trial-balance?year=2026&month=2')
            ->assertOk()
            ->assertJsonPath('data.total_assets', 1650)
            ->assertJsonPath('data.total_equity', 1000);
    }

    public function test_profit_and_loss_covers_only_the_requested_period(): void
    {
        $this->getJson('/api/accounting/reports/profit-loss?year=2026&month=1')
            ->assertOk()
            ->assertJsonPath('data.net_income', 500);

        $this->getJson('/api/accounting/reports/profit-loss?start_date=2026-01-01&end_date=2026-02-28')
            ->assertOk()
            ->assertJsonPath('data.net_income', 450);

        $this->getJson('/api/accounting/reports/profit-loss?start_date=2025-01-01&end_date=2025-12-31')
            ->assertOk()
            ->assertJsonPath('data.net_income', 200);
    }

    public function test_balance_sheet_includes_earnings_and_balances(): void
    {
        $response = $this->getJson('/api/accounting/reports/balance-sheet?year=2026&month=2')->assertOk();

        $response->assertJsonPath('data.total_assets', 1650)
            ->assertJsonPath('data.data.retained_earnings', 200)
            ->assertJsonPath('data.data.current_year_earnings', 450)
            ->assertJsonPath('data.total_equity', 1650)
            ->assertJsonPath('data.total_liabilities_and_equity', 1650);
    }

    public function test_general_ledger_opening_balance_comes_from_posted_lines(): void
    {
        $this->getJson("/api/accounting/reports/general-ledger?account_id={$this->acc['cash']->id}&start_date=2026-02-01&end_date=2026-02-28")
            ->assertOk()
            ->assertJsonPath('data.opening_balance', 1700);
    }

    public function test_month_close_snapshots_match_computed_balances(): void
    {
        $closing = app(\ESolution\LaravelAccounting\Services\ClosingService::class);
        foreach ([[2025, 3], [2025, 4], [2025, 5], [2025, 6], [2025, 7], [2025, 8], [2025, 9], [2025, 10], [2025, 11], [2025, 12], [2026, 1]] as [$y, $m]) {
            $closing->closeMonth($y, $m, 7);
        }

        $cash = \ESolution\LaravelAccounting\Models\MonthlyBalance::where(['fiscal_year' => 2026, 'fiscal_month' => 1, 'account_id' => $this->acc['cash']->id])->firstOrFail();
        $this->assertEquals(1700, (float) $cash->ending_balance); // debit-normal asset
        $this->assertSame('7', (string) $cash->closed_by);

        // Closed January snapshot + open February lines.
        $this->getJson('/api/accounting/reports/balance-sheet?year=2026&month=2')
            ->assertJsonPath('data.total_assets', 1650)
            ->assertJsonPath('data.total_liabilities_and_equity', 1650);
    }

    public function test_closing_a_month_without_earlier_closes_uses_posted_lines_for_opening(): void
    {
        app(ClosingService::class)->closeMonth(2026, 2);

        $cash = MonthlyBalance::where(['fiscal_year' => 2026, 'fiscal_month' => 2, 'account_id' => $this->acc['cash']->id])->firstOrFail();
        $this->assertEquals(1700, (float) $cash->opening_balance);
        $this->assertEquals(1650, (float) $cash->ending_balance);
    }

    public function test_reopened_month_reports_postings_made_after_reopen(): void
    {
        $closing = app(ClosingService::class);
        $closing->closeMonth(2026, 1);
        $closing->reopenMonth(2026, 1);

        $this->postJournal('2026-01-20', 'cash', 'revenue', 25);

        $this->assertSame(0, MonthlyBalance::where(['fiscal_year' => 2026, 'fiscal_month' => 1])->count());
        $this->getJson('/api/accounting/reports/trial-balance?year=2026&month=1')
            ->assertJsonPath('data.total_assets', 1725);
    }

    public function test_cash_flow_is_reported_as_not_supported(): void
    {
        $this->getJson('/api/accounting/reports/cash-flow?year=2026&month=2')
            ->assertStatus(501)
            ->assertJsonPath('data', null);
    }
}
