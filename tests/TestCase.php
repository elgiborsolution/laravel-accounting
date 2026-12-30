<?php

namespace ESolution\LaravelAccounting\Tests;

use ElgiborSolution\Support\SupportServiceProvider;
use ESolution\LaravelAccounting\AccountingServiceProvider;
use ESolution\LaravelAccounting\Tests\Support\FakeTenancy;
use ESolution\LaravelAccounting\Tests\Support\FakeTenant;
use Illuminate\Database\Events\DatabaseRefreshed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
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
        $app['config']->set('database.connections.testbench', self::testConnection());

        $app['config']->set('auth.guards.api', ['driver' => 'session', 'provider' => 'users']);
        $app['config']->set('auth.providers.users', ['driver' => 'eloquent', 'model' => User::class]);
        $app['config']->set('cache.default', 'array');

        // Right after RefreshDatabase's migrate:fresh, before its transaction: DDL inside it would commit it on MySQL.
        $app['events']->listen(DatabaseRefreshed::class, fn () => $this->createTenantsTable());
    }

    /** ACCOUNTING_TEST_DB=mysql|pgsql (CI services) runs the suite on that server; default SQLite in memory. */
    public static function databaseDriver(): string
    {
        return in_array(env('ACCOUNTING_TEST_DB'), ['mysql', 'pgsql'], true) ? env('ACCOUNTING_TEST_DB') : 'sqlite';
    }

    /** ACCOUNTING_TEST_PREFIX=es_ runs the suite with a connection table prefix (stancl / Financia style). */
    public static function tablePrefix(): string
    {
        return (string) env('ACCOUNTING_TEST_PREFIX', '');
    }

    protected static function testConnection(): array
    {
        $server = [
            'host' => env('DB_HOST', '127.0.0.1'),
            'database' => env('DB_DATABASE', 'testing'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'prefix' => self::tablePrefix(),
        ];

        return match (self::databaseDriver()) {
            'mysql' => $server + ['driver' => 'mysql', 'port' => env('DB_PORT', 3306), 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'strict' => true, 'engine' => 'InnoDB'],
            'pgsql' => $server + ['driver' => 'pgsql', 'port' => env('DB_PORT', 5432), 'charset' => 'utf8', 'schema' => 'public', 'sslmode' => 'prefer'],
            default => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => self::tablePrefix(), 'foreign_key_constraints' => true],
        };
    }

    protected function setUp(): void
    {
        // A server database outlives the test: start every test from an empty schema, like SQLite :memory:.
        if (self::databaseDriver() !== 'sqlite') {
            RefreshDatabaseState::$migrated = false;
        }

        parent::setUp();

        if (self::databaseDriver() !== 'sqlite' && ! in_array(RefreshDatabase::class, class_uses_recursive(static::class), true)) {
            $this->artisan('db:wipe', ['--database' => 'testbench', '--drop-views' => true])->run();
        }

        FakeTenancy::reset();

        Gate::before(fn ($user = null, string $ability = '') => $this->grantAllAbilities && ! str_starts_with($ability, 'accounting-') && ! str_starts_with($ability, 'elgibor.') ? true : null);
        Gate::define('elgibor.tenant-access', fn ($user, string $tenant) => true);

        $this->actingAs($this->makeUser(1), 'api');
    }

    /** Register a tenant in the central (testbench) DB and point tenancy at FakeTenant. */
    protected function registerTenant(string $id): FakeTenant
    {
        config()->set('tenancy.tenant_model', FakeTenant::class);

        $this->createTenantsTable();

        return FakeTenant::query()->firstOrCreate(['id' => $id]);
    }

    protected function createTenantsTable(): void
    {
        $schema = Schema::connection('testbench');
        if (! $schema->hasTable('tenants')) {
            $schema->create('tenants', function ($table) {
                $table->string('id')->primary();
                $table->timestamps();
            });
        }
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
