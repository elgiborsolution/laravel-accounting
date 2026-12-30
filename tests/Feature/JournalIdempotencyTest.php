<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Exceptions\DuplicateJournalException;
use ESolution\LaravelAccounting\Exceptions\InvalidJournalLineException;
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
        // Not a real race (single SQLite connection): simulates the loser's pre-check missing a winner that
        // committed just after it, so the unique index rejects the insert and the catch path is exercised.
        $this->app->bind(JournalService::class, RacingJournalService::class);

        $this->assertSame($winner->id, $this->journal('race-1')->id);
        $this->assertSame(1, JournalEntry::count());
        $this->assertSame(2, JournalEntryDetail::count());
    }

    public function test_duplicate_whose_winner_is_invisible_throws_a_typed_exception(): void
    {
        $this->journal('race-2');
        // Inside a caller's REPEATABLE READ / SERIALIZABLE transaction the winner may stay invisible after the
        // duplicate-key error; simulated by a lookup that never finds it.
        $this->app->bind(JournalService::class, BlindJournalService::class);

        try {
            $this->journal('race-2');
            $this->fail('Expected DuplicateJournalException.');
        } catch (DuplicateJournalException $e) {
            $this->assertSame('race-2', $e->idempotencyKey);
            $this->assertSame(409, $e->status());
        }

        $this->assertSame(1, JournalEntry::count());
    }

    public function test_other_unique_violations_are_not_reported_as_idempotency_duplicates(): void
    {
        $first = $this->journal('key-a');
        // A drifted journal number collides on journal_no's unique index, not on idempotency_key.
        CollidingJournalNoService::$journalNo = $first->journal_no;
        $this->app->bind(JournalService::class, CollidingJournalNoService::class);

        try {
            $this->journal('key-b');
            $this->fail('Expected the raw unique violation.');
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            $this->assertStringContainsString('journal_no', (string) $e->errorInfo[2]);
        }

        $this->assertSame(1, JournalEntry::count());
    }

    public function test_non_scalar_or_too_long_keys_are_rejected(): void
    {
        foreach ([['a'], str_repeat('x', 192), 1.5, true] as $bad) {
            try {
                $this->journal($bad);
                $this->fail('Accepted idempotency_key '.json_encode($bad));
            } catch (InvalidJournalLineException) {
            }
        }

        $this->assertSame('42', $this->journal(42)->idempotency_key);
        $this->assertSame('0', $this->journal('0')->idempotency_key);
        $this->assertSame(2, JournalEntry::count());
    }

    public function test_keyless_call_works_before_the_migration_ran(): void
    {
        if (self::databaseDriver() === 'mysql') {
            $this->markTestSkipped('MySQL DDL commits the test transaction; covered on SQLite and PostgreSQL.');
        }

        Schema::table('acc_journal_entries', function ($table) {
            $table->dropUnique('acc_journal_entries_tenant_idempotency_key_unique');
            $table->dropColumn('idempotency_key');
        });

        $this->assertNotNull($this->journal(null)->id);
        $this->assertSame(1, JournalEntry::count());
    }

    public function test_idempotency_key_has_a_unique_index_and_the_migration_reruns(): void
    {
        // 5.0: unique per tenant (tenant_id is '' in connection mode, so still one key per database).
        $unique = fn (array $columns) => collect(Schema::getIndexes('acc_journal_entries'))
            ->filter(fn ($index) => $index['unique'] && $index['columns'] === $columns);
        $this->assertCount(1, $unique(['tenant_id', 'idempotency_key']));
        $this->assertCount(0, $unique(['idempotency_key']));

        $migration = require __DIR__.'/../../database/migrations/accounting/2026_12_30_000019_add_tenant_id_to_acc_tables.php';
        $migration->up();

        $this->assertCount(1, $unique(['tenant_id', 'idempotency_key']));
        $this->assertCount(0, $unique(['idempotency_key']));
    }

    private function journal(mixed $key): JournalEntry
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

class BlindJournalService extends JournalService
{
    protected function findByIdempotencyKey(string $key): ?JournalEntry
    {
        return null;
    }
}

class CollidingJournalNoService extends JournalService
{
    public static string $journalNo = '';

    protected function generateJournalNo($date = null)
    {
        return static::$journalNo;
    }
}
