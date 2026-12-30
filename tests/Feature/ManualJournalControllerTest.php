<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\AccountCategory;
use ESolution\LaravelAccounting\Models\FiscalPeriod;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Models\JournalEntryDetail;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ESolution\LaravelAccounting\Tests\TestCase;

class ManualJournalControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->configureSqliteConnection('single');
        $this->configureSqliteConnection('tenant');
        $this->configureSqliteConnection('master');
    }

    public function test_it_creates_a_manual_journal_successfully_in_single_database_mode(): void
    {
        $this->useSingleDatabaseMode('single');
        $this->migrateAccounting('single');

        [$debitAccount, $creditAccount] = $this->seedPostingAccounts('single');

        $response = $this->postJson('/api/accounting/journals', [
            'trx_date' => '2026-07-13',
            'reference_no' => 'JU-20260713-0001',
            'description' => 'Jurnal penyesuaian akhir bulan',
            'details' => [
                [
                    'account_id' => $debitAccount->id,
                    'type' => 'D',
                    'amount' => 1000000,
                    'description' => 'Kas',
                ],
                [
                    'account_id' => $creditAccount->id,
                    'type' => 'K',
                    'amount' => 1000000,
                    'description' => 'Modal',
                ],
            ],
        ]);

        $response->assertCreated()
            ->assertJsonPath('message', 'Manual journal created successfully')
            ->assertJsonPath('data.reference_no', 'JU-20260713-0001')
            ->assertJsonPath('data.status', 'posted');

        $journalId = $response->json('data.id');

        $this->assertDatabaseHas('acc_journal_entries', [
            'id' => $journalId,
            'service_id' => null,
            'source_type' => 'MANUAL_JOURNAL',
            'reference_no' => 'JU-20260713-0001',
            'status' => JournalStatus::POSTED->value,
        ], 'single');

        $this->assertDatabaseHas('acc_journal_entry_details', [
            'journal_entry_id' => $journalId,
            'account_id' => $debitAccount->id,
            'debit' => 1000000,
            'credit' => 0,
        ], 'single');

        $this->assertDatabaseHas('acc_journal_entry_details', [
            'journal_entry_id' => $journalId,
            'account_id' => $creditAccount->id,
            'debit' => 0,
            'credit' => 1000000,
        ], 'single');
    }

    public function test_it_rejects_unbalanced_manual_journals(): void
    {
        $this->useSingleDatabaseMode('single');
        $this->migrateAccounting('single');

        [$debitAccount, $creditAccount] = $this->seedPostingAccounts('single');

        $response = $this->postJson('/api/accounting/journals', [
            'trx_date' => '2026-07-13',
            'details' => [
                [
                    'account_id' => $debitAccount->id,
                    'type' => 'D',
                    'amount' => 1000000,
                ],
                [
                    'account_id' => $creditAccount->id,
                    'type' => 'K',
                    'amount' => 900000,
                ],
            ],
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['details']);
    }

    public function test_it_rejects_missing_accounts(): void
    {
        $this->useSingleDatabaseMode('single');
        $this->migrateAccounting('single');

        $response = $this->postJson('/api/accounting/journals', [
            'trx_date' => '2026-07-13',
            'details' => [
                [
                    'account_id' => '11111111-1111-1111-1111-111111111111',
                    'type' => 'D',
                    'amount' => 1000000,
                ],
                [
                    'account_id' => '22222222-2222-2222-2222-222222222222',
                    'type' => 'K',
                    'amount' => 1000000,
                ],
            ],
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['details.0.account_id', 'details.1.account_id']);
    }

    public function test_it_rejects_inactive_accounts(): void
    {
        $this->useSingleDatabaseMode('single');
        $this->migrateAccounting('single');

        $this->seedCategory('single');
        $debitAccount = $this->createAccount('single', [
            'code' => '1001',
            'name' => 'Kas',
            'is_postable' => true,
            'status' => false,
        ]);
        $creditAccount = $this->createAccount('single', [
            'code' => '3001',
            'name' => 'Modal',
            'is_postable' => true,
            'status' => true,
        ]);

        $response = $this->postJson('/api/accounting/journals', [
            'trx_date' => '2026-07-13',
            'details' => [
                [
                    'account_id' => $debitAccount->id,
                    'type' => 'D',
                    'amount' => 1000000,
                ],
                [
                    'account_id' => $creditAccount->id,
                    'type' => 'K',
                    'amount' => 1000000,
                ],
            ],
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['details.0.account_id']);
        $this->assertSame("Akun {$debitAccount->id} tidak aktif.", $response->json('errors')['details.0.account_id'][0]);
    }

    public function test_it_rejects_non_postable_accounts(): void
    {
        $this->useSingleDatabaseMode('single');
        $this->migrateAccounting('single');

        $this->seedCategory('single');
        $debitAccount = $this->createAccount('single', [
            'code' => '1001',
            'name' => 'Kas',
            'is_postable' => false,
            'status' => true,
        ]);
        $creditAccount = $this->createAccount('single', [
            'code' => '3001',
            'name' => 'Modal',
            'is_postable' => true,
            'status' => true,
        ]);

        $response = $this->postJson('/api/accounting/journals', [
            'trx_date' => '2026-07-13',
            'details' => [
                [
                    'account_id' => $debitAccount->id,
                    'type' => 'D',
                    'amount' => 1000000,
                ],
                [
                    'account_id' => $creditAccount->id,
                    'type' => 'K',
                    'amount' => 1000000,
                ],
            ],
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['details.0.account_id']);
        $this->assertSame("Akun {$debitAccount->id} adalah akun header dan tidak dapat diposting.", $response->json('errors')['details.0.account_id'][0]);
    }

    public function test_it_rejects_closed_fiscal_periods(): void
    {
        $this->useSingleDatabaseMode('single');
        $this->migrateAccounting('single');

        [$debitAccount, $creditAccount] = $this->seedPostingAccounts('single');
        FiscalPeriod::create([
            'year' => 2026,
            'month' => 7,
            'start_date' => '2026-07-01',
            'end_date' => '2026-07-31',
            'is_closed' => true,
            'closed_at' => now(),
            'closed_by' => null,
        ]);

        $response = $this->postJson('/api/accounting/journals', [
            'trx_date' => '2026-07-13',
            'details' => [
                [
                    'account_id' => $debitAccount->id,
                    'type' => 'D',
                    'amount' => 1000000,
                ],
                [
                    'account_id' => $creditAccount->id,
                    'type' => 'K',
                    'amount' => 1000000,
                ],
            ],
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['trx_date']);
    }

    public function test_it_supports_multi_tenant_routes_with_shared_master_data(): void
    {
        $this->useTenantWithSharedMasterMode();
        $this->migrateAccounting('tenant');
        $this->registerTenant('tenant-a');

        $this->seedCategory('master');
        $debitAccount = $this->createAccount('master', [
            'code' => '1001',
            'name' => 'Kas',
            'is_postable' => true,
            'status' => true,
        ]);
        $creditAccount = $this->createAccount('master', [
            'code' => '3001',
            'name' => 'Modal',
            'is_postable' => true,
            'status' => true,
        ]);

        $response = $this->postJson('/api/accounting/tenant-a/journals', [
            'trx_date' => '2026-07-13',
            'details' => [
                [
                    'account_id' => $debitAccount->id,
                    'type' => 'D',
                    'amount' => 1000000,
                ],
                [
                    'account_id' => $creditAccount->id,
                    'type' => 'K',
                    'amount' => 1000000,
                ],
            ],
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.status', 'posted');

        $journalId = $response->json('data.id');

        $this->assertDatabaseHas('acc_journal_entries', [
            'id' => $journalId,
            'source_type' => 'MANUAL_JOURNAL',
            'status' => JournalStatus::POSTED->value,
        ], 'tenant');

        $this->assertDatabaseHas('acc_journal_entry_details', [
            'journal_entry_id' => $journalId,
            'account_id' => $debitAccount->id,
        ], 'tenant');
    }

    private function seedPostingAccounts(string $connection): array
    {
        $this->seedCategory($connection);

        $debitAccount = $this->createAccount($connection, [
            'code' => '1001',
            'name' => 'Kas',
            'is_postable' => true,
            'status' => true,
        ]);

        $creditAccount = $this->createAccount($connection, [
            'code' => '3001',
            'name' => 'Modal',
            'is_postable' => true,
            'status' => true,
        ]);

        return [$debitAccount, $creditAccount];
    }

    private function seedCategory(string $connection): AccountCategory
    {
        return AccountCategory::on($connection)->create([
            'type' => 'ASSET',
            'category_code' => 'CASH_CASH_EQUIVALENT',
            'category_name' => 'Cash & Cash Equivalent',
            'report_type' => 'BS',
            'sequence_no' => 1,
            'status' => true,
        ]);
    }

    private function createAccount(string $connection, array $attributes): Account
    {
        $category = AccountCategory::on($connection)->first();

        return Account::on($connection)->create(array_merge([
            'category_id' => $category->id,
        ], $attributes));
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
