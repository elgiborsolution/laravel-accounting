<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Contracts\JournalGuard;
use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Exceptions\JournalGuardException;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Models\PeriodReopenHistory;
use ESolution\LaravelAccounting\Services\ClosingService;
use ESolution\LaravelAccounting\Services\JournalService;
use ESolution\LaravelAccounting\Tests\Support\SeedsLedger;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;

/** 5.2 G7b: Contracts\JournalGuard (consulted inside the transaction) and the month reopen history. */
class JournalGuardTest extends TestCase
{
    use RefreshDatabase;
    use SeedsLedger;

    /** @var list<array{0: string, 1: string, 2: array}> */
    public static array $calls = [];

    /** action => message: the recording guard refuses these actions. */
    public static array $refuse = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::$calls = [];
        self::$refuse = [];
        $this->seedLedgerAccounts();
    }

    private function registerGuards(): void
    {
        $this->app->bind('test.recording_guard', fn () => new class implements JournalGuard
        {
            public function check(string $action, JournalEntry $journal, array $context = []): void
            {
                JournalGuardTest::$calls[] = [$action, (string) $journal->journal_no, $context];
            }
        });
        // Second guard: the reconciliation-lock example (refuses when told to).
        $this->app->bind('test.lock_guard', fn () => new class implements JournalGuard
        {
            public function check(string $action, JournalEntry $journal, array $context = []): void
            {
                if (isset(JournalGuardTest::$refuse[$action])) {
                    throw new JournalGuardException(JournalGuardTest::$refuse[$action]);
                }
            }
        });
        $this->app->tag(['test.recording_guard', 'test.lock_guard'], JournalGuard::TAG);
    }

    private function draft(): JournalEntry
    {
        return app(JournalService::class)->journalManual([
            'trx_date' => '2026-03-10',
            'post' => false,
            'details' => [
                ['account_id' => $this->acc['cash']->id, 'type' => 'D', 'amount' => 50],
                ['account_id' => $this->acc['revenue']->id, 'type' => 'K', 'amount' => 50],
            ],
        ]);
    }

    public function test_every_guard_is_consulted_for_post_reverse_update_and_delete(): void
    {
        $this->registerGuards();

        $posted = $this->postJournal('2026-03-01', 'cash', 'revenue', 100);
        $this->assertSame('post', self::$calls[0][0]);

        app(JournalService::class)->reverse($posted->id, 'salah input', 'original');
        $this->assertSame(['reverse', 'salah input', 'original'], [self::$calls[1][0], self::$calls[1][2]['reason'], self::$calls[1][2]['date']]);
        $this->assertSame('post', self::$calls[2][0], 'the mirror journal is posted through the guards too');

        $draft = $this->draft();
        app(JournalService::class)->updateDraft($draft->id, ['description' => 'x', 'details' => [
            ['account_id' => $this->acc['cash']->id, 'type' => 'D', 'amount' => 60],
            ['account_id' => $this->acc['revenue']->id, 'type' => 'K', 'amount' => 60],
        ]]);
        app(JournalService::class)->deleteDraft($draft->id);

        $actions = array_column(self::$calls, 0);
        $this->assertSame(['post', 'reverse', 'post', 'update_draft', 'delete_draft'], $actions);
        $this->assertSame('x', self::$calls[3][2]['data']['description']);
    }

    public function test_a_veto_rolls_back_the_change(): void
    {
        $this->registerGuards();

        // Auto-post on create: the whole journal (header + lines) rolls back.
        self::$refuse = ['post' => 'Periode rekonsiliasi terkunci.'];
        try {
            $this->postJournal('2026-03-01', 'cash', 'revenue', 100);
            $this->fail('guard veto ignored');
        } catch (JournalGuardException $e) {
            $this->assertSame('Periode rekonsiliasi terkunci.', $e->getMessage());
        }
        $this->assertSame(0, JournalEntry::query()->count());

        self::$refuse = [];
        $posted = $this->postJournal('2026-03-01', 'cash', 'revenue', 100);
        $draft = $this->draft();

        self::$refuse = ['reverse' => 'Jurnal terkunci oleh rekonsiliasi bank yang sudah selesai.', 'delete_draft' => 'no', 'update_draft' => 'no', 'post' => 'no'];

        $this->postJson("/api/accounting/journals/{$posted->id}/reverse", ['reason' => 'koreksi'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'ACCOUNTING_JOURNAL_GUARDED')
            ->assertJsonPath('message', 'Jurnal terkunci oleh rekonsiliasi bank yang sudah selesai.');
        $this->assertSame(JournalStatus::POSTED, $posted->fresh()->status);
        $this->assertSame(0, JournalEntry::query()->where('is_reversal', true)->count());

        $this->postJson("/api/accounting/journals/{$draft->id}/post")->assertStatus(409);
        $this->deleteJson("/api/accounting/journals/{$draft->id}")->assertStatus(409);
        $this->assertSame(JournalStatus::DRAFT, $draft->fresh()->status);
    }

    public function test_default_message_without_guards_registered_nothing_changes(): void
    {
        $this->assertSame('Perubahan jurnal ini ditolak oleh aturan aplikasi.', (new JournalGuardException)->getMessage());

        $posted = $this->postJournal('2026-03-01', 'cash', 'revenue', 100);
        $this->assertSame(JournalStatus::POSTED, $posted->fresh()->status);
    }

    // ---------------------------------------------------------------- reopen history

    public function test_reopen_records_who_when_why_and_the_close_it_undid(): void
    {
        $closing = app(ClosingService::class);
        $closing->closeMonth(2026, 3, 9);

        $this->postJson('/api/accounting/periods/2026/3/reopen', ['reason' => 'Faktur pemasok terlambat'])->assertOk();
        $closing->softCloseMonth(2026, 3, 9);
        $closing->reopenMonth(2026, 3, 5);

        $history = $this->getJson('/api/accounting/periods/reopen-history?year=2026&month=3')->assertOk()->json('data');
        $this->assertCount(2, $history);
        $byStatus = collect($history)->keyBy('previous_status');
        $this->assertSame('Faktur pemasok terlambat', $byStatus['closed']['reason']);
        $this->assertSame('1', $byStatus['closed']['reopened_by'], 'acting API user');
        $this->assertSame('9', $byStatus['closed']['closed_by']);
        $this->assertNotNull($byStatus['closed']['closed_at']);
        $this->assertNull($byStatus['soft_closed']['reason']);
        $this->assertSame('5', $byStatus['soft_closed']['reopened_by']);

        $this->postJson('/api/accounting/periods/2026/3/reopen', ['reason' => str_repeat('x', 1001)])->assertStatus(422);
        $this->assertCount(0, $this->getJson('/api/accounting/periods/reopen-history?year=2025')->json('data'));

        // Append-only.
        $this->expectException(LogicException::class);
        PeriodReopenHistory::query()->first()->delete();
    }

    public function test_reopen_month_keeps_its_signature_and_survives_a_missing_history_table(): void
    {
        // A 5.1 subclass overriding reopenMonth() with three parameters still loads.
        $legacy = new class(app(\ESolution\LaravelAccounting\Repositories\AccountCategoryRepository::class), app(\ESolution\LaravelAccounting\Support\AccountingTableResolver::class)) extends ClosingService
        {
            public function reopenMonth($year, $month, $userId = null)
            {
                return parent::reopenMonth($year, $month, $userId);
            }
        };
        $legacy->closeMonth(2026, 3);
        $legacy->reopenMonth(2026, 3, 4);
        $this->assertSame(['4', null], [PeriodReopenHistory::query()->value('reopened_by'), PeriodReopenHistory::query()->value('reason')]);

        // Tenant not migrated to 5.2 yet: reopen works, history skipped with a warning.
        if (self::databaseDriver() === 'mysql') {
            return; // DDL would implicitly commit RefreshDatabase's transaction on MySQL; covered on SQLite + PostgreSQL.
        }
        \Illuminate\Support\Facades\Schema::drop('acc_period_reopen_histories');
        \Illuminate\Support\Facades\Log::spy();
        $legacy->closeMonth(2026, 3);
        $this->assertSame('open', $legacy->reopenMonthWithReason(2026, 3, 4, 'x')->status()->value);
        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->once();
    }

    public function test_http_and_cli_reopen_without_reason_honour_a_reopen_month_override(): void
    {
        $calls = new \ArrayObject;
        $this->app->instance(ClosingService::class, new class($calls, app(\ESolution\LaravelAccounting\Repositories\AccountCategoryRepository::class), app(\ESolution\LaravelAccounting\Support\AccountingTableResolver::class)) extends ClosingService
        {
            public function __construct(private \ArrayObject $calls, ...$args)
            {
                parent::__construct(...$args);
            }

            public function reopenMonth($year, $month, $userId = null)
            {
                $this->calls[] = "{$year}-{$month}";

                return parent::reopenMonth($year, $month, $userId);
            }
        });
        $closing = app(ClosingService::class);

        $closing->closeMonth(2026, 3);
        $this->postJson('/api/accounting/periods/2026/3/reopen')->assertOk();
        $closing->closeMonth(2026, 3);
        $this->artisan('accounting:close-month', ['year' => 2026, 'month' => 3, '--reopen' => true])->assertSuccessful();
        $closing->closeMonth(2026, 3);
        $closing->reopenMonthWithReason(2026, 3, null, '  ');
        $this->assertSame(['2026-3', '2026-3', '2026-3'], $calls->getArrayCopy());

        // With a reason: recorded through reopenMonthWithReason(), not the override.
        $closing->closeMonth(2026, 3);
        $this->postJson('/api/accounting/periods/2026/3/reopen', ['reason' => 'koreksi'])->assertOk();
        $this->assertCount(3, $calls);
        $this->assertSame(4, PeriodReopenHistory::query()->count());
        $this->assertSame(['koreksi'], PeriodReopenHistory::query()->whereNotNull('reason')->pluck('reason')->all());
    }

    public function test_failed_reopen_leaves_no_history(): void
    {
        $closing = app(ClosingService::class);
        $closing->closeMonth(2026, 3);
        $closing->closeMonth(2026, 4);

        $this->postJson('/api/accounting/periods/2026/3/reopen', ['reason' => 'x'])->assertStatus(409);
        $this->assertSame(0, PeriodReopenHistory::query()->count());

        $this->artisan('accounting:close-month', ['year' => 2026, 'month' => 4, '--reopen' => true, '--reason' => 'koreksi'])->assertSuccessful();
        $this->assertSame('koreksi', PeriodReopenHistory::query()->value('reason'));
    }
}
