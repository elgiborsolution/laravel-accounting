<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Exceptions\PeriodLockedException;
use ESolution\LaravelAccounting\Exceptions\JournalImmutableException;
use ESolution\LaravelAccounting\Models\FiscalPeriod;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Models\JournalEntryDetail;
use ESolution\LaravelAccounting\Services\JournalService;
use ESolution\LaravelAccounting\Tests\Support\SeedsLedger;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use ESolution\LaravelAccounting\Exceptions\InvalidJournalLineException;

class LedgerIntegrityTest extends TestCase
{
    use RefreshDatabase;
    use SeedsLedger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedLedgerAccounts();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // 2. Deleting an account must never delete ledger lines.

    public function test_database_refuses_to_delete_an_account_with_journal_lines(): void
    {
        $this->postJournal('2026-07-10', 'cash', 'capital', 100);

        try {
            // Savepoint: on PostgreSQL a failed statement aborts the surrounding transaction.
            DB::transaction(fn () => DB::table('acc_accounts')->where('id', $this->acc['cash']->id)->delete());
            $this->fail('Account with ledger lines was deleted.');
        } catch (QueryException) {
            // restrictOnDelete
        }

        $this->assertSame(1, JournalEntryDetail::where('account_id', $this->acc['cash']->id)->count());
    }

    public function test_delete_endpoint_deactivates_accounts_with_ledger_history(): void
    {
        $this->postJournal('2026-07-10', 'cash', 'capital', 100);

        $this->deleteJson("/api/accounting/accounts/{$this->acc['cash']->id}")
            ->assertOk()
            ->assertJsonPath('data.deleted', false)
            ->assertJsonPath('data.deactivated', true);

        $this->assertDatabaseHas('acc_accounts', ['id' => $this->acc['cash']->id, 'status' => false]);
        $this->assertSame(1, JournalEntryDetail::where('account_id', $this->acc['cash']->id)->count());
    }

    // 3. Posted journals are immutable.

    public function test_posted_journal_cannot_be_updated(): void
    {
        $journal = JournalEntry::findOrFail($this->postJournal('2026-07-10', 'cash', 'capital', 100)->id);

        $this->expectException(JournalImmutableException::class);
        $journal->update(['description' => 'tampered']);
    }

    public function test_posted_journal_cannot_be_deleted(): void
    {
        $journal = JournalEntry::findOrFail($this->postJournal('2026-07-10', 'cash', 'capital', 100)->id);

        try {
            $journal->delete();
            $this->fail('Posted journal was deleted.');
        } catch (JournalImmutableException) {
        }

        $this->assertSame(2, JournalEntryDetail::where('journal_entry_id', $journal->id)->count());
    }

    public function test_lines_of_a_posted_journal_cannot_be_updated_or_deleted(): void
    {
        $journal = $this->postJournal('2026-07-10', 'cash', 'capital', 100);
        $line = JournalEntryDetail::where('journal_entry_id', $journal->id)->firstOrFail();

        try {
            $line->update(['debit' => 1]);
            $this->fail('Posted journal line was updated.');
        } catch (JournalImmutableException) {
        }

        $this->expectException(JournalImmutableException::class);
        $line->delete();
    }

    public function test_lines_cannot_be_added_to_or_moved_into_a_posted_journal(): void
    {
        $posted = $this->postJournal('2026-07-10', 'cash', 'capital', 100);
        $draft = JournalEntry::create(['journal_no' => 'DRAFT-2', 'trx_date' => '2026-07-10', 'status' => JournalStatus::DRAFT]);
        $line = JournalEntryDetail::create(['journal_entry_id' => $draft->id, 'account_id' => $this->acc['cash']->id, 'debit' => 5, 'credit' => 0]);

        try {
            JournalEntryDetail::create(['journal_entry_id' => $posted->id, 'account_id' => $this->acc['cash']->id, 'debit' => 5, 'credit' => 0]);
            $this->fail('Line added to a posted journal.');
        } catch (JournalImmutableException) {
        }

        try {
            $line->update(['journal_entry_id' => $posted->id]);
            $this->fail('Line moved into a posted journal.');
        } catch (JournalImmutableException) {
        }

        $this->assertSame(2, JournalEntryDetail::where('journal_entry_id', $posted->id)->count());
    }

    public function test_draft_journal_can_still_be_edited(): void
    {
        $draft = JournalEntry::create(['journal_no' => 'DRAFT-1', 'trx_date' => '2026-07-10', 'status' => JournalStatus::DRAFT]);

        $draft->update(['description' => 'ok']);

        $this->assertSame('ok', $draft->fresh()->description);
    }

    // 4. Numbering from a locked sequence table.

    public function test_journal_numbers_grow_past_9999_without_duplicates(): void
    {
        // Pre-existing number from the old scheme seeds the new counter.
        JournalEntry::create(['journal_no' => 'JV/2026/07/9999', 'trx_date' => '2026-07-01', 'status' => JournalStatus::DRAFT]);

        $first = $this->postJournal('2026-07-10', 'cash', 'capital', 100);
        $second = $this->postJournal('2026-07-11', 'cash', 'capital', 100);

        $this->assertSame('JV/2026/07/10000', $first->journal_no);
        $this->assertSame('JV/2026/07/10001', $second->journal_no);
        $this->assertSame(10001, (int) DB::table('acc_journal_sequences')->where('key', 'JV/2026/07/{SEQ}')->value('last_value'));
    }

    public function test_journal_numbers_are_sequential_per_month(): void
    {
        $this->assertSame('JV/2026/07/0001', $this->postJournal('2026-07-10', 'cash', 'capital', 1)->journal_no);
        $this->assertSame('JV/2026/08/0001', $this->postJournal('2026-08-10', 'cash', 'capital', 1)->journal_no);
        $this->assertSame('JV/2026/07/0002', $this->postJournal('2026-07-20', 'cash', 'capital', 1)->journal_no);
    }

    // 5. journalByMapping validates amounts and accounts.

    public static function invalidMappingAmounts(): array
    {
        return [
            'negative' => [-100, -100],
            'non-numeric' => ['abc', 'abc'],
            'all zero' => [0, 0],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidMappingAmounts')]
    public function test_journal_by_mapping_rejects_invalid_amounts(mixed $debit, mixed $credit): void
    {
        $this->seedSaleService();

        try {
            $this->mappingJournal($debit, $credit);
            $this->fail('Invalid amounts were accepted.');
        } catch (InvalidJournalLineException) {
        }

        $this->assertSame(0, JournalEntry::count());
    }

    public function test_journal_by_mapping_rejects_inactive_or_non_postable_accounts(): void
    {
        $this->seedSaleService();

        $this->acc['revenue']->update(['status' => false]);
        try {
            $this->mappingJournal(100, 100);
            $this->fail('Inactive account accepted.');
        } catch (InvalidJournalLineException $e) {
            $this->assertStringContainsString('tidak aktif', $e->getMessage());
        }

        $this->acc['revenue']->update(['status' => true, 'is_postable' => false]);
        try {
            $this->mappingJournal(100, 100);
            $this->fail('Non-postable account accepted.');
        } catch (InvalidJournalLineException $e) {
            $this->assertStringContainsString('tidak dapat diposting', $e->getMessage());
        }

        $this->assertSame(0, JournalEntry::count());
    }

    public function test_journal_by_mapping_posts_valid_float_amounts_exactly(): void
    {
        $this->seedSaleService();

        // Typical float input from callers (e.g. inventory costs): 0.1 + 0.2 style values.
        $journal = $this->mappingJournal(0.1 + 0.2, 0.3);

        $this->assertSame(JournalStatus::POSTED, $journal->fresh()->status);
        $this->assertEquals(0.30, (float) JournalEntryDetail::where('journal_entry_id', $journal->id)->sum('debit'));
    }

    public function test_non_uuid_source_id_posts(): void
    {
        $this->seedSaleService();

        $journal = app(JournalService::class)->journalByMapping([
            'service_code' => 'TEST_SALE',
            'trx_date' => '2026-07-10',
            'source_type' => 'inventory_movement',
            'source_id' => '1',
            'items' => [
                ['mapping_key' => 'sale_cash_d', 'amount' => 10],
                ['mapping_key' => 'sale_revenue_k', 'amount' => 10],
            ],
        ]);

        $this->assertSame('1', (string) DB::table('acc_journal_entries')->where('id', $journal->id)->value('source_id'));
        $this->assertTrue(collect(\Illuminate\Support\Facades\Schema::getIndexes('acc_journal_entries'))
            ->contains(fn ($index) => $index['columns'] === ['source_type', 'source_id']));
    }

    public function test_source_id_column_is_a_string_on_postgres(): void
    {
        config()->set('database.connections.pg_pretend', [
            'driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'x', 'username' => 'x', 'password' => '', 'prefix' => '',
        ]);
        $migration = require __DIR__.'/../../database/migrations/accounting/2026_12_25_000015_change_acc_journal_entries_source_id_to_string.php';

        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('pg_pretend');
        try {
            $sql = collect(DB::connection('pg_pretend')->pretend(fn () => $migration->up()))->pluck('query')->implode("\n");
        } finally {
            DB::setDefaultConnection($default);
        }

        $this->assertMatchesRegularExpression('/alter column "source_id" type varchar\(64\)/i', $sql);
    }

    // 6. Money math is exact (bcmath).

    public function test_unbalanced_journal_hidden_by_float_rounding_is_rejected(): void
    {
        // As floats both amounts are the same double; as decimals they differ by 0.01.
        $this->postJson('/api/accounting/journals', [
            'trx_date' => '2026-07-10',
            'details' => [
                ['account_id' => $this->acc['cash']->id, 'type' => 'D', 'amount' => '1234567890123456.78'],
                ['account_id' => $this->acc['capital']->id, 'type' => 'K', 'amount' => '1234567890123456.79'],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors(['details']);

        $this->assertSame(0, JournalEntry::count());
    }

    // 7. Period locks.

    public function test_reversal_checks_its_own_period_not_the_originals(): void
    {
        Carbon::setTestNow('2026-08-15 10:00:00');
        $journal = $this->postJournal('2026-07-10', 'cash', 'capital', 100);
        FiscalPeriod::where('year', 2026)->where('month', 7)->update(['is_closed' => true]);

        // July is closed but the reversal is dated in open August: allowed.
        $reversal = app(JournalService::class)->reverse($journal->id, 'wrong amount');

        $this->assertSame('2026-08-15', $reversal->trx_date->toDateString());
        $this->assertTrue((bool) $reversal->is_reversal);
    }

    public function test_reversal_into_a_closed_period_is_rejected(): void
    {
        Carbon::setTestNow('2026-08-15 10:00:00');
        $journal = $this->postJournal('2026-07-10', 'cash', 'capital', 100);
        app(\ESolution\LaravelAccounting\Services\FiscalPeriodService::class)->ensureForDate(now());
        FiscalPeriod::where('year', 2026)->where('month', 8)->update(['is_closed' => true]);

        $this->expectException(PeriodLockedException::class);
        app(JournalService::class)->reverse($journal->id, 'too late');
    }

    public function test_journal_cannot_be_reversed_twice(): void
    {
        $journal = $this->postJournal(now()->toDateString(), 'cash', 'capital', 100);
        $service = app(JournalService::class);
        $service->reverse($journal->id, 'first');

        $this->expectExceptionMessage('sudah dibalik');
        $service->reverse($journal->id, 'second');
    }

    // 8. posted_by holds integer user ids.

    public function test_posted_by_stores_integer_user_id(): void
    {
        $this->actingAs($this->makeUser(42), 'api');
        auth()->shouldUse('api');

        $journal = $this->postJournal('2026-07-10', 'cash', 'capital', 100);

        $this->assertSame('42', DB::table('acc_journal_entries')->where('id', $journal->id)->value('posted_by'));
    }

    public function test_posted_by_column_is_a_string_on_postgres(): void
    {
        config()->set('database.connections.pg_pretend', [
            'driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'x', 'username' => 'x', 'password' => '', 'prefix' => '',
        ]);
        $migration = require __DIR__.'/../../database/migrations/accounting/2026_12_25_000012_harden_acc_ledger_constraints.php';
        config()->set('accounting.master_data.use_shared_database', true); // skip FK statements (they need no DB either way)
        config()->set('accounting.master_data.connection', 'other');

        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('pg_pretend');
        try {
            $sql = collect(DB::connection('pg_pretend')->pretend(fn () => $migration->up()))->pluck('query')->implode("\n");
        } finally {
            DB::setDefaultConnection($default);
        }

        $this->assertMatchesRegularExpression('/alter column "posted_by" type varchar\(36\)/i', $sql);
        $this->assertMatchesRegularExpression('/alter column "closed_by" type varchar\(36\)/i', $sql);
    }

    // 9. Cache stores without tags.

    public function test_api_works_on_cache_store_without_tags(): void
    {
        config()->set('cache.default', 'file');
        Cache::setDefaultDriver('file');

        $this->getJson('/api/accounting/accounts')->assertOk();
        $this->postJournal('2026-07-10', 'cash', 'capital', 100);
        $this->getJson('/api/accounting/journals')->assertOk();
    }

    public function test_mapping_line_currency_errors_are_fully_localized(): void
    {
        // Release re-review: the mapped-journal error embedded Money's English "Amount must be numeric.".
        $this->seedSaleService();
        try {
            app(JournalService::class)->journalByMapping(['service_code' => 'TEST_SALE', 'trx_date' => '2026-07-10', 'items' => [
                ['mapping_key' => 'sale_cash_d', 'amount' => null, 'currency_code' => 'USD', 'exchange_rate' => '2', 'amount_foreign' => '1e1'],
                ['mapping_key' => 'sale_revenue_k', 'amount' => 20],
            ]]);
            $this->fail('Exponent amount_foreign accepted.');
        } catch (InvalidJournalLineException $e) {
            $this->assertStringNotContainsString('Amount must be', $e->getMessage());
            $this->assertStringContainsString('sale_cash_d', $e->getMessage());
            $this->assertStringContainsString('Kurs', $e->getMessage());
        }
    }

    private function mappingJournal(mixed $debit, mixed $credit)
    {
        return app(JournalService::class)->journalByMapping([
            'service_code' => 'TEST_SALE',
            'trx_date' => '2026-07-10',
            'items' => [
                ['mapping_key' => 'sale_cash_d', 'amount' => $debit],
                ['mapping_key' => 'sale_revenue_k', 'amount' => $credit],
            ],
        ]);
    }
}
