<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\AccountCategory;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Models\JournalEntryDetail;
use ESolution\LaravelAccounting\Models\MonthlyBalance;
use ESolution\LaravelAccounting\Models\ReportMapping;
use ESolution\LaravelAccounting\Models\Service;
use ESolution\LaravelAccounting\Models\ServiceAccount;
use ESolution\LaravelAccounting\Repositories\JournalRepository;
use ESolution\LaravelAccounting\Repositories\ServiceRepository;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ESolution\LaravelAccounting\Tests\TestCase;

class AccountingConnectionModesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->configureSqliteConnection('tenant');
        $this->configureSqliteConnection('master');
    }

    public function test_single_database_uses_default_connection_for_all_tables(): void
    {
        $this->useSingleDatabaseMode('single');
        $this->migrateAccounting('single');

        $category = AccountCategory::create([
            'type' => 'ASSET',
            'category_code' => 'CASH_CASH_EQUIVALENT',
            'category_name' => 'Cash & Cash Equivalent',
            'report_type' => 'BS',
            'sequence_no' => 1,
            'status' => true,
        ]);

        $account = Account::create([
            'category_id' => $category->id,
            'code' => '1000',
            'name' => 'Cash',
            'is_postable' => true,
            'status' => true,
        ]);

        $service = Service::create([
            'service_code' => 'FINANCE',
            'service_name' => 'Finance',
            'module_name' => 'FIN',
            'description' => null,
            'is_active' => true,
        ]);

        ServiceAccount::create([
            'service_id' => $service->id,
            'mapping_key' => 'cash',
            'mapping_name' => 'Cash',
            'position' => 'D',
            'account_id' => $account->id,
            'sequence_no' => 1,
            'is_dynamic' => false,
            'is_required' => true,
            'status' => true,
        ]);

        $journal = JournalEntry::create([
            'journal_no' => 'JV/2026/07/0001',
            'trx_date' => now(),
            'service_id' => $service->id,
            'description' => 'Single DB journal',
            'status' => JournalStatus::DRAFT,
        ]);

        JournalEntryDetail::create([
            'journal_entry_id' => $journal->id,
            'account_id' => $account->id,
            'debit' => 100,
            'credit' => 0,
            'description' => 'Cash receipt',
        ]);

        $this->assertSame('acc_accounts', Account::validationTable());
        $this->assertSame('single.acc_journal_entries', JournalEntry::validationTable());
        $this->assertTrue(DB::connection('single')->table('acc_accounts')->where('code', '1000')->exists());
        $this->assertTrue(DB::connection('single')->table('acc_journal_entries')->where('journal_no', 'JV/2026/07/0001')->exists());

        $service = app(ServiceRepository::class)->loadMappings($service);
        $this->assertSame('1000', $service->mappings->first()->account->code);
        $journal = app(JournalRepository::class)->attachViewRelations($journal);
        $this->assertSame('CASH_CASH_EQUIVALENT', $journal->details->first()->account->category_id ? AccountCategory::where('id', $journal->details->first()->account->category_id)->value('category_code') : null);
    }

    public function test_shared_master_mode_uses_master_connection_for_master_tables(): void
    {
        $this->useTenantWithSharedMasterMode();
        $this->migrateAccounting('tenant');

        $category = AccountCategory::create([
            'type' => 'ASSET',
            'category_code' => 'CASH_CASH_EQUIVALENT',
            'category_name' => 'Cash & Cash Equivalent',
            'report_type' => 'BS',
            'sequence_no' => 1,
            'status' => true,
        ]);

        $account = Account::create([
            'category_id' => $category->id,
            'code' => '1000',
            'name' => 'Cash',
            'is_postable' => true,
            'status' => true,
        ]);

        $service = Service::create([
            'service_code' => 'FINANCE',
            'service_name' => 'Finance',
            'module_name' => 'FIN',
            'description' => null,
            'is_active' => true,
        ]);

        $mapping = ServiceAccount::create([
            'service_id' => $service->id,
            'mapping_key' => 'cash',
            'mapping_name' => 'Cash',
            'position' => 'D',
            'account_id' => $account->id,
            'sequence_no' => 1,
            'is_dynamic' => false,
            'is_required' => true,
            'status' => true,
        ]);

        $journal = JournalEntry::create([
            'journal_no' => 'JV/2026/07/0001',
            'trx_date' => now(),
            'service_id' => $service->id,
            'description' => 'Shared master journal',
            'status' => JournalStatus::DRAFT,
        ]);

        JournalEntryDetail::create([
            'journal_entry_id' => $journal->id,
            'account_id' => $account->id,
            'debit' => 100,
            'credit' => 0,
            'description' => 'Cash receipt',
        ]);

        $this->assertSame('master.acc_accounts', Account::validationTable());
        $this->assertSame('tenant.acc_journal_entries', JournalEntry::validationTable());
        $this->assertTrue(DB::connection('master')->table('acc_accounts')->where('code', '1000')->exists());
        $this->assertTrue(DB::connection('tenant')->table('acc_journal_entries')->where('journal_no', 'JV/2026/07/0001')->exists());

        $service = app(ServiceRepository::class)->loadMappings($service);
        $this->assertSame($mapping->id, $service->mappings->first()->id);
        $this->assertSame('1000', $service->mappings->first()->account->code);

        $journal = app(JournalRepository::class)->attachViewRelations($journal);
        $this->assertSame('1000', $journal->details->first()->account->code);
        $this->assertSame('CASH_CASH_EQUIVALENT', AccountCategory::where('id', $journal->details->first()->account->category_id)->value('category_code'));
    }

    public function test_journal_show_endpoint_uses_transaction_connection_in_shared_master_mode(): void
    {
        $this->useTenantWithSharedMasterMode();
        $this->migrateAccounting('tenant');

        $category = AccountCategory::create([
            'type' => 'ASSET',
            'category_code' => 'CASH_CASH_EQUIVALENT',
            'category_name' => 'Cash & Cash Equivalent',
            'report_type' => 'BS',
            'sequence_no' => 1,
            'status' => true,
        ]);

        $account = Account::create([
            'category_id' => $category->id,
            'code' => '1000',
            'name' => 'Cash',
            'is_postable' => true,
            'status' => true,
        ]);

        $service = Service::create([
            'service_code' => 'FINANCE',
            'service_name' => 'Finance',
            'module_name' => 'FIN',
            'description' => null,
            'is_active' => true,
        ]);

        $journal = JournalEntry::create([
            'journal_no' => 'JV/2026/07/0002',
            'trx_date' => now(),
            'service_id' => $service->id,
            'description' => 'Journal show endpoint',
            'status' => JournalStatus::DRAFT,
        ]);

        JournalEntryDetail::create([
            'journal_entry_id' => $journal->id,
            'account_id' => $account->id,
            'debit' => 250,
            'credit' => 0,
            'description' => 'Cash receipt',
        ]);

        $response = $this->getJson("/api/accounting/journals/{$journal->id}");

        $response->assertOk()
            ->assertJsonPath('data.id', $journal->id)
            ->assertJsonPath('data.details.0.account.code', '1000');
    }

    public function test_audit_log_endpoint_reads_master_and_transaction_connections(): void
    {
        $this->useTenantWithSharedMasterMode();
        $this->migrateAccounting('tenant');

        // Master data change: logged on the master connection.
        $category = AccountCategory::create(['type' => 'ASSET', 'category_code' => 'CASH', 'category_name' => 'Kas', 'report_type' => 'BS', 'sequence_no' => 1, 'status' => true]);
        // Draft journal edit: logged on the tenant (transaction) connection.
        $journal = JournalEntry::create(['journal_no' => 'JV/2026/07/0009', 'trx_date' => now(), 'status' => JournalStatus::DRAFT]);
        \ESolution\LaravelAccounting\Models\AuditLog::record($journal, 'updated', ['description' => null], ['description' => 'x']);

        $this->assertSame(1, DB::connection('master')->table('acc_audit_logs')->count());
        $this->assertSame(1, DB::connection('tenant')->table('acc_audit_logs')->count());

        $this->getJson('/api/accounting/audit-logs')->assertOk()->assertJsonPath('total', 2);
        $this->getJson('/api/accounting/audit-logs?per_page=1&page=2')->assertOk()->assertJsonPath('total', 2)->assertJsonCount(1, 'data');
        $this->assertNotNull($category);
    }

    public function test_general_ledger_endpoint_uses_transaction_connection_in_shared_master_mode(): void
    {
        $this->useTenantWithSharedMasterMode();
        $this->migrateAccounting('tenant');

        $category = AccountCategory::create([
            'type' => 'ASSET',
            'category_code' => 'CASH_CASH_EQUIVALENT',
            'category_name' => 'Cash & Cash Equivalent',
            'report_type' => 'BS',
            'sequence_no' => 1,
            'status' => true,
        ]);

        $account = Account::create([
            'category_id' => $category->id,
            'code' => '1000',
            'name' => 'Cash',
            'is_postable' => true,
            'status' => true,
        ]);

        MonthlyBalance::create([
            'fiscal_year' => 2026,
            'fiscal_month' => 7,
            'account_id' => $account->id,
            'opening_balance' => 100,
            'total_debit' => 0,
            'total_credit' => 0,
            'ending_balance' => 100,
            'journal_count' => 0,
            'closed_at' => null,
            'closed_by' => null,
        ]);

        $journal = JournalEntry::create([
            'journal_no' => 'JV/2026/07/0003',
            'trx_date' => '2026-07-10',
            'service_id' => null,
            'description' => 'General ledger test',
            'status' => JournalStatus::DRAFT,
        ]);

        JournalEntryDetail::create([
            'journal_entry_id' => $journal->id,
            'account_id' => $account->id,
            'debit' => 50,
            'credit' => 0,
            'description' => 'Cash receipt',
        ]);
        $journal->update(['status' => JournalStatus::POSTED]); // lines first, then post

        $response = $this->getJson("/api/accounting/reports/general-ledger?account_id={$account->id}&start_date=2026-07-15&end_date=2026-07-31");

        $response->assertOk()
            ->assertJsonPath('data.account.id', $account->id)
            ->assertJsonPath('data.opening_balance', '150.00');
    }

    public function test_multi_tenant_without_shared_master_keeps_master_data_on_tenant_connection(): void
    {
        $this->useTenantModeWithoutSharedMaster();
        $this->migrateAccounting('tenant');

        $category = AccountCategory::create([
            'type' => 'ASSET',
            'category_code' => 'CASH_CASH_EQUIVALENT',
            'category_name' => 'Cash & Cash Equivalent',
            'report_type' => 'BS',
            'sequence_no' => 1,
            'status' => true,
        ]);

        $account = Account::create([
            'category_id' => $category->id,
            'code' => '1000',
            'name' => 'Cash',
            'is_postable' => true,
            'status' => true,
        ]);

        $service = Service::create([
            'service_code' => 'FINANCE',
            'service_name' => 'Finance',
            'module_name' => 'FIN',
            'description' => null,
            'is_active' => true,
        ]);

        $journal = JournalEntry::create([
            'journal_no' => 'JV/2026/07/0001',
            'trx_date' => now(),
            'service_id' => $service->id,
            'description' => 'Tenant journal',
            'status' => JournalStatus::DRAFT,
        ]);

        JournalEntryDetail::create([
            'journal_entry_id' => $journal->id,
            'account_id' => $account->id,
            'debit' => 100,
            'credit' => 0,
            'description' => 'Cash receipt',
        ]);

        $this->assertSame('acc_accounts', Account::validationTable());
        $this->assertSame('tenant.acc_journal_entries', JournalEntry::validationTable());
        $this->assertTrue(DB::connection('tenant')->table('acc_accounts')->where('code', '1000')->exists());
        $this->assertTrue(DB::connection('tenant')->table('acc_journal_entries')->where('journal_no', 'JV/2026/07/0001')->exists());
    }

    public function test_master_migration_uses_master_connection_when_shared_database_is_enabled(): void
    {
        $this->useTenantWithSharedMasterMode();
        $this->createEmptyConnection('master');
        $this->createEmptyConnection('tenant');

        $migration = require dirname(__DIR__, 2).'/database/migrations/accounting/2026_01_01_000001_create_acc_account_categories_table.php';
        $migration->up();

        $this->assertTrue(Schema::connection('master')->hasTable('acc_account_categories'));
        $this->assertFalse(Schema::connection('tenant')->hasTable('acc_account_categories'));

        $migration->down();
    }

    public function test_report_mapping_migration_uses_master_connection_when_shared_database_is_enabled(): void
    {
        $this->useTenantWithSharedMasterMode();
        $this->createEmptyConnection('master');
        $this->createEmptyConnection('tenant');

        $migration = require dirname(__DIR__, 2).'/database/migrations/accounting/2026_01_01_000009_create_acc_report_mappings_table.php';
        $migration->up();

        $this->assertSame('master.acc_report_mappings', ReportMapping::validationTable());
        $this->assertTrue(Schema::connection('master')->hasTable('acc_report_mappings'));
        $this->assertFalse(Schema::connection('tenant')->hasTable('acc_report_mappings'));

        $migration->down();
    }

    public function test_master_migrations_skip_if_already_exist(): void
    {
        $this->useTenantWithSharedMasterMode();
        $this->createEmptyConnection('master');
        $this->createEmptyConnection('tenant');

        $migration = require dirname(__DIR__, 2).'/database/migrations/accounting/2026_01_01_000001_create_acc_account_categories_table.php';
        $migration->up();

        $this->assertTrue(Schema::connection('master')->hasTable('acc_account_categories'));

        try {
            $migration->up();
            $this->assertTrue(true);
        } catch (\Throwable $e) {
            $this->fail('Migration failed when running a second time on existing table: '.$e->getMessage());
        }
    }

    private function useSingleDatabaseMode(string $connection): void
    {
        $this->createEmptyConnection($connection);
        Config::set('database.default', $connection);
        Config::set('accounting.master_data.use_shared_database', false);
        Config::set('accounting.master_data.connection', 'master');

        DB::purge($connection);
        DB::reconnect($connection);
    }

    private function useTenantModeWithoutSharedMaster(): void
    {
        $this->createEmptyConnection('tenant');
        Config::set('database.default', 'tenant');
        Config::set('accounting.master_data.use_shared_database', false);
        Config::set('accounting.master_data.connection', 'master');

        DB::purge('tenant');
        DB::reconnect('tenant');
    }

    private function useTenantWithSharedMasterMode(): void
    {
        $this->createEmptyConnection('tenant');
        $this->createEmptyConnection('master');

        Config::set('database.default', 'tenant');
        Config::set('accounting.master_data.use_shared_database', true);
        Config::set('accounting.master_data.connection', 'master');

        DB::purge('tenant');
        DB::purge('master');
        DB::reconnect('tenant');
        DB::reconnect('master');
    }

    private function configureSqliteConnection(string $name): void
    {
        Config::set("database.connections.{$name}", [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]);

        DB::purge($name);
    }

    private function createEmptyConnection(string $name): void
    {
        $this->configureSqliteConnection($name);
        DB::reconnect($name);
    }



}
