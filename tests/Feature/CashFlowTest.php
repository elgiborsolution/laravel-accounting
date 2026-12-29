<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Tests\Support\SeedsLedger;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

class CashFlowTest extends TestCase
{
    use RefreshDatabase;
    use SeedsLedger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedLedgerAccounts();

        $this->postJournal('2026-01-05', 'cash', 'capital', 10000);    // financing +10000
        $this->postJournal('2026-01-10', 'receivable', 'revenue', 3000); // credit sale
        $this->postJournal('2026-01-15', 'cash', 'receivable', 1000);  // collection
        $this->postJournal('2026-01-20', 'expense', 'payable', 800);   // unpaid expense
        $this->postJournal('2026-01-25', 'equipment', 'cash', 4000);   // investing -4000
        $this->postJournal('2026-01-26', 'cash', 'loan', 2000);        // financing +2000
        $this->postJournal('2026-01-31', 'expense', 'depreciation', 100); // non-cash
        $this->postJournal('2026-02-10', 'cash', 'revenue', 500);
    }

    public function test_indirect_cash_flow_sections_and_reconciliation(): void
    {
        $response = $this->getJson('/api/accounting/reports/cash-flow?year=2026&month=1')->assertOk();

        $response->assertJsonPath('data.method', 'indirect')
            ->assertJsonPath('data.data.operating.net_income', '2100.00')
            ->assertJsonPath('data.data.operating.total_operating', '1000.00') // 2100 - 2000 AR + 800 AP + 100 depreciation
            ->assertJsonPath('data.data.investing.total_investing', '-4000.00')
            ->assertJsonPath('data.data.financing.total_financing', '12000.00')
            ->assertJsonPath('data.net_change_in_cash', '9000.00')
            ->assertJsonPath('data.reconciliation.opening_cash', '0.00')
            ->assertJsonPath('data.reconciliation.closing_cash', '9000.00')
            ->assertJsonPath('data.reconciliation.difference', '0.00')
            ->assertJsonPath('data.reconciliation.is_reconciled', true);

        $adjustments = collect($response->json('data.data.operating.adjustments'))->pluck('amount', 'code');
        $this->assertEquals(['1101' => -2000, '2001' => 800, '1251' => 100], $adjustments->all());
    }

    public function test_reconciliation_flags_cash_not_explained_by_the_classification(): void
    {
        // Closed-month snapshot says cash ended at 9999 but the lines explain only 9000.
        \ESolution\LaravelAccounting\Models\MonthlyBalance::create([
            'fiscal_year' => 2026, 'fiscal_month' => 1, 'account_id' => $this->acc['cash']->id,
            'opening_balance' => 0, 'total_debit' => 13000, 'total_credit' => 4000, 'ending_balance' => 9999, 'journal_count' => 4,
        ]);

        $this->getJson('/api/accounting/reports/cash-flow?year=2026&month=1')
            ->assertJsonPath('data.net_change_in_cash', '9000.00')
            ->assertJsonPath('data.reconciliation.closing_cash', '9999.00')
            ->assertJsonPath('data.reconciliation.difference', '999.00')
            ->assertJsonPath('data.reconciliation.is_reconciled', false);
    }

    public function test_cash_set_comes_from_account_tags_and_still_reconciles(): void
    {
        // Tag receivables as cash too (X3: classification is per account tag, not config category lists):
        // AR collections then look like internal transfers, and the closing balance of the tagged set is
        // still checked independently.
        // The account has postings: reclassifying goes through the explicit (audited) unlock path.
        \ESolution\LaravelAccounting\Models\Account::withoutStructureLock(fn () => $this->acc['receivable']->update(['cash_flow_tag' => 'cash']));

        $this->getJson('/api/accounting/reports/cash-flow?year=2026&month=1')
            ->assertJsonPath('data.reconciliation.closing_cash', '11000.00')
            ->assertJsonPath('data.net_change_in_cash', '11000.00')
            ->assertJsonPath('data.reconciliation.is_reconciled', true);
    }

    public function test_opening_cash_carries_into_the_next_period(): void
    {
        $this->getJson('/api/accounting/reports/cash-flow?start_date=2026-02-01&end_date=2026-02-28')
            ->assertOk()
            ->assertJsonPath('data.reconciliation.opening_cash', '9000.00')
            ->assertJsonPath('data.net_change_in_cash', '500.00')
            ->assertJsonPath('data.reconciliation.closing_cash', '9500.00')
            ->assertJsonPath('data.reconciliation.is_reconciled', true);
    }
}
