<?php

namespace ESolution\LaravelAccounting\Tests;

use ElgiborSolution\Support\SupportServiceProvider;
use ESolution\LaravelAccounting\AccountingServiceProvider;
use ESolution\LaravelAccounting\Tests\Support\FakeTenancy;
use ESolution\LaravelAccounting\Tests\Support\FakeTenant;
use Illuminate\Support\Facades\Schema;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Gate;
use Orchestra\Testbench\TestCase as BaseTestCase;

require_once __DIR__.'/Support/fake_tenancy.php';

class TestCase extends BaseTestCase
{
    /** Grant every ability to the acting user; security tests switch this off. */
    protected bool $grantAllAbilities = true;

    protected function getPackageProviders($app)
    {
        return [
            SupportServiceProvider::class,
            AccountingServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app)
    {
        $app['config']->set('database.default', 'testbench');
        $app['config']->set('database.connections.testbench', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);

        $app['config']->set('auth.guards.api', ['driver' => 'session', 'provider' => 'users']);
        $app['config']->set('auth.providers.users', ['driver' => 'eloquent', 'model' => User::class]);
        $app['config']->set('cache.default', 'array');
    }

    protected function setUp(): void
    {
        parent::setUp();

        FakeTenancy::reset();

        Gate::before(fn ($user = null, string $ability = '') => $this->grantAllAbilities && ! str_starts_with($ability, 'accounting-') && ! str_starts_with($ability, 'elgibor.') ? true : null);
        Gate::define('elgibor.tenant-access', fn ($user, string $tenant) => true);

        $this->actingAs($this->makeUser(1), 'api');
    }

    /** Register a tenant in the central (testbench) DB and point tenancy at FakeTenant. */
    protected function registerTenant(string $id): FakeTenant
    {
        config()->set('tenancy.tenant_model', FakeTenant::class);

        $schema = Schema::connection('testbench');
        if (! $schema->hasTable('tenants')) {
            $schema->create('tenants', function ($table) {
                $table->string('id')->primary();
                $table->timestamps();
            });
        }

        return FakeTenant::query()->firstOrCreate(['id' => $id]);
    }

    protected function makeUser(int $id): User
    {
        return (new User)->forceFill(['id' => $id, 'name' => 'User '.$id]);
    }

    /**
     * Run the real package migrations on the given connection (default: current default).
     * Master tables follow accounting.master_data (shared master connection when enabled).
     */
    protected function migrateAccounting(?string $connection = null): void
    {
        $this->artisan('migrate', [
            '--database' => $connection ?? config('database.default'),
            '--path' => realpath(__DIR__.'/../database/migrations/accounting'),
            '--realpath' => true,
        ])->assertSuccessful();
    }
}
