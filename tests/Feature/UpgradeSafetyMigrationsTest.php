<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** 5.2.2: upgrades from forks / legacy installs must not lose data or skip an incompatible table silently. */
class UpgradeSafetyMigrationsTest extends TestCase
{
    private const HARDEN = '2026_12_25_000012_harden_acc_ledger_constraints';

    public function test_user_key_column_holding_long_values_stays_wide_with_a_warning_and_narrows_once_cleaned(): void
    {
        $this->migrateAccounting();
        // Fork shape: posted_by held user names.
        Schema::table('acc_journal_entries', fn ($table) => $table->string('posted_by', 255)->nullable()->change());
        $name = str_repeat('Budi Santoso Wijaya ', 3);
        $id = (string) Str::uuid();
        DB::table('acc_journal_entries')->insert(['id' => $id, 'journal_no' => 'LEG-1', 'trx_date' => '2026-01-01', 'status' => 'draft', 'posted_by' => $name, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('migrations')->where('migration', self::HARDEN)->delete();

        Log::spy();
        $this->migrateAccounting();

        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message) => str_contains($message, 'journal_entries.posted_by') && str_contains($message, 'kept'));
        $this->assertSame($name, DB::table('acc_journal_entries')->where('id', $id)->value('posted_by'), 'no truncation');
        $this->assertSame(1, DB::table('migrations')->where('migration', self::HARDEN)->count());

        // After the operator maps names to user keys, a rerun narrows the column.
        DB::table('acc_journal_entries')->where('id', $id)->update(['posted_by' => '42']);
        DB::table('migrations')->where('migration', self::HARDEN)->delete();
        $this->migrateAccounting();

        $column = collect(Schema::getColumns('acc_journal_entries'))->firstWhere('name', 'posted_by');
        if (self::databaseDriver() !== 'sqlite') { // SQLite reports a bare varchar
            $this->assertStringContainsString('36', $column['type']);
        }
        $this->assertSame('42', DB::table('acc_journal_entries')->where('id', $id)->value('posted_by'));
    }

    public function test_incompatible_existing_closing_runs_table_stops_the_migration_with_a_clear_message(): void
    {
        // An older fork's own closing-runs table.
        Schema::create('acc_closing_runs', function ($table) {
            $table->id();
            $table->string('period', 7);
            $table->timestamp('closed_at')->nullable();
        });

        try {
            $this->artisan('migrate', ['--path' => realpath(__DIR__.'/../../database/migrations/accounting'), '--realpath' => true])->run();
            $this->fail('expected the closing-runs migration to refuse the incompatible table');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('acc_closing_runs already exists', $e->getMessage());
            $this->assertStringContainsString('missing columns: scope, cutoff_date', $e->getMessage());
            $this->assertStringContainsString('rename or drop it', $e->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('acc_closing_runs', 'closed_at'), 'never dropped automatically');
        $this->assertFalse(Schema::hasTable('acc_closing_run_items'));
    }

    public function test_compatible_existing_closing_runs_tables_are_kept(): void
    {
        $this->migrateAccounting();
        DB::table('migrations')->where('migration', '2027_01_02_700001_create_acc_closing_run_tables')->delete();

        $this->migrateAccounting();

        $this->assertTrue(Schema::hasTable('acc_closing_run_items'));
    }
}
