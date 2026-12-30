<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\AccountRole;
use ESolution\LaravelAccounting\Models\FiscalPeriod;
use ESolution\LaravelAccounting\Models\JournalEntryDetail;
use ESolution\LaravelAccounting\Models\Service;
use ESolution\LaravelAccounting\Models\TaxCode;
use ESolution\LaravelAccounting\Services\DoctorService;
use ESolution\LaravelAccounting\Services\FiscalPeriodService;
use ESolution\LaravelAccounting\Services\JournalService;
use ESolution\LaravelAccounting\Support\Coa\CoaInstaller;
use ESolution\LaravelAccounting\Support\Coa\CoaTemplate;
use ESolution\LaravelAccounting\Support\LedgerDatabaseGuards;
use ESolution\LaravelAccounting\Testing\LedgerFactory;
use ESolution\LaravelAccounting\Tests\Support\FakePermission;
use ESolution\LaravelAccounting\Tests\Support\SeedsLedger;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** accounting:doctor (5.0 G4): clean on a fresh install, and each check catches its seeded problem. */
class DoctorTest extends TestCase
{
    use RefreshDatabase;
    use SeedsLedger;

    protected function tearDown(): void
    {
        DoctorService::$permissionModel = 'ElgiborSolution\\Authentication\\Models\\Permission';

        parent::tearDown();
    }

    private function finding(string $code, bool $deep = false): array
    {
        $findings = collect(app(DoctorService::class)->run($deep))->keyBy('code');
        $this->assertTrue($findings->has($code), "Check {$code} did not run: ".$findings->keys()->implode(', '));

        return $findings[$code];
    }

    private function install(): void
    {
        LedgerFactory::install();
    }

    /** A posted sale: Dr kas, Cr pendapatan. */
    private function postSale(string $date = '2026-03-10', string $amount = '1000000')
    {
        return app(JournalService::class)->journalManual(['trx_date' => $date, 'details' => [
            ['account_id' => LedgerFactory::account('kas')->id, 'type' => 'D', 'amount' => $amount],
            ['account_id' => LedgerFactory::account('pendapatan_penjualan')->id, 'type' => 'K', 'amount' => $amount],
        ]]);
    }

    public function test_fresh_install_is_clean_and_exit_code_is_zero(): void
    {
        $this->install();
        $this->postSale();

        $findings = app(DoctorService::class)->run(true);
        $notOk = array_filter($findings, fn ($f) => $f['severity'] !== 'ok');
        $this->assertSame([], array_values($notOk));
        $this->assertCount(19, $findings); // 5.1 G5b: + subledger_control; 5.2 G7b: + closing_runs

        $this->assertSame(0, Artisan::call('accounting:doctor', ['--json' => true]));
        $json = json_decode(Artisan::output(), true);
        $this->assertTrue($json['ok']);
        $this->assertSame(0, $json['errors']);
    }

    public function test_errors_give_exit_code_one_and_json_lists_them(): void
    {
        $this->install();
        AccountRole::query()->where('role_key', 'kas')->where('scope_type', '')->delete();

        $this->assertSame(1, Artisan::call('accounting:doctor', ['--json' => true]));
        $json = json_decode(Artisan::output(), true);
        $this->assertFalse($json['ok']);
        $failed = collect($json['checks'])->firstWhere('code', 'roles_required');
        $this->assertSame('error', $failed['severity']);
        $this->assertStringContainsString('kas', $failed['message']);
        $this->assertNotEmpty($failed['hint']);

        // Warnings only: exit 0.
        LedgerFactory::install();
        config(['cache.default' => 'file']);
        $this->assertSame(0, Artisan::call('accounting:doctor'));
    }

    public function test_schema_missing_table_is_an_error_and_stops(): void
    {
        $this->install();
        Schema::drop('acc_daily_balances');

        $findings = app(DoctorService::class)->run();
        $this->assertCount(1, $findings);
        $this->assertSame('error', $findings[0]['severity']);
        $this->assertStringContainsString('acc_daily_balances', $findings[0]['message']);
    }

    public function test_tenancy_rows_stamped_in_connection_mode(): void
    {
        $this->install();
        $this->assertSame('ok', $this->finding('tenancy')['severity']);

        DB::table('acc_accounts')->limit(1)->update(['tenant_id' => 'other']);
        $this->assertSame('warning', $this->finding('tenancy')['severity']);
    }

    public function test_published_config_without_tenancy_mode_is_a_warning(): void
    {
        $this->install();
        config()->set('accounting.tenancy', ['gate' => null, 'require_gate' => false]);

        $tenancy = $this->finding('tenancy');
        $this->assertSame('warning', $tenancy['severity']);
        $this->assertStringContainsString('tenancy.mode', $tenancy['message']);
    }

    public function test_tenancy_column_mode_without_tenant_skips_tenant_checks(): void
    {
        config(['accounting.tenancy.mode' => 'column']);
        app(TenantResolver::class)->runAs('t1', fn () => $this->install());

        $findings = collect(app(DoctorService::class)->run())->keyBy('code');
        $this->assertSame('warning', $findings['tenancy']['severity']);
        $this->assertFalse($findings->has('roles_required'));

        $findings = app(TenantResolver::class)->runAs('t1', fn () => collect(app(DoctorService::class)->run())->keyBy('code'));
        $this->assertSame('ok', $findings['tenancy']['severity']);
        $this->assertSame('ok', $findings['roles_required']['severity']);

        // The command without --tenant checks every tenant with data, and fails when one of them has errors.
        app(TenantResolver::class)->runAs('t2', fn () => $this->install());
        app(TenantResolver::class)->runAs('t2', fn () => AccountRole::query()->where('role_key', 'kas')->update(['account_id' => null]));
        $this->assertSame(1, Artisan::call('accounting:doctor', ['--json' => true]));
        $json = json_decode(Artisan::output(), true);
        $this->assertSame(['t1', 't2'], array_keys($json['tenants']));
        $this->assertTrue($json['tenants']['t1']['ok']);
        $this->assertFalse($json['tenants']['t2']['ok']);
    }

    public function test_required_role_unmapped(): void
    {
        $this->install();
        AccountRole::query()->where('role_key', 'ppn_keluaran')->update(['account_id' => null]);

        $finding = $this->finding('roles_required');
        $this->assertSame('error', $finding['severity']);
        $this->assertSame(['ppn_keluaran'], $finding['details']['roles']);
    }

    public function test_mapped_account_inactive_header_or_wrong_type(): void
    {
        $this->install();
        $this->assertSame('ok', $this->finding('mapped_accounts')['severity']);

        LedgerFactory::account('piutang_usaha')->update(['status' => false]);
        $finding = $this->finding('mapped_accounts');
        $this->assertSame('error', $finding['severity']);
        $this->assertContains('inactive', array_column($finding['details'], 'problem'));

        // Optional role pointing at a liability: wrong type group.
        AccountRole::query()->where('role_key', 'kas_kecil')->update(['account_id' => LedgerFactory::account('utang_usaha')->id]);
        $this->assertContains('wrong_type', array_column($this->finding('mapped_accounts')['details'], 'problem'));
    }

    public function test_service_without_mappings(): void
    {
        $this->install();
        Service::create(['service_code' => 'APP_EMPTY', 'service_name' => 'Kosong', 'module_name' => 'APP', 'is_active' => true]);

        $finding = $this->finding('services_unmapped');
        $this->assertSame('warning', $finding['severity']);
        $this->assertSame(['APP_EMPTY'], $finding['details']['services']);
    }

    public function test_saldo_laba_must_be_equity(): void
    {
        $this->install();
        AccountRole::query()->where('role_key', 'saldo_laba')->update(['account_id' => LedgerFactory::account('kas')->id]);

        $this->assertSame('error', $this->finding('saldo_laba')['severity']);
    }

    public function test_retained_earnings_fallback_on_a_legacy_chart(): void
    {
        $this->seedLedgerAccounts();
        $this->assertSame('warning', $this->finding('retained_earnings_fallback')['severity']);

        config(['accounting.closing.retained_earnings_account' => '9999']);
        $this->assertSame('error', $this->finding('retained_earnings_fallback')['severity']);
    }

    public function test_tax_services_on_a_legacy_chart_need_install_then_role_mapping(): void
    {
        $this->seedLedgerAccounts();
        $finding = $this->finding('tax_services');
        $this->assertSame('warning', $finding['severity']);
        $this->assertContains('TAX_SALES_PPN', $finding['details']['services']);
        $this->assertStringContainsString('accounting:install', $finding['hint']);

        app(CoaInstaller::class)->installServices(CoaTemplate::make(), 'TAX_');
        $this->assertSame(0, Account::query()->whereNotNull('template_key')->count(), 'No template account on a 4.x chart.');
        $finding = $this->finding('tax_services');
        $this->assertSame('warning', $finding['severity']);
        $this->assertContains('ppn_keluaran', $finding['details']['roles']);
        $this->assertStringContainsString('accounting:coa:migrate', $finding['hint']);

        $account = Account::query()->firstOrFail();
        foreach ($finding['details']['roles'] as $role) {
            AccountRole::query()->updateOrCreate(['role_key' => $role, 'scope_type' => '', 'scope_id' => ''], ['account_id' => $account->id]);
        }
        $this->assertSame('ok', $this->finding('tax_services')['severity']);
    }

    public function test_accounts_missing_cash_flow_or_fiscal_attributes(): void
    {
        $this->install();
        DB::table('acc_accounts')->where('id', LedgerFactory::account('pendapatan_penjualan')->id)->update(['fiscal_treatment' => null, 'cash_flow_tag' => null]);

        $finding = $this->finding('account_attributes');
        $this->assertSame('warning', $finding['severity']);
        $code = LedgerFactory::account('pendapatan_penjualan')->code;
        $this->assertContains($code, $finding['details']['fiscal_treatment']);
        $this->assertContains($code, $finding['details']['cash_flow_tag']);
    }

    public function test_fiscal_period_gap(): void
    {
        $this->install();
        app(FiscalPeriodService::class)->ensureForDate('2026-01-15');
        app(FiscalPeriodService::class)->ensureForDate('2026-04-15');

        // Months without postings need no period row (release review m2).
        $this->assertSame('ok', $this->finding('fiscal_periods')['severity']);

        // A posted month whose period row is missing (import, manual deletion) is a gap.
        $this->postSale('2026-03-10');
        FiscalPeriod::query()->where('year', 2026)->where('month', 3)->delete();
        $finding = $this->finding('fiscal_periods');
        $this->assertSame('warning', $finding['severity']);
        $this->assertSame(['2026-03'], $finding['details']['missing_months']);
    }

    public function test_unbalanced_period(): void
    {
        $this->install();
        $journal = $this->postSale('2026-03-10');
        $this->assertSame('ok', $this->finding('unbalanced_periods')['severity']);

        // Only a direct database write can do this: lift the DB guards (MySQL/PG) first.
        app(LedgerDatabaseGuards::class)->uninstall();
        $line = JournalEntryDetail::query()->where('journal_entry_id', $journal->id)->first();
        DB::table('acc_journal_entry_details')->insert(['id' => (string) Str::uuid(), 'tenant_id' => '', 'journal_entry_id' => $journal->id, 'account_id' => $line->account_id, 'debit' => 5, 'credit' => 0]);

        $finding = $this->finding('unbalanced_periods');
        $this->assertSame('error', $finding['severity']);
        $this->assertSame(['2026-03'], $finding['details']['periods']);
        $this->assertSame($journal->journal_no, $finding['details']['journals'][0]['journal_no']);

        // A hard-closed month was checked when it closed: only --deep scans it again.
        FiscalPeriod::query()->where('year', 2026)->where('month', 3)->update(['is_closed' => true, 'closed_at' => now()]);
        $this->assertSame('ok', $this->finding('unbalanced_periods')['severity']);
        $this->assertSame('error', $this->finding('unbalanced_periods', true)['severity']);
    }

    public function test_daily_balance_drift(): void
    {
        $this->install();
        $this->postSale('2026-03-10');
        $this->assertSame('ok', $this->finding('balance_drift', true)['severity']);

        DB::table('acc_daily_balances')->where('account_id', LedgerFactory::account('kas')->id)->update(['debit' => 1]);
        $finding = $this->finding('balance_drift', true);
        $this->assertSame('error', $finding['severity']);
        $this->assertSame((string) LedgerFactory::account('kas')->id, $finding['details']['accounts'][0]['account_id']);

        $this->artisan('accounting:rebuild-balances')->assertSuccessful();
        $this->assertSame('ok', $this->finding('balance_drift', true)['severity']);
    }

    public function test_tax_codes_seeded_and_effective_today(): void
    {
        $this->install();
        TaxCode::query()->where('code', 'PPH23_JASA_LAIN')->update(['is_active' => false]);

        $finding = $this->finding('tax_codes');
        $this->assertSame('warning', $finding['severity']);
        $this->assertContains('PPH23_JASA_LAIN', $finding['details']['codes']);

        TaxCode::query()->delete();
        $this->assertSame('error', $this->finding('tax_codes')['severity']);
    }

    public function test_cache_store_without_tags(): void
    {
        $this->install();
        config(['cache.default' => 'file']);

        $this->assertSame('warning', $this->finding('cache_tags')['severity']);
    }

    public function test_database_guards(): void
    {
        $this->install();
        $guards = app(LedgerDatabaseGuards::class);

        if (! $guards->supported()) {
            $this->assertSame('ok', $this->finding('db_guards')['severity'], 'SQLite: model guards only, nothing to install.');

            return;
        }

        $this->assertSame('ok', $this->finding('db_guards')['severity']);
        $guards->uninstall();
        $this->assertSame('error', $this->finding('db_guards')['severity']);
        config(['accounting.integrity.database_guards' => false]);
        $this->assertSame('warning', $this->finding('db_guards')['severity']);
    }

    public function test_permissions_when_laravel_authentication_is_installed(): void
    {
        $this->install();
        Schema::create('permissions', function ($table) {
            $table->id();
            $table->string('name');
        });
        DoctorService::$permissionModel = FakePermission::class;

        $finding = $this->finding('permissions');
        $this->assertSame('warning', $finding['severity']);
        $this->assertContains('Accounting.OpeningBalances.Create', $finding['details']['missing']);

        foreach ($finding['details']['missing'] as $name) {
            FakePermission::query()->create(['name' => $name]);
        }
        $this->assertSame('ok', $this->finding('permissions')['severity']);
    }
}
