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
use Illuminate\Support\Facades\File;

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
}
