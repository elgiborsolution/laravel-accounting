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
        $count = Account::count();
        $map = dirname(__DIR__, 2).'/database/seeders/data/coa/legacy-4x-map.csv';

        $this->artisan('accounting:coa:migrate', ['--map' => $map, '--dry-run' => true])->assertSuccessful();
        $this->assertSame([], \ESolution\LaravelAccounting\Models\AccountRole::pluck('role_key')->all());

        $this->artisan('accounting:coa:migrate', ['--map' => $map])->assertSuccessful();

        $this->assertSame($count, Account::count());
        $cash = Account::where('code', '1000')->first();
        $this->assertSame('cash', $cash->cash_flow_tag);
        $this->assertSame((string) $cash->id, app(AccountRoleService::class)->resolve('kas'));
        $this->assertSame([], app(AccountRoleService::class)->missingRequired());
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
}
