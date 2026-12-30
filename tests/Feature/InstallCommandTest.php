<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\LaravelAccounting\Database\Seeders\AccountCategorySeeder;
use ESolution\LaravelAccounting\Database\Seeders\AccountSeeder;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\AccountRole;
use ESolution\LaravelAccounting\Models\Service;
use ESolution\LaravelAccounting\Models\ServiceAccount;
use ESolution\LaravelAccounting\Models\TaxCode;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Console\ClosureCommand;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\Attributes\DefineEnvironment;

/** accounting:install (5.0 G4): one command, idempotent, connection and column tenancy. */
class InstallCommandTest extends TestCase
{
    protected function tearDown(): void
    {
        File::delete(config_path('accounting.php'));

        parent::tearDown();
    }

    private function counts(): array
    {
        return [
            'accounts' => Account::query()->count(),
            'roles' => AccountRole::query()->count(),
            'services' => Service::query()->count(),
            'mappings' => ServiceAccount::query()->count(),
            'tax_codes' => TaxCode::query()->count(),
        ];
    }

    public function test_fresh_install_in_connection_mode_is_complete_clean_and_idempotent(): void
    {
        $flags = ['--industry' => 'jasa', '--entity' => 'cv', '--tier' => 'sak_emkm', '--tenancy' => 'connection', '--no-interaction' => true];

        $this->artisan('accounting:install', $flags)
            ->expectsOutputToContain('Template jasa.cv.sak_emkm')
            ->expectsOutputToContain('0 galat')
            ->expectsOutputToContain('accounting:opening-balance')
            ->assertSuccessful();

        $this->assertFileExists(config_path('accounting.php'));
        $first = $this->counts();
        foreach ($first as $what => $count) {
            $this->assertGreaterThan(0, $count, $what);
        }
        // The chosen template, not the config default (dagang/pt).
        $this->assertNotNull(Account::query()->where('template_key', 'modal_sekutu_komplementer')->first());
        $this->assertNull(Account::query()->where('template_key', 'modal_saham')->first());

        // An app edit survives a re-run (insert-missing), and nothing is duplicated.
        $kas = Account::query()->where('template_key', 'kas_besar')->firstOrFail();
        $kas->update(['name' => 'Kas Toko']);

        $this->artisan('accounting:install', $flags)->assertSuccessful();

        $this->assertSame($first, $this->counts());
        $this->assertSame('Kas Toko', $kas->fresh()->name);
    }

    public function test_column_mode_seeds_per_tenant(): void
    {
        $flags = ['--tenancy' => 'column', '--no-interaction' => true];

        // Without a tenant: schema only, seeding is explained instead of done.
        $this->artisan('accounting:install', $flags)
            ->expectsOutputToContain('--tenant=<id>')
            ->assertSuccessful();
        $this->assertSame('column', config('accounting.tenancy.mode'));

        $this->artisan('accounting:install', $flags + ['--tenant' => 'toko-a'])->assertSuccessful();
        $this->artisan('accounting:install', $flags + ['--tenant' => 'toko-a'])->assertSuccessful();
        $this->artisan('accounting:install', $flags + ['--tenant' => 'toko-b'])->assertSuccessful();

        $resolver = app(TenantResolver::class);
        $a = $resolver->runAs('toko-a', fn () => $this->counts());
        $b = $resolver->runAs('toko-b', fn () => $this->counts());

        $this->assertGreaterThan(0, $a['accounts']);
        $this->assertGreaterThan(0, $a['tax_codes']);
        $this->assertSame($a, $b, 'Each tenant gets the same template exactly once.');
    }

    public function test_a_4x_chart_is_left_alone_but_gets_tax_codes(): void
    {
        $this->artisan('migrate')->assertSuccessful();
        $this->seed(AccountCategorySeeder::class);
        $this->seed(AccountSeeder::class);
        $legacy = Account::query()->count();

        $this->artisan('accounting:install', ['--no-interaction' => true])
            ->expectsOutputToContain('accounting:coa:migrate')
            ->run();

        $this->assertSame($legacy, Account::query()->count(), 'No template account mixed into a 4.x chart.');
        $this->assertNull(Account::query()->whereNotNull('template_key')->first());
        $this->assertGreaterThan(0, TaxCode::query()->count());
        $this->assertNotNull(Service::query()->where('service_code', 'TAX_SALES_PPN')->first(), 'TAX_* services are added without template accounts.');
    }

    public function test_a_published_3x_4x_tenancy_block_without_mode_falls_back_to_connection(): void
    {
        // An app config published by 3.x/4.x replaces the whole tenancy block: gate keys, no `mode`.
        config()->set('accounting.tenancy', ['gate' => null, 'require_gate' => false]);

        $this->artisan('accounting:install', ['--no-interaction' => true])->assertSuccessful();

        $this->assertGreaterThan(0, Account::query()->whereNotNull('template_key')->count());
        $this->assertNull(Account::query()->where('tenant_id', '!=', '')->first(), 'Connection mode: rows are not stamped.');
    }

    public function test_invalid_choice_is_refused(): void
    {
        $this->artisan('accounting:install', ['--industry' => 'tambang', '--no-interaction' => true])->assertFailed();
        $this->assertFileDoesNotExist(config_path('accounting.php'));
    }

    public function test_interactive_choices_are_used(): void
    {
        $this->artisan('accounting:install')
            ->expectsChoice('Jenis usaha (industry)', 'manufaktur', ['dagang', 'jasa', 'manufaktur'])
            ->expectsChoice('Bentuk badan usaha (entity)', 'pt', ['pt', 'cv', 'ud', 'koperasi'])
            ->expectsChoice('Standar akuntansi (tier)', 'sak_ep', ['sak_indonesia', 'sak_ep', 'sak_emkm'])
            ->expectsChoice('Mode tenancy', 'connection', ['connection', 'column'])
            ->expectsOutputToContain('ACCOUNTING_COA_INDUSTRY=manufaktur')
            ->assertSuccessful();

        $this->assertNotNull(Account::query()->where('template_key', 'persediaan_barang_jadi')->first());
    }

    public function test_open_item_backfill_is_skipped_on_request_or_above_the_limit(): void
    {
        $flags = ['--industry' => 'dagang', '--entity' => 'pt', '--tier' => 'sak_ep', '--tenancy' => 'connection', '--no-interaction' => true];
        $this->artisan('accounting:install', $flags)->assertSuccessful();
        $roles = \ESolution\LaravelAccounting\Facades\Accounting::roles();
        \ESolution\LaravelAccounting\Facades\Accounting::journal()->journalManual(['trx_date' => now()->toDateString(), 'details' => [
            ['account_id' => $roles->resolveOrFail('piutang_usaha'), 'type' => 'D', 'amount' => '100', 'counterparty_type' => 'customer', 'counterparty_id' => 'C1'],
            ['account_id' => $roles->resolveOrFail('pendapatan_penjualan'), 'type' => 'K', 'amount' => '100'],
        ]]);
        \Illuminate\Support\Facades\DB::table('acc_open_items')->delete();   // a journal posted before 5.1
        $items = fn () => \ESolution\LaravelAccounting\Models\Subledger\OpenItem::query()->count();

        $this->artisan('accounting:install', $flags + ['--skip-backfill' => true])->expectsOutputToContain('Backfill pos terbuka dilewati')->assertSuccessful();
        $this->assertSame(0, $items());

        config(['accounting.subledger.install_backfill_limit' => 0]);
        $this->artisan('accounting:install', $flags)->expectsOutputToContain('php artisan accounting:open-items:backfill')->assertSuccessful();
        $this->assertSame(0, $items());

        config(['accounting.subledger.install_backfill_limit' => 5000]);
        $this->artisan('accounting:install', $flags)->assertSuccessful();
        $this->assertSame(1, $items());
    }

    /** @var list<array<string, mixed>> options of every tenants:migrate call */
    private array $tenantMigrations = [];

    /** Stand-in for stancl's tenants:migrate: records the call and optionally migrates the test database as "the tenant". */
    private function fakeStancl(bool $migrate, int $exitCode = 0): void
    {
        $this->registerTenant('t1');
        $calls = &$this->tenantMigrations;
        $this->app[Kernel::class]->registerCommand(new ClosureCommand('tenants:migrate {--path=*} {--realpath} {--force} {--tenants=*}', function () use (&$calls, $migrate, $exitCode) {
            $calls[] = $this->options();
            if ($migrate) {
                $this->call('migrate', ['--path' => $this->option('path'), '--realpath' => true, '--force' => true]);
            }

            return $exitCode;
        }));
    }

    private function hasAccountingTables(): bool
    {
        return Schema::hasTable('acc_accounts');
    }

    public function test_stancl_migrates_the_tenants_not_the_central_database(): void
    {
        $this->fakeStancl(migrate: false);

        // No acc_* tables centrally: the doctor is skipped (per tenant), so the install succeeds (set -e deploys).
        $this->artisan('accounting:install', ['--tenancy' => 'connection', '--tenants' => true, '--no-interaction' => true])
            ->expectsOutputToContain('tenants:migrate')
            ->expectsOutputToContain('accounting:doctor --tenant=<id>')
            ->assertSuccessful();

        $this->assertCount(1, $this->tenantMigrations);
        $this->assertSame([], $this->tenantMigrations[0]['tenants'], 'every tenant');
        $this->assertSame([realpath(__DIR__.'/../../database/migrations/accounting')], $this->tenantMigrations[0]['path']);
        $this->assertTrue($this->tenantMigrations[0]['realpath']);
        $this->assertFalse($this->hasAccountingTables(), 'central migrate skipped');

        $this->artisan('accounting:install', ['--tenancy' => 'connection', '--tenants' => true, '--central' => true, '--no-interaction' => true])->assertSuccessful();
        $this->assertCount(2, $this->tenantMigrations);
        $this->assertTrue($this->hasAccountingTables(), '--central migrates the central database');
    }

    public function test_stancl_without_interaction_or_flags_only_prints_tenants_migrate(): void
    {
        $this->fakeStancl(migrate: false);

        $this->artisan('accounting:install', ['--tenancy' => 'connection', '--no-interaction' => true])
            ->expectsOutputToContain('php artisan tenants:migrate --path=')
            ->assertSuccessful();

        $this->assertSame([], $this->tenantMigrations);
    }

    public function test_stancl_interactive_asks_before_migrating_every_tenant(): void
    {
        $this->fakeStancl(migrate: false);

        $this->artisan('accounting:install', ['--industry' => 'dagang', '--entity' => 'pt', '--tier' => 'sak_ep', '--tenancy' => 'connection'])
            ->expectsConfirmation('Jalankan tenants:migrate sekarang?', 'no')
            ->assertSuccessful();
        $this->assertSame([], $this->tenantMigrations);

        $this->artisan('accounting:install', ['--industry' => 'dagang', '--entity' => 'pt', '--tier' => 'sak_ep', '--tenancy' => 'connection'])
            ->expectsConfirmation('Jalankan tenants:migrate sekarang?', 'yes')
            ->assertSuccessful();
        $this->assertCount(1, $this->tenantMigrations);
    }

    public function test_a_failing_tenants_migrate_stops_the_install(): void
    {
        $this->fakeStancl(migrate: false, exitCode: 1);

        $this->artisan('accounting:install', ['--tenancy' => 'connection', '--tenant' => 't1', '--no-interaction' => true])
            ->expectsOutputToContain('tenants:migrate gagal')
            ->assertFailed();
    }

    public function test_stancl_with_tenant_migrates_and_seeds_that_tenant(): void
    {
        $this->fakeStancl(migrate: true);

        $this->artisan('accounting:install', ['--tenancy' => 'connection', '--tenant' => 't1', '--no-interaction' => true])->assertSuccessful();

        $this->assertSame(['t1'], $this->tenantMigrations[0]['tenants']);
        $this->assertGreaterThan(0, Account::query()->count(), 'seeded in the tenant');
    }

    public function test_no_migrate_runs_no_migration(): void
    {
        $this->fakeStancl(migrate: true);

        $this->artisan('accounting:install', ['--tenancy' => 'connection', '--no-migrate' => true, '--no-interaction' => true]);

        $this->assertSame([], $this->tenantMigrations);
        $this->assertFalse($this->hasAccountingTables());
    }

    public function test_without_stancl_the_central_database_is_migrated(): void
    {
        $this->artisan('accounting:install', ['--tenancy' => 'connection', '--no-interaction' => true])->assertSuccessful();

        $this->assertTrue($this->hasAccountingTables());
        $this->assertContains(realpath(__DIR__.'/../../database/migrations/accounting'), array_map('realpath', $this->app['migrator']->paths()));
    }

    protected function withoutMigrationAutoload($app): void
    {
        $app['config']->set('accounting.migrations.autoload', false);
    }

    #[DefineEnvironment('withoutMigrationAutoload')]
    public function test_migration_autoload_can_be_switched_off(): void
    {
        $this->assertNotContains(realpath(__DIR__.'/../../database/migrations/accounting'), array_map('realpath', $this->app['migrator']->paths()));
    }
}
