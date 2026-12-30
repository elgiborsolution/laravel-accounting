<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Database\Seeders\AccountingSeeder;
use ESolution\LaravelAccounting\Exceptions\AccountingConfigurationException;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\AccountCategory;
use ESolution\LaravelAccounting\Models\AccountRole;
use ESolution\LaravelAccounting\Models\Service;
use ESolution\LaravelAccounting\Models\ServiceAccount;
use ESolution\LaravelAccounting\Services\AccountRoleService;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;

/** AccountingSeeder (5.0 template): localisation, insert-missing idempotency, --sync, legacy guard. */
class LocalizedAccountingSeederTest extends TestCase
{
    use RefreshDatabase;

    private function install(array $options = []): array
    {
        $seeder = (new AccountingSeeder)->withOptions($options);
        $seeder->run();

        return $seeder->report;
    }

    public function test_default_language_uses_indonesian_master_data(): void
    {
        Config::set('accounting.default_language', 'id');
        $this->install();

        $this->assertSame('Aset', AccountCategory::where('category_code', '1')->value('category_name'));
        $this->assertSame('Kas Besar', Account::where('code', '110101')->value('name'));
        $this->assertSame('Penjualan Tunai', Service::where('service_code', 'SALES_CASH')->value('service_name'));
        $this->assertStringStartsWith('Penjualan Tunai - ', ServiceAccount::where('mapping_key', 'sales_cash_cash_d')->value('mapping_name'));
        $this->assertSame('Penjualan Tunai dengan PPN', Service::where('service_code', 'SALES_CASH_VAT')->value('service_name'));
        $this->assertNull(Service::where('service_code', 'MONTH_END_CLOSING')->first());
        $this->assertSame([], app(AccountRoleService::class)->missingRequired());
    }

    public function test_configured_language_uses_english_master_data(): void
    {
        Config::set('accounting.default_language', 'en');
        $this->install();

        $this->assertSame('Assets', AccountCategory::where('category_code', '1')->value('category_name'));
        $this->assertSame('Cash on Hand', Account::where('code', '110101')->value('name'));
        $this->assertSame('Cash Sales', Service::where('service_code', 'SALES_CASH')->value('service_name'));
        $this->assertSame('Cash Sales with VAT', Service::where('service_code', 'SALES_CASH_VAT')->value('service_name'));
    }

    public function test_rerun_inserts_missing_only_and_sync_resets_template_rows(): void
    {
        $first = $this->install();
        $this->assertNotEmpty($first['created']);
        $counts = [Account::count(), AccountRole::count(), ServiceAccount::count()];

        Account::where('code', '110101')->update(['name' => 'Kas Toko']);
        $petty = Account::where('code', '110102')->value('id');
        $line = ServiceAccount::where('mapping_key', 'sales_cash_cash_d')->first();
        $line->update(['account_id' => $petty]);
        Account::where('code', '6214')->delete(); // no role or mapping line points at it

        $second = $this->install();
        $this->assertSame($counts, [Account::count(), AccountRole::count(), ServiceAccount::count()]);
        $this->assertSame('Kas Toko', Account::where('code', '110101')->value('name'));
        $this->assertSame($petty, $line->fresh()->account_id);
        $this->assertSame([], $second['conflicts']);

        $this->install(['sync' => true]);
        $this->assertSame('Kas Besar', Account::where('code', '110101')->value('name'));
        $this->assertSame(Account::where('code', '110101')->value('id'), $line->fresh()->account_id);
    }

    public function test_tier_and_entity_options_change_the_chart(): void
    {
        $this->install(['industry' => 'jasa', 'entity' => 'ud', 'tier' => 'sak_emkm']);

        $this->assertNull(Account::where('code', '1209')->first()); // no deferred tax under SAK EMKM
        $this->assertNull(Account::where('code', '110401')->first()); // no merchandise inventory for jasa
        $this->assertNotNull(Account::where('template_key', 'like', '%')->first());
    }

    public function test_conflicting_code_is_reported_not_overwritten(): void
    {
        $this->install();
        $account = Account::where('code', '7105')->first();
        $account->forceFill(['template_key' => null, 'name' => 'Pendapatan Lain Toko'])->save();

        $report = $this->install(['allow_legacy' => true]);

        $this->assertSame('Pendapatan Lain Toko', $account->fresh()->name);
        $this->assertContains('7105', array_column($report['conflicts'], 'code'));
    }

    public function test_refuses_a_legacy_chart_without_allow_legacy(): void
    {
        $this->artisan('db:seed', ['--class' => 'ESolution\\LaravelAccounting\\Database\\Seeders\\AccountCategorySeeder']);
        $this->artisan('db:seed', ['--class' => 'ESolution\\LaravelAccounting\\Database\\Seeders\\AccountSeeder']);

        $this->expectException(AccountingConfigurationException::class);
        $this->install();
    }

    public function test_reports_a_required_role_it_cannot_map(): void
    {
        $this->install();
        Account::where('code', '3104')->update(['template_key' => null]);
        AccountRole::where('role_key', 'saldo_laba')->delete();

        $report = $this->install(['allow_legacy' => true]);

        $this->assertContains('saldo_laba', array_column($report['conflicts'], 'role'));
    }

    public function test_koperasi_statements_caption_the_result_sisa_hasil_usaha(): void
    {
        $this->install(['industry' => 'jasa', 'entity' => 'koperasi']);

        $pl = app(\ESolution\LaravelAccounting\Services\StatementService::class)->profitOrLoss('2026-01-01', '2026-12-31');
        $this->assertSame('Sisa Hasil Usaha Tahun Berjalan', collect($pl['rows'])->firstWhere('key', 'laba_tahun_berjalan')['label']);
    }
}
