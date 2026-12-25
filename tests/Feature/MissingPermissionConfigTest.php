<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Tests\TestCase;

class MissingPermissionConfigTest extends TestCase
{
    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);

        $app['config']->set('accounting.permissions.accounts.delete', null);
    }

    public function test_route_without_configured_permission_is_denied(): void
    {
        $route = $this->app['router']->getRoutes()->getByName('accounts.destroy');

        $this->assertContains('can:accounting-unconfigured-permission', $route->gatherMiddleware());
        $this->deleteJson('/api/accounting/accounts/00000000-0000-0000-0000-000000000000')->assertForbidden();
    }
}
