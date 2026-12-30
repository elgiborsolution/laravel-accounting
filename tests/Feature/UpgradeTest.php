<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ElgiborSolution\Support\Exceptions\LegacyConfigException;
use ESolution\LaravelAccounting\AccountingServiceProvider;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

/** 4.0 breaks: removed keys fail loudly, route config shape, install command. */
class UpgradeTest extends TestCase
{
    /** @param  string  $command  artisan command in argv (LegacyConfig only warns in maintenance commands) */
    private function bootProviderAgain(bool $console, string $command = 'package:discover'): void
    {
        $property = new \ReflectionProperty($this->app, 'isRunningInConsole');
        $before = [$property->getValue($this->app), $_SERVER['argv'] ?? null];
        $property->setValue($this->app, $console);
        $_SERVER['argv'] = ['artisan', $command];
        try {
            (new AccountingServiceProvider($this->app))->boot();
        } finally {
            $property->setValue($this->app, $before[0]);
            $_SERVER['argv'] = $before[1];
        }
    }

    /** A 3.x published config/accounting.php, untouched. */
    private function untouchedOldConfig(): array
    {
        return [
            'accounting.route' => [
                'enabled' => true,
                'prefix' => 'api/accounting',
                'middleware' => ['api', 'auth:api'],
                'authorize' => true,
            ],
            'accounting.tenancy' => ['gate' => 'accounting-tenant-access', 'require_gate' => true],
        ];
    }

    public function test_untouched_old_values_are_inert(): void
    {
        config($this->untouchedOldConfig());

        $this->bootProviderAgain(console: false);
        $this->addToAssertionCount(1);
    }

    public function test_customized_removed_keys_fail_except_in_maintenance_commands(): void
    {
        config($this->untouchedOldConfig());
        config([
            'accounting.route.prefix' => 'api/ledger',
            'accounting.route.enabled' => false,
            'accounting.tenancy.require_gate' => false,
            'accounting.removed_env' => ['ACCOUNTING_TENANCY_REQUIRE_GATE' => true],
        ]);

        try {
            $this->bootProviderAgain(console: false);
            $this->fail('expected LegacyConfigException');
        } catch (LegacyConfigException $e) {
            $this->assertStringContainsString('accounting.route.prefix: moved to routes.prefix', $e->getMessage());
            $this->assertStringContainsString('accounting.route.enabled: moved to routes.enabled', $e->getMessage());
            $this->assertStringContainsString('accounting.tenancy.require_gate', $e->getMessage());
            $this->assertStringContainsString('env ACCOUNTING_TENANCY_REQUIRE_GATE', $e->getMessage());
            $this->assertStringNotContainsString('accounting.tenancy.gate', $e->getMessage());
        }

        foreach (['accounting:close-year', 'queue:work', 'route:cache', 'migrate'] as $command) {
            try {
                $this->bootProviderAgain(console: true, command: $command);
                $this->fail("expected LegacyConfigException in {$command}");
            } catch (LegacyConfigException) {
            }
        }

        Log::spy();
        $this->bootProviderAgain(console: true, command: 'accounting:install');
        $this->bootProviderAgain(console: true, command: 'package:discover');
        Log::shouldHaveReceived('warning')->twice();
    }

    public function test_old_config_only_warns_in_accounting_install_and_throws_in_other_commands(): void
    {
        config(['accounting.route.prefix' => 'api/ledger']);

        Log::spy();
        $this->bootProviderAgain(console: true, command: 'accounting:install');
        Log::shouldHaveReceived('warning')->once();

        foreach (['passport:install', 'other:install', 'accounting:close-year'] as $command) {
            try {
                $this->bootProviderAgain(console: true, command: $command);
                $this->fail("expected LegacyConfigException in {$command}");
            } catch (LegacyConfigException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_customized_tenancy_gate_name_fails(): void
    {
        config(['accounting.tenancy' => ['gate' => 'my-tenant-gate']]);

        $this->expectException(LegacyConfigException::class);
        $this->bootProviderAgain(console: false);
    }

    public function test_old_published_routes_block_without_prefix_fails_route_cache(): void
    {
        // An app whose config replaced `routes` without `prefix`: route:cache must not write a table without the package routes.
        config(['accounting.routes' => ['enabled' => true, 'middleware' => ['api']]]);

        $this->expectException(LegacyConfigException::class);
        $this->bootProviderAgain(console: true, command: 'route:cache');
    }

    public function test_prefix_and_disabling_come_from_config(): void
    {
        config(['accounting.routes.prefix' => '/x/ledger/']);
        $this->bootProviderAgain(console: true);
        $uris = collect(Route::getRoutes()->getRoutes())->map->uri();

        $this->assertContains('x/ledger/journals', $uris);
        $this->assertContains('x/ledger/{tenantId}/journals', $uris);
    }

    public function test_install_is_idempotent_and_force_overwrites(): void
    {
        $target = config_path('accounting.php');
        File::delete($target);

        try {
            $this->artisan('accounting:install', ['--no-interaction' => true])
                ->expectsOutputToContain('Accounting.Journals.Reverse')
                ->expectsOutputToContain('accounting:doctor')
                ->assertSuccessful();
            $this->assertFileExists($target);

            file_put_contents($target, "<?php return ['edited' => true];\n");
            $this->artisan('accounting:install', ['--no-interaction' => true])->assertSuccessful();
            $this->assertStringContainsString('edited', (string) file_get_contents($target));

            $this->artisan('accounting:install', ['--force' => true, '--no-interaction' => true])->assertSuccessful();
            $this->assertStringNotContainsString('edited', (string) file_get_contents($target));
        } finally {
            File::delete($target);
        }
    }
}
