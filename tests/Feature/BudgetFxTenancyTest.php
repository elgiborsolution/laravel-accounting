<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\LaravelAccounting\Facades\Accounting;
use ESolution\LaravelAccounting\Models\Budget;
use ESolution\LaravelAccounting\Models\ExchangeRate;
use ESolution\LaravelAccounting\Tests\Support\SeedsLedger;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/** Column tenancy (accounting.tenancy.mode = column) for exchange rates and budgets (5.1 G5c). */
class BudgetFxTenancyTest extends TestCase
{
    use RefreshDatabase;
    use SeedsLedger;

    /** @var array<string, string> tenant => expense account id */
    private array $expense = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['accounting.tenancy.mode' => 'column']);
        foreach (['tenant-a', 'tenant-b'] as $tenant) {
            $this->as($tenant, function () use ($tenant) {
                $this->acc = [];
                $this->seedLedgerAccounts();
                $this->expense[$tenant] = (string) $this->acc['expense']->id;
            });
        }
    }

    private function as(string $tenant, \Closure $callback): mixed
    {
        return app(TenantResolver::class)->runAs($tenant, $callback);
    }

    public function test_exchange_rates_are_scoped_and_unique_per_tenant(): void
    {
        foreach (['tenant-a' => '16000', 'tenant-b' => '15000'] as $tenant => $rate) {
            // Same currency + source + date in both tenants: the unique key is per tenant.
            $this->as($tenant, fn () => ExchangeRate::create(['currency_code' => 'USD', 'rate_date' => '2026-01-30', 'source' => 'manual', 'rate' => $rate]));
        }
        $this->assertSame(['tenant-a', 'tenant-b'], DB::table('acc_exchange_rates')->orderBy('tenant_id')->pluck('tenant_id')->all());

        $this->assertSame('16000.000000', $this->as('tenant-a', fn () => Accounting::exchangeRates()->rateFor('USD', '2026-01-31', 'manual')));
        $this->assertSame('15000.000000', $this->as('tenant-b', fn () => Accounting::exchangeRates()->rateFor('USD', '2026-01-31', 'manual')));
        $aId = $this->as('tenant-a', fn () => ExchangeRate::query()->value('id'));
        $this->assertNull($this->as('tenant-b', fn () => ExchangeRate::find($aId)), 'tenant B cannot read A');
    }

    public function test_budgets_are_scoped_and_versioned_per_tenant(): void
    {
        $a = $this->as('tenant-a', fn () => Accounting::budgets()->create(['fiscal_year' => 2026, 'name' => 'Anggaran', 'lines' => [
            ['account_id' => $this->expense['tenant-a'], 'annual' => '1200'],
        ]]));
        $b = $this->as('tenant-b', fn () => Accounting::budgets()->create(['fiscal_year' => 2026, 'name' => 'Anggaran']));
        $this->assertSame([1, 1], [$a->version, $b->version], 'versions count per tenant');
        $this->assertSame('tenant-a', DB::table('acc_budget_lines')->where('budget_id', $a->id)->value('tenant_id'));

        $this->as('tenant-b', function () use ($a) {
            $this->assertNull(Budget::find($a->id));
            try {
                Accounting::budgets()->replaceLines($a->id, []);
                $this->fail('tenant B wrote tenant A\'s budget');
            } catch (ModelNotFoundException) {
                $this->addToAssertionCount(1);
            }
        });
        // Tenant B cannot budget tenant A's account either.
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $this->as('tenant-b', fn () => Accounting::budgets()->replaceLines($b->id, [['account_id' => $this->expense['tenant-a'], 'annual' => '1']]));
    }
}
