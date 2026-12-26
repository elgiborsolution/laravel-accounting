<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MigrationRerunTest extends TestCase
{
    public function test_hardening_migrations_rerun_after_a_partial_failure(): void
    {
        $this->migrateAccounting();

        // Simulate runs that died halfway (MySQL DDL is not transactional): some steps applied, migration not recorded.
        Schema::table('acc_journal_entry_details', fn ($table) => $table->dropForeign(['account_id']));
        DB::table('migrations')->whereIn('migration', [
            '2026_12_25_000012_harden_acc_ledger_constraints',
            '2026_12_25_000013_create_acc_journal_sequences_table',
            '2026_12_25_000014_create_acc_fiscal_year_closings_table',
            '2026_12_25_000015_change_acc_journal_entries_source_id_to_string',
        ])->delete();

        $this->migrateAccounting();

        $this->assertSame(4, DB::table('migrations')->where('migration', 'like', '2026_12_25_%')->count());
        foreach (['acc_journal_entry_details' => 'account_id', 'acc_monthly_balances' => 'account_id', 'acc_fiscal_year_closings' => 'journal_entry_id'] as $table => $column) {
            $keys = collect(Schema::getForeignKeys($table))->where('columns', [$column]);
            $this->assertCount(1, $keys, $table);
            $this->assertSame('restrict', strtolower($keys->first()['on_delete']), $table);
        }
    }
}
