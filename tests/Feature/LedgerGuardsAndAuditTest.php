<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Exceptions\InvalidHierarchyException;
use ESolution\LaravelAccounting\Exceptions\StructureLockedException;
use ESolution\LaravelAccounting\Models\AccountCategory;
use ESolution\LaravelAccounting\Models\AuditLog;
use ESolution\LaravelAccounting\Services\JournalService;
use ESolution\LaravelAccounting\Support\LedgerDatabaseGuards;
use ESolution\LaravelAccounting\Tests\Support\SeedsLedger;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/** Database CHECK/triggers (D5), structural locks + hierarchy checks (X2, D6) and the audit log (D7). */
class LedgerGuardsAndAuditTest extends TestCase
{
    use RefreshDatabase;
    use SeedsLedger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedLedgerAccounts();
    }

    /** Run a statement the database must refuse; savepoint keeps PostgreSQL's transaction usable. */
    private function assertRefused(\Closure $statement): void
    {
        try {
            DB::transaction($statement);
            $this->fail('The database accepted the statement.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_database_guards_block_raw_changes_to_posted_journals(): void
    {
        if (self::databaseDriver() === 'sqlite') {
            $this->assertFalse(app(LedgerDatabaseGuards::class)->installed());
            $this->markTestSkipped('SQLite relies on the model guards; triggers run on MySQL/PostgreSQL.');
        }

        // (Re-installing is DDL, an implicit commit on MySQL: covered by LedgerGuardsInstallTest.)
        $this->assertTrue(app(LedgerDatabaseGuards::class)->installed());

        $journal = $this->postJournal('2026-07-10', 'cash', 'capital', 100);
        $lineId = DB::table('acc_journal_entry_details')->where('journal_entry_id', $journal->id)->value('id');

        $this->assertRefused(fn () => DB::table('acc_journal_entries')->where('id', $journal->id)->update(['description' => 'x']));
        $this->assertRefused(fn () => DB::table('acc_journal_entries')->where('id', $journal->id)->delete());
        $this->assertRefused(fn () => DB::table('acc_journal_entry_details')->where('id', $lineId)->update(['debit' => 1]));
        $this->assertRefused(fn () => DB::table('acc_journal_entry_details')->where('id', $lineId)->delete());
        $this->assertRefused(fn () => DB::table('acc_journal_entry_details')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(), 'journal_entry_id' => $journal->id,
            'account_id' => $this->acc['cash']->id, 'debit' => 5, 'credit' => 0,
        ]));

        // CHECK: negative or two-sided lines, even on a draft.
        $draft = app(JournalService::class)->journalManual(['post' => false, 'trx_date' => '2026-07-10', 'details' => [
            ['account_id' => $this->acc['cash']->id, 'type' => 'D', 'amount' => 5],
            ['account_id' => $this->acc['capital']->id, 'type' => 'K', 'amount' => 5],
        ]]);
        $draftLine = DB::table('acc_journal_entry_details')->where('journal_entry_id', $draft->id)->value('id');
        $this->assertRefused(fn () => DB::table('acc_journal_entry_details')->where('id', $draftLine)->update(['debit' => -5]));
        $this->assertRefused(fn () => DB::table('acc_journal_entry_details')->where('id', $draftLine)->update(['debit' => 5, 'credit' => 5]));

        // Status lifecycle: draft -> reversed is refused by the database too.
        $this->assertRefused(fn () => DB::table('acc_journal_entries')->where('id', $draft->id)->update(['status' => 'reversed']));

        // Audit logs are append-only at database level.
        $this->acc['cash']->update(['name' => 'Kas Toko']);
        $logId = DB::table('acc_audit_logs')->value('id');
        $this->assertRefused(fn () => DB::table('acc_audit_logs')->where('id', $logId)->update(['event' => 'deleted']));
        $this->assertRefused(fn () => DB::table('acc_audit_logs')->where('id', $logId)->delete());

        // Allowed: editing drafts and marking a posted journal reversed.
        DB::table('acc_journal_entries')->where('id', $draft->id)->update(['description' => 'ok']);
        app(JournalService::class)->reverse($journal->id, 'x', 'original');
        $this->assertSame('reversed', DB::table('acc_journal_entries')->where('id', $journal->id)->value('status'));
    }

    public function test_account_structure_is_locked_once_it_has_posted_lines(): void
    {
        $otherCategory = AccountCategory::where('category_code', 'ACCOUNT_RECEIVABLE')->value('id');
        $this->assertNotNull($otherCategory);

        // No ledger lines yet: free to move.
        $this->acc['equipment']->update(['category_id' => $otherCategory]);

        $this->postJournal('2026-07-10', 'cash', 'capital', 100);
        $this->acc['cash']->update(['name' => 'Kas Besar']); // non-structural fields stay editable

        $this->expectException(StructureLockedException::class);
        $this->acc['cash']->fresh()->update(['category_id' => $otherCategory]);
    }

    public function test_structure_lock_is_a_409_over_http(): void
    {
        $this->postJournal('2026-07-10', 'cash', 'capital', 100);
        $this->putJson("/api/accounting/accounts/{$this->acc['cash']->id}", ['category_id' => $this->acc['receivable']->category_id])
            ->assertStatus(409)->assertJsonPath('code', 'ACCOUNTING_STRUCTURE_LOCKED');
    }

    public function test_category_hierarchy_rejects_cycles_and_type_mismatch(): void
    {
        $asset = AccountCategory::where('category_code', 'ASSET')->first();
        $child = AccountCategory::where('parent_id', $asset->id)->first();
        $this->assertNotNull($child);

        try {
            $asset->update(['parent_id' => $child->id]);
            $this->fail('Cycle accepted.');
        } catch (InvalidHierarchyException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(InvalidHierarchyException::class);
        AccountCategory::create(['type' => 'LIABILITY', 'parent_id' => $asset->id, 'category_code' => 'BAD', 'category_name' => 'Bad', 'report_type' => 'BS']);
    }

    public function test_master_data_changes_are_audited_and_the_log_is_append_only(): void
    {
        $this->acc['cash']->update(['name' => 'Kas Kecil']);

        $log = AuditLog::where('auditable_id', $this->acc['cash']->id)->where('event', 'updated')->first();
        $this->assertNotNull($log);
        $this->assertSame('Cash', $log->before['name']);
        $this->assertSame('Kas Kecil', $log->after['name']);
        $this->assertSame('1', $log->user_id);

        $this->getJson('/api/accounting/audit-logs?auditable_id='.$this->acc['cash']->id.'&event=updated')
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.after.name', 'Kas Kecil');

        $this->expectException(\LogicException::class);
        $log->update(['event' => 'deleted']);
    }

    public function test_empty_classification_may_only_be_filled_with_the_category_default(): void
    {
        $this->postJournal('2026-07-10', 'cash', 'capital', 100);
        // A 4.x account with postings and no 5.0 classification yet.
        DB::table('acc_accounts')->where('id', $this->acc['cash']->id)->update(['cash_flow_tag' => null]);
        $default = \ESolution\LaravelAccounting\Support\Coa\AccountAttributes::categoryDefaults(AccountCategory::find($this->acc['cash']->category_id))['cash_flow_tag'] ?? 'cash';

        try {
            $this->acc['cash']->fresh()->update(['cash_flow_tag' => 'receivables']);
            $this->fail('Filled an empty classification with a non-default value.');
        } catch (StructureLockedException) {
            $this->addToAssertionCount(1);
        }

        $this->acc['cash']->fresh()->update(['cash_flow_tag' => $default]);
        $this->assertSame($default, $this->acc['cash']->fresh()->cash_flow_tag);
    }
}
