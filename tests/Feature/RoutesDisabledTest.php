<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Tests\TestCase;

class RoutesDisabledTest extends TestCase
{
    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);

        $app['config']->set('accounting.routes.enabled', false);
    }

    public function test_routes_can_be_disabled(): void
    {
        $this->getJson('/api/accounting/accounts')->assertNotFound();
        $this->assertNull($this->app['router']->getRoutes()->getByName('journals.store'));
    }
}
