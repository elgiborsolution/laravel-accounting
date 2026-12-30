<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Models\JournalEntryDetail;
use ESolution\LaravelAccounting\Services\AccountBalanceService;
use ESolution\LaravelAccounting\Services\ClosingService;
use ESolution\LaravelAccounting\Services\JournalService;
use ESolution\LaravelAccounting\Tests\Support\SeedsLedger;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Journal dimensions + multi-currency (D2) and the daily balance table (D3, X6). */
class DimensionsAndDailyBalancesTest extends TestCase
{
    use RefreshDatabase;
    use SeedsLedger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedLedgerAccounts();
    }

    private function journal(array $header, array $debitLine, array $creditLine = [], string $amount = '100.00'): JournalEntry
    {
        return app(JournalService::class)->journalManual($header + [
            'trx_date' => '2026-07-10',
            'details' => [
                $debitLine + ['account_id' => $this->acc['cash']->id, 'type' => 'D', 'amount' => $amount],
                $creditLine + ['account_id' => $this->acc['revenue']->id, 'type' => 'K', 'amount' => $amount],
            ],
        ]);
    }

    private function money($value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    public function test_dimensions_are_stored_and_copied_to_the_reversal(): void
    {
        $journal = $this->journal(
            ['entity_id' => 'PT-A', 'branch_id' => 'JKT'],
            ['project_id' => 'P1', 'cost_center_id' => 'CC1', 'counterparty_type' => 'customer', 'counterparty_id' => 'C-9'],
            ['project_id' => 'P1'],
        );

        $line = JournalEntryDetail::where('journal_entry_id', $journal->id)->where('account_id', $this->acc['cash']->id)->first();
        $this->assertSame(['PT-A', 'JKT'], [$journal->entity_id, $journal->branch_id]);
        $this->assertSame(['P1', 'CC1', 'customer', 'C-9', 'IDR'], [$line->project_id, $line->cost_center_id, $line->counterparty_type, $line->counterparty_id, $line->currency_code]);

        $reversal = app(JournalService::class)->reverse($journal->id, 'x', 'original');
        $mirror = JournalEntryDetail::where('journal_entry_id', $reversal->id)->where('account_id', $this->acc['cash']->id)->first();
        $this->assertSame(['PT-A', 'JKT'], [$reversal->entity_id, $reversal->branch_id]);
        $this->assertSame(['P1', 'CC1', 'C-9'], [$mirror->project_id, $mirror->cost_center_id, $mirror->counterparty_id]);
        $this->assertSame('100.00', $this->money($mirror->getRawOriginal('credit')));
    }

    public function test_foreign_currency_lines_need_a_rate_and_compute_the_book_amount(): void
    {
        $usd = ['currency_code' => 'USD', 'exchange_rate' => '15500.123456', 'amount_foreign' => '10.00', 'amount' => null];
        $journal = $this->journal([], $usd, ['amount' => '155001.23']);

        $line = JournalEntryDetail::where('journal_entry_id', $journal->id)->where('account_id', $this->acc['cash']->id)->first();
        $this->assertSame('155001.23', $this->money($line->getRawOriginal('debit')));
        $this->assertSame('10.00', $this->money($line->getRawOriginal('debit_foreign')));
        $this->assertSame('15500.123456', number_format((float) $line->getRawOriginal('exchange_rate'), 6, '.', ''));

        foreach ([
            ['currency_code' => 'USD'], // no rate
            ['currency_code' => 'IDR', 'exchange_rate' => '2'], // base must be rate 1
            ['currency_code' => 'USD', 'exchange_rate' => '2', 'amount_foreign' => '10.00', 'amount' => '25.00'], // mismatch
        ] as $bad) {
            try {
                $this->journal([], $bad);
                $this->fail('Accepted '.json_encode($bad));
            } catch (ValidationException|\ESolution\LaravelAccounting\Exceptions\AccountingException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_exponent_currency_values_get_the_localized_message(): void
    {
        // Release re-review: "1e1" passed is_numeric() and surfaced Money's / bcmath's English error (or a 500).
        foreach ([
            ['currency_code' => 'USD', 'exchange_rate' => '2', 'amount_foreign' => '1e1', 'amount' => null],
            ['currency_code' => 'USD', 'exchange_rate' => '1e4', 'amount_foreign' => '10', 'amount' => null],
            ['currency_code' => 'IDR', 'exchange_rate' => '1e0'],
        ] as $bad) {
            try {
                $this->journal([], $bad);
                $this->fail('Accepted '.json_encode($bad));
            } catch (ValidationException $e) {
                $message = collect($e->errors())->flatten()->implode(' ');
                $this->assertStringNotContainsString('must be', $message);
                $this->assertMatchesRegularExpression('/kurs|Kurs|Mata uang/u', $message, json_encode($bad));
            }
        }
    }

    public function test_disabled_dimensions_are_ignored(): void
    {
        config(['accounting.dimensions.project' => false, 'accounting.dimensions.branch' => false]);

        $journal = $this->journal(['branch_id' => 'JKT'], ['project_id' => 'P1']);

        $this->assertNull($journal->fresh()->branch_id);
        $this->assertSame([null], JournalEntryDetail::where('journal_entry_id', $journal->id)->distinct()->pluck('project_id')->all());
    }

    public function test_reports_filter_by_branch_and_by_untracked_project(): void
    {
        $this->journal(['branch_id' => 'JKT'], ['project_id' => 'P1'], ['project_id' => 'P1'], '100.00');
        $this->journal(['branch_id' => 'SBY'], ['project_id' => 'P2'], ['project_id' => 'P2'], '40.00');

        $this->getJson('/api/accounting/reports/profit-loss?year=2026&month=7')->assertJsonPath('data.net_income', '140.00');
        // Branch is in the daily table; project is not (line totals path).
        $this->getJson('/api/accounting/reports/profit-loss?year=2026&month=7&branch_id=JKT')->assertJsonPath('data.net_income', '100.00');
        $this->getJson('/api/accounting/reports/profit-loss?year=2026&month=7&project_id=P2')->assertJsonPath('data.net_income', '40.00');
        $this->getJson('/api/accounting/reports/profit-loss?year=2026&month=7&branch_id=JKT&project_id=P2')->assertJsonPath('data.net_income', '0.00');

        $balance = app(AccountBalanceService::class)->getExactBalances([$this->acc['cash']->id], 2026, 7, ['branch_id' => 'SBY'])->first();
        $this->assertSame('40.00', $balance['ending_balance']);
    }

    public function test_daily_rows_follow_post_and_reversal(): void
    {
        $journal = $this->journal(['branch_id' => 'JKT'], []);
        $row = fn () => DB::table('acc_daily_balances')->where('account_id', $this->acc['cash']->id)->where('balance_date', '2026-07-10')->first();

        $this->assertSame(['100.00', '0.00', 'JKT'], [$this->money($row()->debit), $this->money($row()->credit), $row()->branch_id]);

        app(JournalService::class)->reverse($journal->id, 'x', 'original');
        $this->assertSame(['100.00', '100.00'], [$this->money($row()->debit), $this->money($row()->credit)]);

        $draft = app(JournalService::class)->journalManual(['post' => false, 'trx_date' => '2026-07-10', 'details' => [
            ['account_id' => $this->acc['cash']->id, 'type' => 'D', 'amount' => 5],
            ['account_id' => $this->acc['revenue']->id, 'type' => 'K', 'amount' => 5],
        ]]);
        $this->assertSame('100.00', $this->money($row()->debit), 'Drafts are not in the daily table.');
        $this->assertNotNull($draft);
    }

    public function test_rebuild_command_recreates_identical_rows(): void
    {
        $this->journal(['branch_id' => 'JKT'], [], [], '10.00');
        $this->journal([], [], [], '20.00');
        $snapshot = fn () => DB::table('acc_daily_balances')->orderBy('account_id')->orderBy('branch_id')
            ->get(['account_id', 'balance_date', 'branch_id', 'debit', 'credit', 'is_closing'])
            ->map(fn ($r) => [$r->account_id, (string) $r->balance_date, $r->branch_id, $this->money($r->debit), $this->money($r->credit), (bool) $r->is_closing])->all();

        $before = $snapshot();
        DB::table('acc_daily_balances')->update(['debit' => 999]);

        $this->artisan('accounting:rebuild-balances')->assertSuccessful();
        $this->assertSame($before, $snapshot());

        $this->artisan('accounting:rebuild-balances', ['--from' => '2026-08-01'])->assertSuccessful();
        $this->assertSame($before, $snapshot());
    }

    public function test_balances_read_the_daily_table_without_date_functions(): void
    {
        // X6: no strftime()/YEAR()/MONTH() on trx_date; reads use the daily table for unfiltered/tracked filters.
        $this->journal([], []);
        DB::table('acc_daily_balances')->where('account_id', $this->acc['cash']->id)->update(['debit' => 777]);

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = strtolower($query->sql);
        });

        $balance = app(AccountBalanceService::class)->getExactBalances([$this->acc['cash']->id], 2026, 7)->first();

        $this->assertSame('777.00', $balance['ending_balance'], 'Balance must come from acc_daily_balances.');
        foreach ($queries as $sql) {
            $this->assertStringNotContainsString('strftime', $sql);
            $this->assertDoesNotMatchRegularExpression('/\b(year|month)\s*\(/', $sql);
        }
    }

    public function test_year_end_closing_journals_are_flagged_and_excluded_from_profit_and_loss(): void
    {
        $this->journal(['trx_date' => '2025-06-10'], []);
        for ($m = 1; $m <= 12; $m++) {
            app(ClosingService::class)->closeMonth(2025, $m);
        }
        app(ClosingService::class)->closeYear(2025);

        $this->assertTrue(DB::table('acc_daily_balances')->where('is_closing', true)->exists());
        $this->getJson('/api/accounting/reports/profit-loss?start_date=2025-01-01&end_date=2025-12-31')->assertJsonPath('data.net_income', '100.00');
    }

    public function test_daily_migration_backfills_existing_journals(): void
    {
        $this->journal([], []);
        $migration = require __DIR__.'/../../database/migrations/accounting/2026_12_30_000021_create_acc_daily_balances_table.php';

        $migration->down();
        $migration->up();

        $this->assertSame('100.00', $this->money(DB::table('acc_daily_balances')->where('account_id', $this->acc['cash']->id)->value('debit')));
    }

    public function test_rebuild_runs_one_transaction_per_month_and_keeps_other_months(): void
    {
        $this->journal(['trx_date' => '2026-06-10'], [], [], '10.00');
        $this->journal([], [], [], '20.00');
        DB::table('acc_daily_balances')->update(['debit' => 999]);

        $transactions = 0;
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionBeginning::class, function () use (&$transactions) {
            $transactions++;
        });

        app(\ESolution\LaravelAccounting\Services\DailyBalanceService::class)->rebuild(\Illuminate\Support\Carbon::parse('2026-07-01'), \Illuminate\Support\Carbon::parse('2026-07-31'));

        $this->assertSame(1, $transactions);
        $debit = fn (string $date) => $this->money(DB::table('acc_daily_balances')->where('account_id', $this->acc['cash']->id)->where('balance_date', $date)->value('debit'));
        $this->assertSame('20.00', $debit('2026-07-10'));
        $this->assertSame('999.00', $debit('2026-06-10'), 'Months outside the range are untouched.');
    }

    public function test_migration_marks_4x_reversed_journals(): void
    {
        if (self::databaseDriver() !== 'sqlite') {
            $this->markTestSkipped('The triggers refuse setting a reversed journal back to posted (needed to fake 4.x data).');
        }

        $journal = $this->journal([], []);
        app(JournalService::class)->reverse($journal->id, 'x', 'original');
        DB::table('acc_journal_entries')->where('id', $journal->id)->update(['status' => 'posted']); // as 4.x left it

        (require __DIR__.'/../../database/migrations/accounting/2026_12_30_000025_mark_reversed_acc_journal_entries.php')->up();

        $this->assertSame('reversed', DB::table('acc_journal_entries')->where('id', $journal->id)->value('status'));
        $this->assertSame(1, DB::table('acc_journal_entries')->where('status', 'reversed')->count());
    }
}
