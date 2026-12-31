<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Exceptions\AccountingConfigurationException;
use ESolution\LaravelAccounting\Exceptions\FiscalYearClosedException;
use ESolution\LaravelAccounting\Exceptions\FiscalYearNotClosableException;
use ESolution\LaravelAccounting\Models\JournalEntryDetail;
use ESolution\LaravelAccounting\Services\ClosingService;
use ESolution\LaravelAccounting\Tests\Support\SeedsLedger;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

class YearEndCloseTest extends TestCase
{
    use RefreshDatabase;
    use SeedsLedger;

    private ClosingService $closing;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedLedgerAccounts();
        $this->closing = app(ClosingService::class);

        $this->postJournal('2025-03-01', 'cash', 'capital', 1000);
        $this->postJournal('2025-06-01', 'cash', 'revenue', 300);
        $this->postJournal('2025-06-02', 'expense', 'cash', 100);
        $this->postJournal('2026-01-15', 'cash', 'revenue', 500);
    }

    private function closeMonthsOf2025(): void
    {
        for ($m = 1; $m <= 12; $m++) {
            $this->closing->closeMonth(2025, $m);
        }
    }

    public function test_requires_all_months_closed(): void
    {
        $this->closing->closeMonth(2025, 1);

        $this->expectException(FiscalYearNotClosableException::class);
        $this->closing->closeYear(2025);
    }

    public function test_close_year_moves_profit_to_retained_earnings_without_double_counting(): void
    {
        $this->closeMonthsOf2025();
        $closing = $this->closing->closeYear(2025);

        $lines = JournalEntryDetail::where('journal_entry_id', $closing->journal_entry_id)->get()->keyBy('account_id');
        $this->assertEquals(300, (float) $lines[$this->acc['revenue']->id]->debit);
        $this->assertEquals(100, (float) $lines[$this->acc['expense']->id]->credit);
        $this->assertEquals(200, (float) $lines[$this->acc['retained']->id]->credit);

        // P&L for the closed year is unchanged by the closing journal.
        $this->getJson('/api/accounting/reports/profit-loss?start_date=2025-01-01&end_date=2025-12-31')
            ->assertJsonPath('data.net_income', '200.00');

        // Year end: profit sits in the retained-earnings account only.
        $this->getJson('/api/accounting/reports/balance-sheet?year=2025&month=12')
            ->assertJsonPath('data.total_assets', '1200.00')
            ->assertJsonPath('data.data.retained_earnings', '0.00')
            ->assertJsonPath('data.data.current_year_earnings', '0.00')
            ->assertJsonPath('data.total_equity', '1200.00');

        // Next year: closed snapshot + open lines; current-year earnings only for 2026.
        $this->getJson('/api/accounting/reports/balance-sheet?year=2026&month=2')
            ->assertJsonPath('data.total_assets', '1700.00')
            ->assertJsonPath('data.data.retained_earnings', '0.00')
            ->assertJsonPath('data.data.current_year_earnings', '500.00')
            ->assertJsonPath('data.total_equity', '1700.00');

        // Cash flow across the close stays reconciled (closing journal excluded).
        $this->getJson('/api/accounting/reports/cash-flow?start_date=2025-01-01&end_date=2026-02-28')
            ->assertJsonPath('data.data.operating.net_income', '700.00')
            ->assertJsonPath('data.reconciliation.is_reconciled', true);
    }

    public function test_close_year_is_idempotent_and_blocks_month_reopen(): void
    {
        $this->closeMonthsOf2025();
        $this->closing->closeYear(2025);

        try {
            $this->closing->closeYear(2025);
            $this->fail('Year closed twice.');
        } catch (FiscalYearClosedException) {
        }

        $this->expectException(FiscalYearClosedException::class);
        $this->closing->reopenMonth(2025, 12);
    }

    public function test_reopen_year_reverses_the_closing_journal(): void
    {
        $this->closeMonthsOf2025();
        $this->closing->closeYear(2025);

        $reversal = \ESolution\LaravelAccounting\Facades\Accounting::actingAs('job:year', fn () => $this->closing->reopenYear(2025));

        $this->assertTrue((bool) $reversal->is_reversal);
        $this->assertSame('job:year', $reversal->fresh()->posted_by); // 5.3
        $this->getJson('/api/accounting/reports/balance-sheet?year=2026&month=2')
            ->assertJsonPath('data.data.retained_earnings', '200.00')
            ->assertJsonPath('data.data.current_year_earnings', '500.00')
            ->assertJsonPath('data.total_equity', '1700.00');

        // Can be closed again.
        $this->assertNotNull($this->closing->closeYear(2025)->journal_entry_id);
    }

    public function test_refuses_when_an_earlier_year_with_pnl_is_not_closed(): void
    {
        $this->closeMonthsOf2025();
        for ($m = 1; $m <= 12; $m++) {
            $this->closing->closeMonth(2026, $m);
        }

        try {
            $this->closing->closeYear(2026);
            $this->fail('FY2026 closed while FY2025 (with P&L) is open.');
        } catch (FiscalYearNotClosableException $e) {
            $this->assertStringContainsString('2025', $e->getMessage());
        }

        $this->closing->closeYear(2025);

        // Later closed snapshots were shifted by the 2025 closing journal.
        $this->getJson('/api/accounting/reports/balance-sheet?year=2026&month=2')
            ->assertJsonPath('data.data.retained_earnings', '0.00')
            ->assertJsonPath('data.data.current_year_earnings', '500.00')
            ->assertJsonPath('data.total_equity', '1700.00')
            ->assertJsonPath('data.total_assets', '1700.00');

        $this->assertNotNull($this->closing->closeYear(2026)->journal_entry_id);
        $this->getJson('/api/accounting/reports/balance-sheet?year=2026&month=12')
            ->assertJsonPath('data.data.current_year_earnings', '0.00')
            ->assertJsonPath('data.total_equity', '1700.00');
        $this->getJson('/api/accounting/reports/trial-balance?year=2026&month=12')
            ->assertJsonPath('data.total_equity', '1700.00');
    }

    public function test_concurrent_duplicate_close_maps_to_409_exception(): void
    {
        $this->closeMonthsOf2025();
        // Simulate the race: another transaction inserted the record after our existence check.
        \ESolution\LaravelAccounting\Models\FiscalYearClosing::creating(function ($model) {
            \Illuminate\Support\Facades\DB::table('acc_fiscal_year_closings')->insert([
                'id' => (string) \Illuminate\Support\Str::uuid(), 'fiscal_year' => $model->fiscal_year, 'closed_at' => now(),
            ]);
        });

        $this->expectException(FiscalYearClosedException::class);
        $this->closing->closeYear(2025);
    }

    public function test_command_runs_for_a_tenant(): void
    {
        $this->registerTenant('tenant-a');
        $this->closeMonthsOf2025();

        $this->artisan('accounting:close-year', ['year' => 2025, '--tenant' => 'missing'])->assertFailed();
        $this->artisan('accounting:close-year', ['year' => 2025, '--tenant' => 'tenant-a'])->assertSuccessful();
        $this->assertSame('tenant-a', tenancy()->tenant->getKey());
    }

    public function test_retained_earnings_account_must_be_postable_equity(): void
    {
        $this->closeMonthsOf2025();
        config()->set('accounting.closing.retained_earnings_account', '1001'); // cash, not equity

        $this->expectException(AccountingConfigurationException::class);
        $this->closing->closeYear(2025);
    }

    public function test_close_year_route_and_command(): void
    {
        $route = $this->app['router']->getRoutes()->getByName('periods.close-year');
        $this->assertContains('can:Accounting.Periods.CloseYear', $route->gatherMiddleware());

        $this->postJson('/api/accounting/periods/2025/close-year')
            ->assertStatus(409)
            ->assertJsonPath('code', 'FISCAL_YEAR_NOT_CLOSABLE');

        $this->closeMonthsOf2025();
        $this->postJson('/api/accounting/periods/2025/close-year')->assertCreated();

        $this->artisan('accounting:close-year', ['year' => 2025])->assertFailed();
        $this->artisan('accounting:close-year', ['year' => 2025, '--reopen' => true])->assertSuccessful();
        $this->artisan('accounting:close-year', ['year' => 2025])->assertSuccessful();
    }

    public function test_closing_journal_cannot_be_reversed_outside_reopen_year(): void
    {
        $this->closeMonthsOf2025();
        $closing = $this->closing->closeYear(2025);

        // Would bypass Accounting.Periods.ReopenYear and leave the FiscalYearClosing record behind.
        $this->postJson("/api/accounting/journals/{$closing->journal_entry_id}/reverse", ['reason' => 'x', 'date' => 'original'])
            ->assertStatus(409)->assertJsonPath('code', 'JOURNAL_NOT_REVERSIBLE');

        $this->assertNotNull($this->closing->reopenYear(2025));
    }

    public function test_reopen_year_refuses_an_already_reversed_closing_journal(): void
    {
        $this->closeMonthsOf2025();
        $closing = $this->closing->closeYear(2025);
        // 4.x data: the closing journal was reversed by hand before 5.0.
        \ESolution\LaravelAccounting\Models\JournalEntry::find($closing->journal_entry_id)->update(['status' => \ESolution\LaravelAccounting\Enums\JournalStatus::REVERSED]);

        $this->expectException(\ESolution\LaravelAccounting\Exceptions\JournalAlreadyReversedException::class);
        $this->closing->reopenYear(2025);
    }
}
