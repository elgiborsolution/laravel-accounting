<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Services\AccountRoleService;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

/** accounting:coa:migrate on the 4.x flat seed with the shipped legacy map; accounting:coa:seed. */
class CoaMigrateTest extends TestCase
{
    use RefreshDatabase;

    private function seedLegacy(): void
    {
        foreach (['AccountCategorySeeder', 'AccountSeeder', 'ServiceSeeder', 'ServiceAccountSeeder'] as $seeder) {
            $this->artisan('db:seed', ['--class' => 'ESolution\\LaravelAccounting\\Database\\Seeders\\'.$seeder])->assertSuccessful();
        }
    }

    public function test_legacy_seed_remaps_with_shipped_map_without_renumbering(): void
    {
        $this->seedLegacy();
        $codes = Account::pluck('code', 'id')->all();
        $map = dirname(__DIR__, 2).'/database/seeders/data/coa/legacy-4x-map.csv';

        $this->artisan('accounting:coa:migrate', ['--map' => $map, '--dry-run' => true])->assertSuccessful();
        $this->assertSame([], \ESolution\LaravelAccounting\Models\AccountRole::pluck('role_key')->all());

        $this->artisan('accounting:coa:migrate', ['--map' => $map])->assertSuccessful();

        // Existing codes untouched; only the 17 template accounts the TAX_* roles need are added.
        $after = array_intersect_key(Account::pluck('code', 'id')->all(), $codes);
        ksort($codes);
        ksort($after); // PostgreSQL returns updated rows in another order
        $this->assertSame($codes, $after);
        $this->assertSame(count($codes) + 19, Account::count()); // 17 tax-role accounts + 2 FX-role accounts (5.1)
        $cash = Account::where('code', '1000')->first();
        $this->assertSame('cash', $cash->cash_flow_tag);
        $this->assertSame((string) $cash->id, app(AccountRoleService::class)->resolve('kas'));
        $this->assertSame([], app(AccountRoleService::class)->missingRequired());
    }

    public function test_relative_map_path_falls_back_to_the_package(): void
    {
        $this->seedLegacy();
        $cwd = getcwd();
        chdir(sys_get_temp_dir()); // an app's cwd, where the shipped map path does not exist
        try {
            $this->artisan('accounting:coa:migrate', ['--map' => 'database/seeders/data/coa/legacy-4x-map.csv', '--dry-run' => true])->assertSuccessful();
            $this->artisan('accounting:coa:migrate', ['--map' => 'database/seeders/data/coa/no-such-map.csv'])->assertFailed();
        } finally {
            chdir($cwd);
        }
    }

    public function test_invalid_rows_are_rejected_before_anything_is_written(): void
    {
        $this->seedLegacy();
        $file = tempnam(sys_get_temp_dir(), 'coa');
        file_put_contents($file, "account_code,template_code,roles\n1000,110101,kas\n9999,110101,\n1000,,no_such_role\n");

        $this->artisan('accounting:coa:migrate', ['--map' => $file])->assertFailed();
        $this->assertNull(app(AccountRoleService::class)->resolve('kas'));
        unlink($file);
    }

    public function test_seed_command_installs_the_selected_template_and_guards_legacy(): void
    {
        $this->artisan('accounting:coa:seed', ['--industry' => 'manufaktur', '--entity' => 'koperasi', '--tier' => 'sak_emkm'])->assertSuccessful();
        $this->assertNotNull(Account::where('template_key', 'shu_belum_dibagi')->first());
        $this->artisan('accounting:coa:seed', ['--industry' => 'nope'])->assertFailed();
    }

    public function test_legacy_seeders_classify_seed_special_cases_and_sub_accounts_inherit_contra(): void
    {
        $this->seedLegacy();

        $depreciation = Account::where('code', '1251')->first();
        $this->assertSame([true, 'credit', 'depreciation'], [$depreciation->is_contra, $depreciation->normal_balance, $depreciation->cash_flow_tag]);
        $this->assertSame(['lancar', 'vat'], [Account::where('code', '1601')->value('current_class'), Account::where('code', '1601')->value('cash_flow_tag')]);
        $this->assertSame('retained_earnings', Account::where('code', '3101')->value('cash_flow_tag'));

        $header = Account::where('code', '1502')->first();
        $header->update(['is_postable' => false]);
        $child = Account::create(['category_id' => $header->category_id, 'parent_id' => $header->id, 'code' => '150201', 'name' => 'Akumulasi Penyusutan Gedung', 'is_postable' => true, 'status' => true]);
        $this->assertSame([true, 'credit', 'depreciation'], [$child->is_contra, $child->normal_balance, $child->cash_flow_tag]);
    }

    public function test_emkm_variant_of_the_legacy_map_validates_against_the_emkm_template(): void
    {
        $this->seedLegacy();
        $dir = dirname(__DIR__, 2).'/database/seeders/data/coa/';

        $this->artisan('accounting:coa:migrate', ['--map' => $dir.'legacy-4x-map.csv', '--tier' => 'sak_emkm', '--dry-run' => true])->assertFailed();
        $this->artisan('accounting:coa:migrate', ['--map' => $dir.'legacy-4x-map-emkm.csv', '--tier' => 'sak_emkm'])->assertSuccessful();
        $this->assertSame([], app(AccountRoleService::class)->missingRequired());
    }

    public function test_migrate_reclassifies_accounts_with_postings_through_the_audited_path(): void
    {
        $this->seedLegacy();
        $cash = Account::where('code', '1000')->first();
        $cash->update(['cash_flow_tag' => 'other_current_assets']); // no postings yet: free to change
        app(\ESolution\LaravelAccounting\Services\JournalService::class)->journalManual(['trx_date' => '2026-07-10', 'details' => [
            ['account_id' => $cash->id, 'type' => 'D', 'amount' => 10],
            ['account_id' => Account::where('code', '3000')->value('id') ?? Account::where('code', '3101')->value('id'), 'type' => 'K', 'amount' => 10],
        ]]);

        // Outside coa:migrate the classification of a posted account is locked...
        try {
            $cash->fresh()->update(['cash_flow_tag' => 'receivables']);
            $this->fail('Reclassified a posted account outside coa:migrate.');
        } catch (\ESolution\LaravelAccounting\Exceptions\StructureLockedException) {
            $this->addToAssertionCount(1);
        }

        // ...coa:migrate is the explicit path, and its changes are audited.
        $this->artisan('accounting:coa:migrate', ['--map' => dirname(__DIR__, 2).'/database/seeders/data/coa/legacy-4x-map.csv'])->assertSuccessful();
        $this->assertSame('cash', $cash->fresh()->cash_flow_tag);
        $this->assertTrue(\ESolution\LaravelAccounting\Models\AuditLog::where('auditable_id', $cash->id)->where('event', 'updated')->exists());
        $this->assertTrue(\ESolution\LaravelAccounting\Models\AuditLog::where('auditable_type', (new \ESolution\LaravelAccounting\Models\AccountRole)->getMorphClass())->where('event', 'created')->exists());
    }

    public function test_name_column_renames_audited_only_when_current_name_matches(): void
    {
        $this->seedLegacy();
        $file = tempnam(sys_get_temp_dir(), 'coa');
        file_put_contents($file, "account_code,roles,name,current_name\n2001,utang_usaha,Utang Usaha Pihak Ketiga,\n3000,,Modal Saham,Modal Pemilik\n");

        $this->artisan('accounting:coa:migrate', ['--map' => $file, '--dry-run' => true])->assertSuccessful();
        $this->assertSame('Utang Usaha', Account::where('code', '2001')->value('name'));

        $this->artisan('accounting:coa:migrate', ['--map' => $file])->assertSuccessful();
        unlink($file);

        $payable = Account::where('code', '2001')->first();
        $this->assertSame(['Utang Usaha Pihak Ketiga', 'Modal'], [$payable->name, Account::where('code', '3000')->value('name')]);
        $log = \ESolution\LaravelAccounting\Models\AuditLog::where('auditable_id', $payable->id)->where('event', 'updated')->get()->first(fn ($log) => isset($log->after['name']));
        $this->assertSame(['Utang Usaha', 'Utang Usaha Pihak Ketiga'], [$log?->before['name'], $log?->after['name']]);
    }

    public function test_missing_tax_role_accounts_are_inserted_but_never_on_a_code_used_by_another_account(): void
    {
        $this->seedLegacy();
        $other = Account::create(['category_id' => Account::where('code', '2001')->value('category_id'), 'code' => '210504', 'name' => 'Utang Komisi', 'is_postable' => true, 'status' => true]);
        $map = dirname(__DIR__, 2).'/database/seeders/data/coa/legacy-4x-map.csv';

        $this->artisan('accounting:coa:migrate', ['--map' => $map, '--dry-run' => true])->expectsOutputToContain('210504')->assertSuccessful();
        $this->assertNull(Account::where('code', '210505')->first());

        $this->artisan('accounting:coa:migrate', ['--map' => $map])->assertSuccessful();

        $roles = app(AccountRoleService::class);
        $this->assertNull($roles->resolve('utang_pph21'));
        $this->assertSame('Utang Komisi', $other->fresh()->name);
        $pph23 = Account::find($roles->resolve('utang_pph23'));
        $this->assertSame(['210505', null], [$pph23?->code, $pph23?->template_key]);
    }
}
