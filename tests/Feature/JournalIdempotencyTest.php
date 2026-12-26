<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Models\FiscalPeriod;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Models\JournalEntryDetail;
use ESolution\LaravelAccounting\Services\JournalService;
use ESolution\LaravelAccounting\Tests\Support\SeedsLedger;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class JournalIdempotencyTest extends TestCase
{
    use RefreshDatabase;
    use SeedsLedger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedLedgerAccounts();
        $this->seedSaleService();
    }

    public function test_retried_call_with_the_same_key_returns_the_existing_journal(): void
    {
        $first = $this->journal('bca:webhook:TRX-1');
        $retry = $this->journal('bca:webhook:TRX-1');

        $this->assertSame($first->id, $retry->id);
        $this->assertSame($first->journal_no, $retry->journal_no);
        $this->assertSame(1, JournalEntry::count());
        $this->assertSame(2, JournalEntryDetail::count());
        $this->assertSame('bca:webhook:TRX-1', DB::table('acc_journal_entries')->value('idempotency_key'));
    }

    public function test_retry_after_the_period_closed_still_returns_the_existing_journal(): void
    {
        $first = $this->journal('k-1');
        FiscalPeriod::where('year', 2026)->where('month', 7)->update(['is_closed' => true]);

        $this->assertSame($first->id, $this->journal('k-1')->id);
    }

    public function test_different_keys_and_missing_keys_create_separate_journals(): void
    {
        $this->journal('k-1');
        $this->journal('k-2');
        $this->journal(null);
        $this->journal(null);

        $this->assertSame(4, JournalEntry::count());
        $this->assertSame(2, JournalEntry::whereNull('idempotency_key')->count());
    }

    public function test_concurrent_insert_of_the_same_key_returns_the_winner(): void
    {
        $winner = $this->journal('race-1');
        // The loser checked before the winner committed: its pre-check misses, the unique index rejects its insert.
        $this->app->bind(JournalService::class, RacingJournalService::class);

        $this->assertSame($winner->id, $this->journal('race-1')->id);
        $this->assertSame(1, JournalEntry::count());
        $this->assertSame(2, JournalEntryDetail::count());
    }

    public function test_idempotency_key_has_a_unique_index_and_the_migration_reruns(): void
    {
        $unique = fn () => collect(Schema::getIndexes('acc_journal_entries'))
            ->filter(fn ($index) => $index['unique'] && $index['columns'] === ['idempotency_key']);
        $this->assertCount(1, $unique());

        $migration = require __DIR__.'/../../database/migrations/accounting/2026_12_26_000016_add_idempotency_key_to_acc_journal_entries_table.php';
        $migration->up();

        $this->assertCount(1, $unique());
    }

    private function journal(?string $key): JournalEntry
    {
        return app(JournalService::class)->journalByMapping(array_filter([
            'service_code' => 'TEST_SALE',
            'trx_date' => '2026-07-10',
            'idempotency_key' => $key,
            'items' => [
                ['mapping_key' => 'sale_cash_d', 'amount' => '10.00'],
                ['mapping_key' => 'sale_revenue_k', 'amount' => '10.00'],
            ],
        ], fn ($value) => $value !== null));
    }
}

class RacingJournalService extends JournalService
{
    private bool $raced = false;

    protected function findByIdempotencyKey(string $key): ?JournalEntry
    {
        if (! $this->raced) {
            $this->raced = true;

            return null;
        }

        return parent::findByIdempotencyKey($key);
    }
}
