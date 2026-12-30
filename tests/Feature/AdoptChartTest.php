<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\LaravelAccounting\Console\RolesTemplateCommand;
use ESolution\LaravelAccounting\Contracts\LegacyChartSource;
use ESolution\LaravelAccounting\Facades\Accounting;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\AccountCategory;
use ESolution\LaravelAccounting\Models\AccountRole;
use ESolution\LaravelAccounting\Models\AuditLog;
use ESolution\LaravelAccounting\Models\Service;
use ESolution\LaravelAccounting\Models\ServiceAccount;
use ESolution\LaravelAccounting\Models\TaxCode;
use ESolution\LaravelAccounting\Services\AccountRoleService;
use ESolution\LaravelAccounting\Support\Coa\LegacyTerms;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Support\Facades\File;

/** 5.2 G7c "Bring your own chart": install --chart=none, coa:import, roles:template, roles:map, doctor. */
class AdoptChartTest extends TestCase
{
    private const FIXTURES = __DIR__.'/../Fixtures/adopt';

    private array $temp = [];

    protected function tearDown(): void
    {
        File::delete(config_path('accounting.php'));
        array_map('unlink', array_filter($this->temp, 'is_file'));

        parent::tearDown();
    }

    private function csv(string $content): string
    {
        $file = tempnam(sys_get_temp_dir(), 'adopt').'.csv';
        file_put_contents($file, $content);

        return $this->temp[] = $file;
    }

    private function installNone(array $flags = []): void
    {
        $this->artisan('accounting:install', ['--chart' => 'none', '--tenancy' => 'connection', '--no-interaction' => true] + $flags)->assertSuccessful();
    }

    public function test_install_without_chart_seeds_no_template_but_tax_codes_and_service_skeleton(): void
    {
        $this->artisan('accounting:install', ['--chart' => 'none', '--tenancy' => 'connection', '--no-interaction' => true])
            ->expectsOutputToContain('Bagan akun masih kosong')
            ->expectsOutputToContain('accounting:coa:import')
            ->expectsOutputToContain('0 galat')
            ->assertSuccessful();

        $this->assertSame(0, Account::query()->count());
        $this->assertSame(0, AccountCategory::query()->count());
        $this->assertGreaterThan(0, TaxCode::query()->count());
        $this->assertNotNull(Service::query()->where('service_code', 'TAX_SALES_PPN')->first());
        $this->assertGreaterThan(0, ServiceAccount::query()->count());
        $this->assertSame(0, ServiceAccount::query()->whereNotNull('account_id')->count(), 'Lines wait for role mapping.');

        // Idempotent.
        $services = ServiceAccount::query()->count();
        $this->installNone();
        $this->assertSame($services, ServiceAccount::query()->count());

        $this->artisan('accounting:install', ['--chart' => 'nope', '--no-interaction' => true])->assertFailed();
    }

    public function test_full_flow_ends_with_a_clean_doctor_and_postable_ledger(): void
    {
        $this->installNone();

        $this->artisan('accounting:coa:import', ['source' => self::FIXTURES.'/chart.csv', '--dry-run' => true])->expectsOutputToContain('--dry-run')->assertSuccessful();
        $this->assertSame(0, Account::query()->count());

        $this->artisan('accounting:coa:import', ['source' => self::FIXTURES.'/chart.csv'])
            ->expectsOutputToContain('Dibuat 21')
            ->expectsOutputToContain('istilah lama')
            ->assertSuccessful();

        // Codes kept, legacy numbering imports cleanly (4xx = equity), headers non-postable, classification explicit.
        $this->assertSame('equity', Account::query()->where('code', '400.002')->value('account_type'));
        $this->assertFalse((bool) Account::query()->where('code', '100')->value('is_postable'));
        $depreciation = Account::query()->where('code', '150.009')->first();
        $this->assertTrue($depreciation->is_contra);
        $this->assertSame('credit', $depreciation->normal_balance);
        $this->assertSame('tidak_lancar', $depreciation->current_class, 'inherited from the header');
        $this->assertTrue(Account::query()->where('code', '500.002')->first()->is_contra);
        $this->assertTrue(Account::query()->where('code', '100.003')->first()->is_monetary);
        $this->assertSame('11', AccountCategory::query()->find(Account::query()->where('code', '100')->value('category_id'))->category_code);
        $this->assertSame('HUTANG USAHA', Account::query()->where('code', '200.001')->value('name'), 'never renamed without --rename-legacy-terms');
        $this->assertNull(Account::query()->whereNotNull('template_key')->first());
        $this->assertGreaterThan(0, AuditLog::query()->where('event', 'created')->count());

        // Required roles still unmapped: an error now that the chart exists.
        $this->artisan('accounting:doctor')->expectsOutputToContain('kas')->assertFailed();

        $template = $this->temp[] = sys_get_temp_dir().'/roles-'.uniqid().'.csv';
        $this->artisan('accounting:roles:template', ['--output' => $template])->assertSuccessful();
        $rows = array_map('str_getcsv', file($template, FILE_IGNORE_NEW_LINES));
        $this->assertSame(['role_key', 'account_code', 'entity', 'branch', 'expected_type', 'required', 'description_id', 'description_en'], $rows[0]);
        $kas = collect($rows)->firstWhere(0, 'kas');
        $this->assertSame(['kas', '', '', '', 'asset', '1', 'Kas', 'Cash'], $kas);

        $this->artisan('accounting:roles:map', ['csv' => self::FIXTURES.'/roles.csv', '--dry-run' => true])->assertSuccessful();
        $this->assertNull(app(AccountRoleService::class)->resolve('kas'));
        $this->artisan('accounting:roles:map', ['csv' => self::FIXTURES.'/roles.csv'])->expectsOutputToContain('Peran dipetakan: 10')->assertSuccessful();
        $this->assertSame([], app(AccountRoleService::class)->missingRequired());
        // Service lines of the mapped roles now point at the app's accounts.
        $kasId = (string) Account::query()->where('code', '100.001')->value('id');
        $this->assertGreaterThan(0, ServiceAccount::query()->where('role_key', 'kas')->where('account_id', $kasId)->count());

        $this->artisan('accounting:doctor')->expectsOutputToContain('0 galat')->assertSuccessful();

        $roles = Accounting::roles();
        Accounting::journal()->journalManual(['trx_date' => now()->toDateString(), 'details' => [
            ['account_id' => $roles->resolveOrFail('kas'), 'type' => 'D', 'amount' => '150000', 'description' => 'x'],
            ['account_id' => $roles->resolveOrFail('pendapatan_penjualan'), 'type' => 'K', 'amount' => '150000', 'description' => 'x'],
        ]]);
        $this->artisan('accounting:doctor')->expectsOutputToContain('0 galat')->assertSuccessful();
    }

    public function test_validation_reports_every_problem_and_writes_nothing(): void
    {
        $this->installNone();
        $file = $this->csv(<<<'CSV'
code,name,account_type,parent_code,normal_balance,active
1,Aset,aset,,,
1,Aset lagi,aset,,,
2,Kas,harta,1,,
3,Utang Bank,liabilitas,1,,
4,Piutang,aset,9,,
5,A,aset,6,,
6,B,aset,5,,
7,,aset,,,
8,Kas Kecil,aset,1,sideways,
10,Bank,aset,1,,mungkin
CSV);

        $this->artisan('accounting:coa:import', ['source' => $file])
            ->expectsOutputToContain('kode 1 ganda')
            ->expectsOutputToContain('jenis akun "harta" tidak dikenal')
            ->expectsOutputToContain('tidak sejalan dengan akun induk 1')
            ->expectsOutputToContain('akun induk 9 tidak ada')
            ->expectsOutputToContain('hierarki akun melingkar')
            ->expectsOutputToContain('nama akun wajib diisi')
            ->expectsOutputToContain('saldo normal "sideways"')
            ->expectsOutputToContain('active bernilai "mungkin"')
            ->expectsOutputToContain('tidak ada yang ditulis')
            ->assertFailed();

        $this->assertSame(0, Account::query()->count());
        $this->assertSame(0, AccountCategory::query()->count());

        $this->artisan('accounting:coa:import', ['source' => $this->csv("code,name\n1,Aset\n")])->expectsOutputToContain('account_type')->assertFailed();
        $this->artisan('accounting:coa:import', ['source' => 'No\\Such\\Source'])->assertFailed();
    }

    public function test_re_running_is_idempotent_and_update_is_explicit(): void
    {
        $this->installNone();
        $chart = self::FIXTURES.'/chart.csv';
        $this->artisan('accounting:coa:import', ['source' => $chart])->assertSuccessful();
        $accounts = Account::query()->count();
        $audits = AuditLog::query()->count();

        $this->artisan('accounting:coa:import', ['source' => $chart])->expectsOutputToContain('tidak berubah 21')->assertSuccessful();
        $this->artisan('accounting:coa:import', ['source' => $chart, '--update' => true])->expectsOutputToContain('diperbarui 0')->assertSuccessful();
        $this->assertSame($accounts, Account::query()->count());
        $this->assertSame($audits, AuditLog::query()->count(), 'An unchanged re-run writes nothing, not even audit rows.');

        // Without --update an existing code is kept; with it the new name is written (audited).
        $renamed = $this->csv("code,name,account_type,parent_code\n100.002,Bank Mandiri,aset,100\n");
        $this->artisan('accounting:coa:import', ['source' => $renamed])->assertSuccessful();
        $this->assertSame('Bank BCA', Account::query()->where('code', '100.002')->value('name'));
        $this->artisan('accounting:coa:import', ['source' => $renamed, '--update' => true])->expectsOutputToContain('diperbarui 1')->assertSuccessful();
        $this->assertSame('Bank Mandiri', Account::query()->where('code', '100.002')->value('name'));
        $this->assertSame($audits + 1, AuditLog::query()->count());
    }

    public function test_accounts_with_postings_keep_their_structure(): void
    {
        $this->installNone();
        $this->artisan('accounting:coa:import', ['source' => self::FIXTURES.'/chart.csv'])->assertSuccessful();
        $this->artisan('accounting:roles:map', ['csv' => self::FIXTURES.'/roles.csv'])->assertSuccessful();
        $kas = Account::query()->where('code', '100.001')->first();
        Accounting::journal()->journalManual(['trx_date' => now()->toDateString(), 'details' => [
            ['account_id' => (string) $kas->id, 'type' => 'D', 'amount' => '1000', 'description' => 'x'],
            ['account_id' => (string) Account::query()->where('code', '400.001')->value('id'), 'type' => 'K', 'amount' => '1000', 'description' => 'x'],
        ]]);

        // Kas: moved under another parent with another cash-flow tag and a new name.
        $file = $this->csv("code,name,account_type,parent_code,cash_flow_tag\n100.001,Kas Besar,aset,150,other_current_assets\n");
        $this->artisan('accounting:coa:import', ['source' => $file, '--update' => true])
            ->expectsOutputToContain('Akun 100.001 sudah punya transaksi')
            ->assertSuccessful();

        $kas->refresh();
        $this->assertSame('Kas Besar', $kas->name, 'Non-structural fields are still updated.');
        $this->assertSame((string) Account::query()->where('code', '100')->value('id'), (string) $kas->parent_id);
        $this->assertSame('cash', $kas->cash_flow_tag);

        // A posted account can never become a header.
        $child = $this->csv("code,name,account_type,parent_code\n100.001.1,Kas Toko,aset,100.001\n");
        $this->artisan('accounting:coa:import', ['source' => $child])->expectsOutputToContain('tidak boleh menjadi akun induk')->assertFailed();
        $this->assertNull(Account::query()->where('code', '100.001.1')->first());
    }

    public function test_roles_map_checks_class_compatibility_and_scopes(): void
    {
        $this->installNone();
        $this->artisan('accounting:coa:import', ['source' => self::FIXTURES.'/chart.csv'])->assertSuccessful();

        $file = $this->csv("role_key,account_code,entity,branch\nkas,200.001,,\nbank,100,,\npiutang_usaha,100.003,PT1,CB1\nno_role,100.001,,\nppn_masukan,999,,\nkas,100.001,,\n");
        $this->artisan('accounting:roles:map', ['csv' => $file])
            ->expectsOutputToContain('peran ini memerlukan kelas asset')
            ->expectsOutputToContain('akun induk (header)')
            ->expectsOutputToContain('tidak keduanya')
            ->expectsOutputToContain('peran no_role tidak dikenal')
            ->expectsOutputToContain('akun 999 tidak ada')
            ->assertFailed();
        $this->assertSame(0, AccountRole::query()->count(), 'Fail closed: the valid row is not applied either.');

        $scoped = $this->csv("role_key,account_code,entity,branch\nkas,100.001,,\nkas,100.002,,CB1\n");
        $this->artisan('accounting:roles:map', ['csv' => $scoped])->expectsOutputToContain('Peran wajib yang belum dipetakan')->assertSuccessful();
        $roles = app(AccountRoleService::class);
        $this->assertSame((string) Account::query()->where('code', '100.001')->value('id'), $roles->resolve('kas'));
        $this->assertSame((string) Account::query()->where('code', '100.002')->value('id'), $roles->resolve('kas', ['branch_id' => 'CB1']));
    }

    public function test_roles_template_round_trips_codes_escaped_against_formula_injection(): void
    {
        $this->installNone();
        $this->artisan('accounting:coa:import', ['source' => self::FIXTURES.'/chart.csv'])->assertSuccessful();
        $this->artisan('accounting:coa:import', ['source' => $this->csv("code,name,account_type,parent_code\n-1100,Kas Minus,aset,100\n")])->assertSuccessful();
        $this->artisan('accounting:roles:map', ['csv' => $this->csv("role_key,account_code,entity,branch\nkas,-1100,,\n")])->assertSuccessful();

        $template = $this->temp[] = sys_get_temp_dir().'/roles-'.uniqid().'.csv';
        $this->artisan('accounting:roles:template', ['--output' => $template])->assertSuccessful();
        $this->assertStringContainsString("kas,'-1100,", (string) file_get_contents($template));

        AccountRole::query()->delete();
        $this->artisan('accounting:roles:map', ['csv' => $template])->assertSuccessful();
        $this->assertSame((string) Account::query()->where('code', '-1100')->value('id'), app(AccountRoleService::class)->resolve('kas'));
    }

    public function test_legacy_terms_are_suggested_and_renamed_only_on_request(): void
    {
        $this->assertSame('UTANG USAHA', LegacyTerms::suggest('HUTANG USAHA'));
        $this->assertSame('Saldo Laba', LegacyTerms::suggest('Laba Ditahan'));
        $this->assertSame('Beban Dibayar di Muka', LegacyTerms::suggest('Beban Dibayar Dimuka'));
        $this->assertSame('Beban Pokok Penjualan', LegacyTerms::suggest('Harga Pokok Penjualan'));
        $this->assertSame('Aset Tetap', LegacyTerms::suggest('Aktiva Tetap'));
        $this->assertNull(LegacyTerms::suggest('Utang Usaha'));
        $this->assertNull(LegacyTerms::suggest('Penghutangan'), 'whole words only');

        $this->installNone();
        $this->artisan('accounting:coa:import', ['source' => self::FIXTURES.'/chart.csv', '--suggest-names' => true, '--dry-run' => true])
            ->expectsOutputToContain('UTANG USAHA')
            ->expectsOutputToContain('Saldo Laba')
            ->assertSuccessful();
        $this->artisan('accounting:coa:import', ['source' => self::FIXTURES.'/chart.csv', '--rename-legacy-terms' => true])->assertSuccessful();
        $this->assertSame('UTANG USAHA', Account::query()->where('code', '200.001')->value('name'));
        $this->assertSame('Beban Pokok Penjualan', Account::query()->where('code', '600')->value('name'));
    }

    public function test_a_legacy_chart_source_class_can_feed_the_import(): void
    {
        $this->installNone();
        $this->app->bind(ArrayChartSource::class, fn () => new ArrayChartSource([
            ['code' => '1-000', 'name' => 'Aset', 'account_type' => 'asset', 'parent_code' => null, 'current_class' => 'lancar'],
            ['code' => '1-100', 'name' => 'Kas', 'account_type' => 'asset', 'parent_code' => '1-000', 'cash_flow_tag' => 'cash', 'active' => true],
        ]));

        $this->artisan('accounting:coa:import', ['source' => ArrayChartSource::class])->assertSuccessful();
        $this->assertTrue((bool) Account::query()->where('code', '1-100')->value('is_postable'));
    }

    public function test_column_tenancy_imports_per_tenant(): void
    {
        $flags = ['--chart' => 'none', '--tenancy' => 'column', '--no-interaction' => true];
        $this->artisan('accounting:install', $flags + ['--tenant' => 'toko-a'])->assertSuccessful();
        $this->artisan('accounting:install', $flags + ['--tenant' => 'toko-b'])->assertSuccessful();

        foreach (['toko-a', 'toko-b'] as $tenant) {
            $this->artisan('accounting:coa:import', ['source' => self::FIXTURES.'/chart.csv', '--tenant' => $tenant])->assertSuccessful();
            $this->artisan('accounting:roles:map', ['csv' => self::FIXTURES.'/roles.csv', '--tenant' => $tenant])->assertSuccessful();
            $this->artisan('accounting:doctor', ['--tenant' => $tenant])->expectsOutputToContain('0 galat')->assertSuccessful();
        }
        $this->artisan('accounting:coa:import', ['source' => self::FIXTURES.'/chart.csv', '--tenant' => 'toko-a'])->expectsOutputToContain('tidak berubah 21')->assertSuccessful();

        $resolver = app(TenantResolver::class);
        $this->assertSame(21, $resolver->runAs('toko-a', fn () => Account::query()->count()));
        $this->assertSame(21, $resolver->runAs('toko-b', fn () => Account::query()->count()));
        $this->assertNotSame(
            $resolver->runAs('toko-a', fn () => app(AccountRoleService::class)->resolve('kas')),
            $resolver->runAs('toko-b', fn () => app(AccountRoleService::class)->resolve('kas')),
        );
    }

    private function postJournal(string $debitCode, string $creditCode, string $amount = '1000'): void
    {
        Accounting::journal()->journalManual(['trx_date' => now()->toDateString(), 'details' => [
            ['account_id' => (string) Account::query()->where('code', $debitCode)->value('id'), 'type' => 'D', 'amount' => $amount, 'description' => 'x'],
            ['account_id' => (string) Account::query()->where('code', $creditCode)->value('id'), 'type' => 'K', 'amount' => $amount, 'description' => 'x'],
        ]]);
    }

    public function test_reparenting_a_posted_only_child_is_locked_and_the_rest_applies(): void
    {
        $this->installNone();
        $this->artisan('accounting:coa:import', ['source' => $this->csv(<<<'CSV'
code,name,account_type,parent_code,current_class,cash_flow_tag
160,Investasi,aset,,tidak_lancar,
160.001,Deposito,aset,160,,
170,Aset Lain,aset,,tidak_lancar,
300,Ekuitas,ekuitas,,,
300.001,Modal,ekuitas,300,,
CSV)])->assertSuccessful();
        $this->postJournal('160.001', '300.001');

        // 160.001 is 160's only child: moving it would turn 160 postable while it still has a child.
        $this->artisan('accounting:coa:import', ['source' => $this->csv(<<<'CSV'
code,name,account_type,parent_code
160.001,Deposito Berjangka,aset,170
170.001,Uang Jaminan,aset,170
CSV), '--update' => true])
            ->expectsOutputToContain('Akun 160.001 sudah punya transaksi: parent_id')
            ->assertSuccessful();

        $deposit = Account::query()->where('code', '160.001')->first();
        $this->assertSame('Deposito Berjangka', $deposit->name);
        $this->assertSame((string) Account::query()->where('code', '160')->value('id'), (string) $deposit->parent_id);
        $this->assertFalse((bool) Account::query()->where('code', '160')->value('is_postable'));
        $this->assertNotNull(Account::query()->where('code', '170.001')->first());
        $this->assertFalse((bool) Account::query()->where('code', '170')->value('is_postable'));
    }

    public function test_posted_account_with_an_empty_structural_value_only_takes_its_category_default(): void
    {
        $this->installNone();
        // Root asset category "1" has no cash-flow default, so this account keeps cash_flow_tag empty (like a 4.x one).
        $this->artisan('accounting:coa:import', ['source' => $this->csv("code,name,account_type\n190,Aset Lain-lain,aset\n300,Modal,ekuitas\n")])->assertSuccessful();
        $this->assertNull(Account::query()->where('code', '190')->value('cash_flow_tag'));
        $this->postJournal('190', '300');

        $this->artisan('accounting:coa:import', ['source' => $this->csv("code,name,account_type,cash_flow_tag\n190,Aset Lain,aset,cash\n"), '--update' => true])
            ->expectsOutputToContain('Akun 190 sudah punya transaksi: cash_flow_tag')
            ->assertSuccessful();
        $account = Account::query()->where('code', '190')->first();
        $this->assertSame('Aset Lain', $account->name);
        $this->assertNull($account->cash_flow_tag);
    }

    public function test_insert_mode_promotes_an_unposted_leaf_to_header(): void
    {
        $this->installNone();
        $this->artisan('accounting:coa:import', ['source' => $this->csv("code,name,account_type,current_class,cash_flow_tag\n110,Kas,aset,lancar,cash\n")])->assertSuccessful();
        $this->artisan('accounting:coa:import', ['source' => $this->csv("code,name,account_type,parent_code\n110.01,Kas Toko,aset,110\n")])
            ->expectsOutputToContain('Dibuat 1, diperbarui 1')
            ->assertSuccessful();
        $this->assertFalse((bool) Account::query()->where('code', '110')->value('is_postable'));
        $this->assertTrue((bool) Account::query()->where('code', '110.01')->value('is_postable'));
    }

    public function test_semicolon_separated_csv_is_detected(): void
    {
        $this->installNone();
        $chart = $this->csv(str_replace(',', ';', (string) file_get_contents(self::FIXTURES.'/chart.csv')));
        $this->artisan('accounting:coa:import', ['source' => $chart])->expectsOutputToContain('Dibuat 21')->assertSuccessful();
        $roles = $this->csv(str_replace(',', ';', (string) file_get_contents(self::FIXTURES.'/roles.csv')));
        $this->artisan('accounting:roles:map', ['csv' => $roles])->expectsOutputToContain('Peran dipetakan: 10')->assertSuccessful();
    }

    public function test_the_adoption_doc_sample_imports(): void
    {
        $doc = (string) file_get_contents(__DIR__.'/../../docs/adoption.md');
        $section = substr($doc, (int) strpos($doc, '## 1a.'));
        $this->assertSame(1, preg_match('/```csv\n(.*?)```/s', $section, $m));

        $this->installNone();
        $this->artisan('accounting:coa:import', ['source' => $this->csv($m[1])])->assertSuccessful();
        $this->assertTrue(Account::query()->where('code', '150.009')->first()->is_contra);
        $this->assertSame('equity', Account::query()->where('code', '400.002')->value('account_type'));
    }

    public function test_source_rows_keyed_by_code_and_csv_cells_are_safe(): void
    {
        $this->installNone();
        $this->app->bind(ArrayChartSource::class, fn () => new ArrayChartSource([
            'A1' => ['code' => 'A1', 'name' => 'Aset', 'account_type' => 'aset'],
            'A2' => ['code' => 'A2', 'name' => 'Kas', 'account_type' => 'aset', 'parent_code' => 'A1', 'cash_flow_tag' => 'cash'],
        ]));
        $this->artisan('accounting:coa:import', ['source' => ArrayChartSource::class])->assertSuccessful();

        $this->assertSame("'=HYPERLINK(1)", RolesTemplateCommand::cell('=HYPERLINK(1)'));
        $this->assertSame("'@SUM(A1)", RolesTemplateCommand::cell('@SUM(A1)'));
        $this->assertSame("'-1+2", RolesTemplateCommand::cell('-1+2'));
        $this->assertSame('Kas', RolesTemplateCommand::cell('Kas'));
        $this->assertSame('', RolesTemplateCommand::cell(''));
    }
}

class ArrayChartSource implements LegacyChartSource
{
    public function __construct(private array $rows) {}

    public function accounts(): iterable
    {
        yield from $this->rows; // keeps string keys, like an app generator keyed by code
    }
}
