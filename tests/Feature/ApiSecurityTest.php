<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ElgiborSolution\Support\Exceptions\LegacyConfigException;
use ElgiborSolution\Support\Http\PackageRoutes;
use ESolution\LaravelAccounting\Http\Controllers\Api\AccountController;
use ESolution\LaravelAccounting\Tests\Support\SeedsLedger;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Auth\AuthManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

class ApiSecurityTest extends TestCase
{
    use RefreshDatabase;
    use SeedsLedger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedLedgerAccounts();
    }

    private function logout(): void
    {
        $this->app->make(AuthManager::class)->forgetGuards();
    }

    public function test_guests_cannot_reach_write_or_read_routes(): void
    {
        $this->logout();

        $this->postJson('/api/accounting/journals', [])->assertUnauthorized();
        $this->deleteJson("/api/accounting/accounts/{$this->acc['cash']->id}")->assertUnauthorized();
        $this->getJson('/api/accounting/accounts')->assertUnauthorized();
        $this->postJson('/api/accounting/journals/x/reverse', ['reason' => 'x'])->assertUnauthorized();

        $this->assertDatabaseHas('acc_accounts', ['id' => $this->acc['cash']->id]);
    }

    public function test_each_route_requires_its_permission(): void
    {
        $this->grantAllAbilities = false;
        $granted = [];
        Gate::before(function ($user, string $ability) use (&$granted) {
            return str_starts_with($ability, 'Accounting.') ? in_array($ability, $granted, true) : null;
        });

        $this->deleteJson("/api/accounting/accounts/{$this->acc['cash']->id}")->assertForbidden();
        $this->getJson('/api/accounting/accounts')->assertForbidden();
        $this->postJson('/api/accounting/journals', [])->assertForbidden();
        $this->getJson('/api/accounting/reports/trial-balance?year=2026&month=1')->assertForbidden();

        $granted = ['Accounting.Accounts.View'];
        $this->getJson('/api/accounting/accounts')->assertOk();
        $this->deleteJson("/api/accounting/accounts/{$this->acc['cash']->id}")->assertForbidden();

        $granted[] = 'Accounting.Accounts.Delete';
        $this->deleteJson("/api/accounting/accounts/{$this->acc['cash']->id}")->assertOk();
    }

    public function test_permission_names_come_from_config(): void
    {
        $this->assertSame('Accounting.Journals.Reverse', config('accounting.permissions.journals.reverse'));

        $route = collect($this->app['router']->getRoutes()->getRoutes())
            ->first(fn ($r) => $r->getName() === 'journals.reverse');

        $this->assertContains('can:Accounting.Journals.Reverse', $route->gatherMiddleware());
        $this->assertContains('auth:api', $route->gatherMiddleware());
    }

    public function test_unknown_tenant_header_fails_closed(): void
    {
        $this->registerTenant('tenant-a');

        $this->withHeader('X-Tenant', 'no-such-tenant')
            ->getJson('/api/accounting/accounts')
            ->assertNotFound();

        $this->getJson('/api/accounting/no-such-tenant/accounts')->assertNotFound();
    }

    public function test_tenant_header_without_tenancy_configured_fails_closed(): void
    {
        config()->set('tenancy.tenant_model', null);

        $this->withHeader('X-Tenant', 'tenant-a')
            ->getJson('/api/accounting/accounts')
            ->assertNotFound();
    }

    public function test_user_must_pass_the_tenant_access_gate(): void
    {
        $this->registerTenant('tenant-a');
        Gate::define('elgibor.tenant-access', fn ($user, string $tenant) => $tenant === 'tenant-a' && $user->id === 2);

        $this->withHeader('X-Tenant', 'tenant-a')->getJson('/api/accounting/accounts')->assertForbidden();
        $this->getJson('/api/accounting/tenant-a/accounts')->assertForbidden();
        $this->assertFalse(tenancy()->initialized);

        $this->actingAs($this->makeUser(2), 'api');
        $this->withHeader('X-Tenant', 'tenant-a')->getJson('/api/accounting/accounts')->assertOk();
        $this->assertSame('tenant-a', tenancy()->tenant->getKey());
    }

    public function test_without_the_gate_the_users_tenant_attribute_decides(): void
    {
        $this->registerTenant('tenant-a');
        $this->registerTenant('tenant-b');
        $this->app['auth']->forgetGuards();
        // No elgibor.tenant-access gate: TenantResolver::allows() compares the user's tenant_id.
        $gate = $this->app->make(\Illuminate\Contracts\Auth\Access\Gate::class);
        (fn () => $this->abilities = [])->call($gate);

        $this->actingAs($this->makeUser(1)->forceFill(['tenant_id' => 'tenant-a']), 'api');
        $this->getJson('/api/accounting/tenant-b/accounts')->assertForbidden();
        $this->getJson('/api/accounting/tenant-a/accounts')->assertOk();
        $this->assertSame('tenant-a', tenancy()->tenant->getKey());
    }

    public function test_route_and_header_naming_different_tenants_is_forbidden(): void
    {
        $this->registerTenant('tenant-a');
        $this->registerTenant('tenant-b');

        $this->withHeader('X-Tenant', 'tenant-b')->getJson('/api/accounting/tenant-a/accounts')->assertForbidden();
    }

    public function test_tenant_header_is_ignored_outside_package_routes(): void
    {
        $this->registerTenant('tenant-a');
        Gate::define('elgibor.tenant-access', fn () => false);
        Route::middleware(['api', 'auth:api'])->get('host/accounts', [AccountController::class, 'index']);

        // Host routes never read X-Tenant: central data, no tenancy initialized, no 403.
        $this->withHeader('X-Tenant', 'tenant-a')->getJson('/host/accounts')->assertOk();
        $this->assertFalse(tenancy()->initialized);
    }

    public function test_own_app_route_naming_a_tenant_without_the_marker_fails_loudly(): void
    {
        $this->registerTenant('tenant-a');
        Route::middleware(['api', 'auth:api'])->get('custom/{tenantId}/accounts', [AccountController::class, 'index']);

        $this->withoutExceptionHandling();
        $this->expectException(LegacyConfigException::class);
        $this->getJson('/custom/tenant-a/accounts');
    }

    public function test_own_app_route_with_the_marker_resolves_the_tenant(): void
    {
        $this->registerTenant('tenant-a');
        Route::group(PackageRoutes::marker('accounting') + ['middleware' => ['api', 'auth:api']], function () {
            Route::get('custom/{tenantId}/accounts', [AccountController::class, 'index']);
        });

        $this->getJson('/custom/tenant-a/accounts')->assertOk();
        $this->assertSame('tenant-a', tenancy()->tenant->getKey());
    }

    public function test_changed_tenant_route_parameter_fails_loudly_on_tenant_routes(): void
    {
        $this->registerTenant('tenant-a');
        config()->set('elgibor.tenancy.route_parameter', 'tenant');

        $this->getJson('/api/accounting/accounts')->assertOk();

        // Package routes render it through the accounting responder: a logged 500, never central data.
        Log::spy();
        $this->getJson('/api/accounting/tenant-a/accounts')->assertStatus(500);
        $this->assertFalse(tenancy()->initialized);
        Log::shouldHaveReceived('error')->withArgs(fn ($msg, $ctx) => ($ctx['exception'] ?? null) === 'LegacyConfigException'
            && str_contains($ctx['message'], 'route_parameter'))->once();
    }

    public function test_old_tenant_gate_without_the_new_one_fails_loudly(): void
    {
        $this->registerTenant('tenant-a');
        $gate = $this->app->make(\Illuminate\Contracts\Auth\Access\Gate::class);
        (fn () => $this->abilities = [])->call($gate);
        Gate::define('accounting-tenant-access', fn () => true);

        $this->getJson('/api/accounting/accounts')->assertOk(); // no tenant named: unaffected

        Log::spy();
        $this->getJson('/api/accounting/tenant-a/accounts')->assertStatus(500);
        $this->assertFalse(tenancy()->initialized);
        Log::shouldHaveReceived('error')->withArgs(fn ($msg, $ctx) => ($ctx['exception'] ?? null) === 'LegacyConfigException'
            && str_contains($ctx['message'], 'elgibor.tenant-access'))->once();

        Gate::define('elgibor.tenant-access', fn () => true);
        $this->getJson('/api/accounting/tenant-a/accounts')->assertOk();
    }
}
