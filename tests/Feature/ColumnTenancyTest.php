<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\LaravelAccounting\Exceptions\TenantRequiredException;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\AccountCategory;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Services\AccountBalanceService;
use ESolution\LaravelAccounting\Services\JournalService;
use ESolution\LaravelAccounting\Tests\Support\SeedsLedger;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/** accounting.tenancy.mode = column: shared database, tenant_id on every row (D1). */
class ColumnTenancyTest extends TestCase
{
    use RefreshDatabase;
    use SeedsLedger;

    /** @var array<string, array<string, Account>> */
    private array $tenantAccounts = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['accounting.tenancy.mode' => 'column']);

        foreach (['tenant-a', 'tenant-b'] as $tenant) {
            $this->as($tenant, function () use ($tenant) {
                $this->acc = [];
                $this->seedLedgerAccounts();
                $this->tenantAccounts[$tenant] = $this->acc;
            });
        }
    }

    private function as(string $tenant, \Closure $callback): mixed
    {
        return app(TenantResolver::class)->runAs($tenant, $callback);
    }

    public function test_without_a_tenant_reads_and_writes_fail_closed(): void
    {
        try {
            Account::query()->count();
            $this->fail('Query ran without a tenant.');
        } catch (TenantRequiredException $e) {
            $this->assertSame('ACCOUNTING_TENANT_REQUIRED', $e->errorCode());
        }

        $this->expectException(TenantRequiredException::class);
        AccountCategory::create(['type' => 'ASSET', 'category_code' => 'X', 'category_name' => 'X', 'report_type' => 'BS']);
    }

    public function test_rows_are_stamped_scoped_and_unique_per_tenant(): void
    {
        // Same account codes and category codes exist in both tenants (unique keys are per tenant).
        $this->assertSame(2, DB::table('acc_accounts')->where('code', '1001')->count());
        $this->assertSame(['tenant-a', 'tenant-b'], DB::table('acc_accounts')->where('code', '1001')->orderBy('tenant_id')->pluck('tenant_id')->all());

        $this->as('tenant-a', fn () => $this->assertSame(10, Account::count()));
        $this->as('tenant-b', fn () => $this->assertNull(Account::find($this->tenantAccounts['tenant-a']['cash']->id)));

        // A tenant_id given by the caller is ignored: rows always belong to the resolved tenant.
        $category = $this->as('tenant-b', fn () => AccountCategory::query()->first());
        $account = $this->as('tenant-a', function () {
            $account = new Account(['category_id' => $this->tenantAccounts['tenant-a']['cash']->category_id, 'code' => '9999', 'name' => 'X']);
            $account->tenant_id = 'tenant-b';
            $account->save();

            return $account;
        });
        $this->assertSame('tenant-a', DB::table('acc_accounts')->where('id', $account->id)->value('tenant_id'));
        $this->assertNotNull($category);
    }

    public function test_account_roles_are_per_tenant(): void
    {
        foreach (['tenant-a', 'tenant-b'] as $tenant) {
            $this->as($tenant, fn () => \ESolution\LaravelAccounting\Models\AccountRole::create(['role_key' => 'kas', 'account_id' => $this->tenantAccounts[$tenant]['cash']->id]));
        }

        $this->assertSame(2, DB::table('acc_account_roles')->where('role_key', 'kas')->count());
        $this->as('tenant-b', fn () => $this->assertSame(
            [$this->tenantAccounts['tenant-b']['cash']->id],
            \ESolution\LaravelAccounting\Models\AccountRole::pluck('account_id')->all()
        ));
    }

    public function test_journals_numbers_idempotency_and_balances_are_per_tenant(): void
    {
        $post = fn (string $tenant, string $amount, ?string $key = null) => $this->as($tenant, fn () => app(JournalService::class)->journalManual(array_filter([
            'trx_date' => '2026-07-10',
            'idempotency_key' => $key,
            'details' => [
                ['account_id' => $this->tenantAccounts[$tenant]['cash']->id, 'type' => 'D', 'amount' => $amount],
                ['account_id' => $this->tenantAccounts[$tenant]['capital']->id, 'type' => 'K', 'amount' => $amount],
            ],
        ])));

        $a = $post('tenant-a', '100.00', 'same-key');
        $b = $post('tenant-b', '7.00', 'same-key');
        $again = $post('tenant-a', '999.00', 'same-key');

        $this->assertNotSame($a->id, $b->id);
        $this->assertSame($a->id, $again->id);
        $this->assertSame('JV/2026/07/0001', $a->journal_no);
        $this->assertSame('JV/2026/07/0001', $b->journal_no);
        $this->assertSame(['tenant-a', 'tenant-b'], DB::table('acc_journal_entry_details')->distinct()->orderBy('tenant_id')->pluck('tenant_id')->all());

        $balance = fn (string $tenant) => $this->as($tenant, fn () => app(AccountBalanceService::class)
            ->getExactBalances([$this->tenantAccounts[$tenant]['cash']->id], 2026, 7)->first()['ending_balance']);
        $this->assertSame('100.00', $balance('tenant-a'));
        $this->assertSame('7.00', $balance('tenant-b'));

        // 5.0 statements: daily-table path and journal-line path (project filter) are both tenant scoped.
        foreach ([[], ['project_id' => 'none']] as $filters) {
            $statement = fn (string $tenant) => $this->as($tenant, fn () => app(\ESolution\LaravelAccounting\Services\StatementService::class)
                ->totals(null, \Illuminate\Support\Carbon::parse('2026-07-31'), $filters));
            $this->assertSame($filters === [] ? ['100.00'] : [], array_values(array_filter($statement('tenant-a'), fn ($v) => $v > 0)));
            $this->assertSame($filters === [] ? ['7.00'] : [], array_values(array_filter($statement('tenant-b'), fn ($v) => $v > 0)));
        }
    }

    public function test_api_scopes_to_the_users_tenant_and_rejects_other_tenants(): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->makeUser(1)->forceFill(['tenant_id' => 'tenant-a']), 'api');
        // No elgibor.tenant-access gate: the user's tenant_id attribute decides access.
        $gate = $this->app->make(\Illuminate\Contracts\Auth\Access\Gate::class);
        (fn () => $this->abilities = array_diff_key($this->abilities, ['elgibor.tenant-access' => true]))->call($gate);

        $this->getJson('/api/accounting/accounts')->assertOk()->assertJsonCount(10, 'data');
        $this->withHeader('X-Tenant', 'tenant-b')->getJson('/api/accounting/accounts')->assertForbidden();
        $this->flushHeaders();

        // Another tenant's account id does not exist for this tenant.
        $this->postJson('/api/accounting/journals', [
            'trx_date' => '2026-07-10',
            'details' => [
                ['account_id' => $this->tenantAccounts['tenant-b']['cash']->id, 'type' => 'D', 'amount' => 5],
                ['account_id' => $this->tenantAccounts['tenant-a']['capital']->id, 'type' => 'K', 'amount' => 5],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors('details.0.account_id');

        $this->assertSame(0, DB::table('acc_journal_entries')->count());
    }

    public function test_commands_run_for_the_named_tenant(): void
    {
        $this->artisan('accounting:close-month', ['year' => 2026, 'month' => 6, '--tenant' => 'tenant-a'])->assertSuccessful();

        $this->assertSame(['tenant-a'], DB::table('acc_fiscal_periods')->where('is_closed', true)->pluck('tenant_id')->all());
        $this->assertTrue($this->as('tenant-b', fn () => JournalEntry::query()->doesntExist()));
    }
}
