<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use Closure;
use ElgiborSolution\Support\Tenancy\DefaultTenantResolver;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Auth\AuthManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

/** Requests without a user (app service auth): a named tenant must equal the app-set trusted attribute. */
class TrustedTenantTest extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        // Routes are registered at boot: a guard-less stack with a stand-in for the app's service-auth middleware.
        $app['router']->aliasMiddleware('test.service-auth', TestServiceAuth::class);
        $app['config']->set('accounting.routes.middleware', ['api', 'test.service-auth']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->make(AuthManager::class)->forgetGuards();
        $this->registerTenant('tenant-a');
        $this->registerTenant('tenant-b');
    }

    public function test_named_tenant_must_equal_the_trusted_attribute(): void
    {
        $this->getJson('/api/accounting/tenant-a/services', ['X-Service-Tenant' => 'tenant-a'])->assertOk();
        $this->assertSame('tenant-a', tenancy()->tenant->getKey());

        $this->getJson('/api/accounting/tenant-b/services', ['X-Service-Tenant' => 'tenant-a'])->assertForbidden();
    }

    public function test_named_tenant_without_user_or_trusted_attribute_is_forbidden(): void
    {
        $this->getJson('/api/accounting/tenant-a/services')->assertForbidden();
        $this->getJson('/api/accounting/services', ['X-Tenant' => 'tenant-a'])->assertForbidden();
        $this->assertFalse(tenancy()->initialized);
    }
}

class TestServiceAuth
{
    public function handle(Request $request, Closure $next): mixed
    {
        if ($request->hasHeader('X-Service-Tenant')) {
            $request->attributes->set(DefaultTenantResolver::TRUSTED_ATTRIBUTE, $request->header('X-Service-Tenant'));
        }

        return $next($request);
    }
}
