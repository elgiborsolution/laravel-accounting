<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Contracts\JournalApprovalGate;
use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Events\JournalPosted;
use ESolution\LaravelAccounting\Events\JournalReversed;
use ESolution\LaravelAccounting\Exceptions\JournalApprovalPendingException;
use ESolution\LaravelAccounting\Exceptions\JournalNotDraftException;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Models\JournalEntryDetail;
use ESolution\LaravelAccounting\Services\ClosingService;
use ESolution\LaravelAccounting\Services\JournalService;
use ESolution\LaravelAccounting\Tests\Support\SeedsLedger;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

/** Draft / post / edit / delete / reverse lifecycle, idempotency, approval hook and events (D9, X1, X4, X5, X9, X10, X11). */
class JournalLifecycleTest extends TestCase
{
    use RefreshDatabase;
    use SeedsLedger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedLedgerAccounts();
        Carbon::setTestNow('2026-07-20 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function payload(array $extra = [], string $amount = '150.00'): array
    {
        return $extra + [
            'trx_date' => '2026-07-10',
            'description' => 'Setoran modal',
            'details' => [
                ['account_id' => $this->acc['cash']->id, 'type' => 'D', 'amount' => $amount],
                ['account_id' => $this->acc['capital']->id, 'type' => 'K', 'amount' => $amount],
            ],
        ];
    }

    public function test_draft_can_be_edited_deleted_and_posted_over_http(): void
    {
        $id = $this->postJson('/api/accounting/journals', $this->payload(['post' => false]))
            ->assertCreated()->assertJsonPath('data.status', 'draft')->json('data.id');
        $this->assertSame(0, DB::table('acc_daily_balances')->count());

        $this->putJson("/api/accounting/journals/{$id}", $this->payload(['description' => 'Edited'], '200.00'))
            ->assertOk()->assertJsonPath('data.description', 'Edited');
        $this->assertSame(['200.00', '200.00'], JournalEntryDetail::where('journal_entry_id', $id)->get()->map(fn ($l) => $l->getRawOriginal('debit') > 0 ? $l->getRawOriginal('debit') : $l->getRawOriginal('credit'))->map(fn ($v) => number_format((float) $v, 2, '.', ''))->all());

        $this->postJson("/api/accounting/journals/{$id}/post")->assertOk()->assertJsonPath('data.status', 'posted');
        $this->assertSame('200.00', number_format((float) DB::table('acc_daily_balances')->where('account_id', $this->acc['cash']->id)->value('debit'), 2, '.', ''));

        // Posted journals are immutable.
        $this->putJson("/api/accounting/journals/{$id}", $this->payload())->assertStatus(409)->assertJsonPath('code', 'ACCOUNTING_JOURNAL_NOT_DRAFT');
        $this->deleteJson("/api/accounting/journals/{$id}")->assertStatus(409);

        $draft = $this->postJson('/api/accounting/journals', $this->payload(['post' => false]))->json('data.id');
        $this->deleteJson("/api/accounting/journals/{$draft}")->assertOk();
        $this->assertDatabaseMissing('acc_journal_entries', ['id' => $draft]);
        $this->assertSame(0, JournalEntryDetail::where('journal_entry_id', $draft)->count());
    }

    public function test_reposting_a_posted_journal_in_a_closed_period_returns_it_unchanged(): void
    {
        // X10: posting an already posted journal must not hit the period lock.
        $journal = $this->postJournal('2026-06-10', 'cash', 'capital', 100);
        app(ClosingService::class)->closeMonth(2026, 6);

        $again = app(JournalService::class)->post($journal->id);

        $this->assertSame(JournalStatus::POSTED, $again->status);
        $this->postJson("/api/accounting/journals/{$journal->id}/post")->assertOk();
    }

    public function test_approval_gate_keeps_new_journals_as_draft_and_blocks_posting(): void
    {
        $this->app->instance(JournalApprovalGate::class, new class implements JournalApprovalGate
        {
            public bool $allow = false;

            public function allows(JournalEntry $journal): bool
            {
                return $this->allow;
            }
        });

        $journal = $this->postJournal('2026-07-10', 'cash', 'capital', 100);
        $this->assertSame(JournalStatus::DRAFT, $journal->fresh()->status);

        try {
            app(JournalService::class)->post($journal->id);
            $this->fail('Posted without approval.');
        } catch (JournalApprovalPendingException $e) {
            $this->assertSame(409, $e->status());
        }

        app(JournalApprovalGate::class)->allow = true;
        $this->assertSame(JournalStatus::POSTED, app(JournalService::class)->post($journal->id)->status);
    }

    public function test_reversal_marks_original_reversed_and_supports_date_options(): void
    {
        app(ClosingService::class)->softCloseMonth(2026, 8);
        $journal = $this->postJournal('2026-07-10', 'cash', 'capital', 100);

        $reversal = app(JournalService::class)->reverse($journal->id, 'Salah input', 'next_open_period');

        // X9: the original is marked reversed (and stays in the ledger together with its reversal).
        $this->assertSame(JournalStatus::REVERSED, $journal->fresh()->status);
        $this->assertSame('2026-09-01', $reversal->trx_date->toDateString());
        $this->assertSame($journal->id, $reversal->reversal_of_id);

        $original = $this->postJournal('2026-07-11', 'cash', 'capital', 50);
        $this->assertSame('2026-07-11', app(JournalService::class)->reverse($original->id, 'x', 'original')->trx_date->toDateString());

        $today = $this->postJournal('2026-07-12', 'cash', 'capital', 50);
        $this->postJson("/api/accounting/journals/{$today->id}/reverse", ['reason' => 'x'])->assertCreated();
        $this->assertSame('2026-07-20', JournalEntry::where('reversal_of_id', $today->id)->first()->trx_date->toDateString());

        $this->postJson("/api/accounting/journals/{$today->id}/reverse", ['reason' => 'x'])->assertStatus(409)->assertJsonPath('code', 'JOURNAL_ALREADY_REVERSED');
        $bad = $this->postJournal('2026-07-13', 'cash', 'capital', 50);
        $this->postJson("/api/accounting/journals/{$bad->id}/reverse", ['reason' => 'x', 'date' => 'tomorrow'])->assertStatus(422);

        // The index can filter on the new status; balances are back to zero for each reversed pair.
        $this->getJson('/api/accounting/journals?status=reversed')->assertOk()->assertJsonPath('total', 3);
        $this->getJson('/api/accounting/journals?status=bogus')->assertStatus(422);
    }

    public function test_manual_idempotency_over_http_with_header_or_body(): void
    {
        $first = $this->postJson('/api/accounting/journals', $this->payload(), ['Idempotency-Key' => 'abc-1'])->assertCreated();
        $replay = $this->postJson('/api/accounting/journals', $this->payload([], '999.00'), ['Idempotency-Key' => 'abc-1'])->assertOk();
        $this->assertSame($first->json('data.id'), $replay->json('data.id'));

        $body = $this->postJson('/api/accounting/journals', $this->payload(['idempotency_key' => 'abc-2']))->assertCreated();
        $this->postJson('/api/accounting/journals', $this->payload(['idempotency_key' => 'abc-2']))->assertOk()->assertJsonPath('data.id', $body->json('data.id'));

        $this->assertSame(2, JournalEntry::count());
    }

    public function test_mapped_journal_endpoint_posts_from_service_mappings(): void
    {
        $this->seedSaleService();

        $response = $this->postJson('/api/accounting/journals/mapped', [
            'service_code' => 'TEST_SALE',
            'trx_date' => '2026-07-10',
            'idempotency_key' => 'sale-1',
            'branch_id' => 'JKT',
            'items' => [
                ['mapping_key' => 'sale_cash_d', 'amount' => '75.50', 'project_id' => 'P1'],
                ['mapping_key' => 'sale_revenue_k', 'amount' => '75.50', 'project_id' => 'P1'],
            ],
        ])->assertCreated()->assertJsonPath('data.status', 'posted');

        $journal = JournalEntry::find($response->json('data.id'));
        $this->assertSame('JKT', $journal->branch_id);
        $this->assertSame(['P1'], JournalEntryDetail::where('journal_entry_id', $journal->id)->distinct()->pluck('project_id')->all());

        $this->postJson('/api/accounting/journals/mapped', [
            'service_code' => 'TEST_SALE', 'trx_date' => '2026-07-10', 'idempotency_key' => 'sale-1',
            'items' => [['mapping_key' => 'sale_cash_d', 'amount' => 1], ['mapping_key' => 'sale_revenue_k', 'amount' => 1]],
        ])->assertOk()->assertJsonPath('data.id', $journal->id);
    }

    public function test_search_is_grouped_with_the_other_filters(): void
    {
        // X1: `search` OR-branches must not escape the status/date filters.
        app(JournalService::class)->journalManual($this->payload(['description' => 'Kopi']));
        $draft = app(JournalService::class)->journalManual($this->payload(['post' => false, 'description' => 'Kopi', 'trx_date' => '2026-05-10']));

        $this->getJson('/api/accounting/journals?search=Kopi&status=posted')->assertOk()->assertJsonPath('total', 1);
        $this->getJson('/api/accounting/journals?search=Kopi&start_date=2026-07-01&end_date=2026-07-31')->assertJsonPath('total', 1);
        $this->getJson('/api/accounting/journals?search=Kopi')->assertJsonPath('total', 2);
        $this->assertNotNull($draft);
    }

    public function test_events_are_dispatched_after_commit_only(): void
    {
        $posted = [];
        $reversed = [];
        Event::listen(JournalPosted::class, function (JournalPosted $e) use (&$posted) {
            $posted[] = $e->journal->id;
        });
        Event::listen(JournalReversed::class, function () use (&$reversed) {
            $reversed[] = true;
        });

        try {
            DB::transaction(function () {
                $this->postJournal('2026-07-10', 'cash', 'capital', 10);
                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame([], $posted);

        $journal = $this->postJournal('2026-07-10', 'cash', 'capital', 10);
        $this->assertSame([$journal->id], $posted);

        app(JournalService::class)->reverse($journal->id, 'x');
        $this->assertCount(1, $reversed);
        $this->assertCount(2, $posted);
    }

    public function test_journal_index_cache_is_not_stale_after_post(): void
    {
        // X4: the cache flush runs after commit, so a read inside the same request cannot re-cache old data.
        $this->getJson('/api/accounting/journals')->assertJsonPath('total', 0);
        $this->postJournal('2026-07-10', 'cash', 'capital', 10);
        $this->getJson('/api/accounting/journals')->assertJsonPath('total', 1);
    }

    public function test_service_update_rejects_mapping_of_another_service(): void
    {
        // X5: a mapping id from another service must not be moved or changed.
        $sale = $this->seedSaleService();
        $other = \ESolution\LaravelAccounting\Models\Service::create(['service_code' => 'OTHER', 'service_name' => 'Other', 'module_name' => 'TEST', 'description' => null, 'is_active' => true]);
        $foreign = $sale->accounts()->where('mapping_key', 'sale_cash_d')->first();

        $this->putJson("/api/accounting/services/{$other->id}", [
            'service_code' => 'OTHER',
            'service_name' => 'Other',
            'module_name' => 'TEST',
            'mappings' => [[
                'id' => $foreign->id,
                'mapping_key' => 'hijack',
                'mapping_name' => 'hijack',
                'position' => 'D',
                'account_id' => $this->acc['cash']->id,
                'sequence_no' => 1,
            ]],
        ])->assertNotFound();

        $this->assertSame($sale->id, $foreign->fresh()->service_id);
        $this->assertSame('sale_cash_d', $foreign->fresh()->mapping_key);
    }

    public function test_posting_does_not_write_debug_logs(): void
    {
        // X11: no connection snapshot debug logging on every posting.
        Log::spy();
        $this->postJournal('2026-07-10', 'cash', 'capital', 10);
        Log::shouldNotHaveReceived('debug');
    }

    public function test_post_of_a_missing_journal_is_404_and_service_throws_for_not_draft(): void
    {
        $this->postJson('/api/accounting/journals/missing/post')->assertNotFound();

        $journal = $this->postJournal('2026-07-10', 'cash', 'capital', 10);
        $this->expectException(JournalNotDraftException::class);
        app(JournalService::class)->deleteDraft($journal->id);
    }
}
