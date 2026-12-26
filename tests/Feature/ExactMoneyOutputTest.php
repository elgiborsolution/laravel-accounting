<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Models\MonthlyBalance;
use ESolution\LaravelAccounting\Tests\Support\SeedsLedger;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

/** API/report amounts are exact decimal strings at the money scale, never JSON floats. */
class ExactMoneyOutputTest extends TestCase
{
    use RefreshDatabase;
    use SeedsLedger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedLedgerAccounts();
    }

    public function test_large_balance_is_an_exact_string_in_account_and_report_json(): void
    {
        MonthlyBalance::create([
            'fiscal_year' => 2026,
            'fiscal_month' => 7,
            'account_id' => $this->acc['cash']->id,
            'opening_balance' => '12345678901234.56',
            'total_debit' => '0',
            'total_credit' => '0',
            'ending_balance' => '12345678901234.56',
            'journal_count' => 0,
            'closed_at' => now(),
        ]);

        $item = collect($this->getJson('/api/accounting/accounts?with=balance&year=2026&month=7')->assertOk()->json('data'))
            ->firstWhere('id', $this->acc['cash']->id);

        $this->assertSame('12345678901234.56', data_get($item, 'balance.opening_balance'));
        $this->assertSame('12345678901234.56', data_get($item, 'balance.ending_balance'));
        $this->assertSame('0.00', data_get($item, 'balance.total_debit'));

        $this->getJson("/api/accounting/accounts/{$this->acc['cash']->id}?year=2026&month=7")
            ->assertOk()
            ->assertJsonPath('data.balance.ending_balance', '12345678901234.56');

        $this->getJson('/api/accounting/reports/trial-balance?year=2026&month=7')
            ->assertOk()
            ->assertJsonPath('data.total_assets', '12345678901234.56');

        $this->getJson("/api/accounting/reports/general-ledger?account_id={$this->acc['cash']->id}&start_date=2026-07-01&end_date=2026-07-31")
            ->assertOk()
            ->assertJsonPath('data.opening_balance', '12345678901234.56');
    }

    public function test_sum_of_point_one_and_point_two_is_exact_in_report_json(): void
    {
        $this->postJournal('2026-03-10', 'cash', 'revenue', '0.1');
        $this->postJournal('2026-03-11', 'cash', 'revenue', '0.2');

        $this->getJson('/api/accounting/reports/profit-loss?year=2026&month=3')
            ->assertOk()
            ->assertJsonPath('data.net_income', '0.30');

        $this->getJson('/api/accounting/reports/balance-sheet?year=2026&month=3')
            ->assertOk()
            ->assertJsonPath('data.total_assets', '0.30')
            ->assertJsonPath('data.data.current_year_earnings', '0.30');

        $this->getJson('/api/accounting/reports/cash-flow?year=2026&month=3')
            ->assertOk()
            ->assertJsonPath('data.data.operating.net_income', '0.30')
            ->assertJsonPath('data.reconciliation.closing_cash', '0.30');

        $this->assertStringContainsString('"net_income":"0.30"', $this->getJson('/api/accounting/reports/profit-loss?year=2026&month=3')->getContent());
    }
}
