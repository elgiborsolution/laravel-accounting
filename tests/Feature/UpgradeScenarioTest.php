<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\AccountCategory;
use ESolution\LaravelAccounting\Models\AuditLog;
use ESolution\LaravelAccounting\Models\Service;
use ESolution\LaravelAccounting\Models\ServiceAccount;
use ESolution\LaravelAccounting\Services\AccountRoleService;
use ESolution\LaravelAccounting\Services\DoctorService;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * The documented 4.x -> 5.0 upgrade on a real 4.x database (tests/Fixtures/legacy-4x/legacy.sqlite: 4.x seed,
 * a year of postings incl. a reversal and a mapped sale, 2025 closed): migrate -> coa:migrate with the shipped map
 * -> accounting:install. The fixture is copied to a temp file and never modified.
 */
class UpgradeScenarioTest extends TestCase
{
    private string $db;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        if (self::databaseDriver() !== 'sqlite') {
            return;
        }
        $this->db = tempnam(sys_get_temp_dir(), 'acc4x');
        copy(__DIR__.'/../Fixtures/legacy-4x/legacy.sqlite', $this->db);
        $app['config']->set('database.connections.testbench.database', $this->db);
        // The fixture's tables are unprefixed: this scenario ignores ACCOUNTING_TEST_PREFIX.
        $app['config']->set('database.connections.testbench.prefix', '');
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (self::databaseDriver() !== 'sqlite') {
            $this->markTestSkipped('The 4.x fixture is a SQLite database.');
        }
    }

    protected function tearDown(): void
    {
        File::delete(config_path('accounting.php'));
        parent::tearDown();
        if (isset($this->db)) {
            @unlink($this->db);
        }
    }

    private function balances(): array
    {
        return DB::table('acc_journal_entry_details as d')->join('acc_accounts as a', 'a.id', '=', 'd.account_id')
            ->groupBy('a.code')->selectRaw('a.code, sum(d.debit) - sum(d.credit) as b')->pluck('b', 'code')
            ->map(fn ($v) => number_format((float) $v, 2, '.', ''))->all();
    }

    private function rows(string $table): array
    {
        return DB::table($table)->orderBy('id')->get()->map(fn ($row) => array_map(fn ($v) => (string) $v, (array) $row))->keyBy('id')->all();
    }

    public function test_documented_upgrade_keeps_history_and_ends_with_a_clean_doctor(): void
    {
        $map = dirname(__DIR__, 2).'/database/seeders/data/coa/legacy-4x-map.csv';
        $balances = $this->balances();
        [$journals, $details] = [$this->rows('acc_journal_entries'), $this->rows('acc_journal_entry_details')];
        $this->assertNotEmpty($balances);

        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $this->assertSame($balances, $this->balances(), 'balances after migrate');
        $accounts = Account::count();

        $this->artisan('accounting:coa:migrate', ['--map' => $map, '--dry-run' => true])->assertSuccessful();
        $this->assertSame([$accounts, 'Hutang Usaha', 0], [Account::count(), Account::where('code', '2001')->value('name'), DB::table('acc_account_roles')->count()], 'dry run writes nothing');

        $this->artisan('accounting:coa:migrate', ['--map' => $map])->assertSuccessful();
        $this->artisan('accounting:install', ['--no-interaction' => true])->assertSuccessful();

        // History: balances and every legacy column of every legacy journal row unchanged, except the 5.0 backfill
        // that marks 4.x reversed originals (status still posted) as reversed.
        $this->assertSame($balances, $this->balances(), 'balances after install');
        $reversed = array_filter(array_column($journals, 'reversal_of_id'));
        $journals = array_map(fn ($row) => in_array($row['id'], $reversed, true) ? array_replace($row, ['status' => 'reversed']) : $row, $journals);
        foreach ([[$journals, 'acc_journal_entries'], [$details, 'acc_journal_entry_details']] as [$before, $table]) {
            $now = $this->rows($table);
            foreach ($before as $id => $row) {
                $this->assertSame($row, array_intersect_key($now[$id], $row), "{$table} {$id}");
            }
        }

        // 4.x names that 5.0 bans are renamed (audited); untouched names stay.
        $names = Account::pluck('name', 'code');
        $this->assertSame(['Utang Usaha', 'Saldo Laba', 'Beban Pokok Penjualan', 'Modal Disetor', 'Pajak Dibayar di Muka', 'Kas'], [$names['2001'], $names['3101'], $names['5001'], $names['3000'], $names['1060'], $names['1000']]);
        // Decision 3: no banned term left in any account or category name after the documented procedure.
        $banned = '/Hutang|Kewajiban|Harga Pokok|Laba Ditahan|Aktiva|Modal Pemilik|Dimuka/iu';
        $this->assertSame([], $names->filter(fn ($name) => preg_match($banned, $name))->all());
        $categories = AccountCategory::pluck('category_name', 'category_code');
        $this->assertSame([], $categories->filter(fn ($name) => preg_match($banned, $name))->all());
        $this->assertSame(['Liabilitas', 'Liabilitas Lancar', 'Beban Pokok Penjualan', 'Beban Dibayar di Muka'], [$categories['LIABILITY'], $categories['CURRENT_LIABILITY'], $categories['COST_OF_GOODS_SOLD'], $categories['PREPAID_EXPENSE']]);
        $renamed = AuditLog::where('auditable_id', AccountCategory::where('category_code', 'LIABILITY')->value('id'))->where('event', 'updated')->get()->first(fn ($log) => isset($log->after['category_name']));
        $this->assertSame(['Kewajiban', 'Liabilitas'], [$renamed?->before['category_name'], $renamed?->after['category_name']]);
        $rename = AuditLog::where('auditable_id', Account::where('code', '3101')->value('id'))->where('event', 'updated')->get()->first(fn ($log) => isset($log->after['name']));
        $this->assertSame(['Laba Ditahan', 'Saldo Laba'], [$rename?->before['name'], $rename?->after['name']]);

        // Tax roles: missing template accounts inserted without template_key (chart stays 4.x) and mapped.
        $pph21 = Account::find(app(AccountRoleService::class)->resolve('utang_pph21'));
        $this->assertSame(['210504', null, 'liability'], [$pph21?->code, $pph21?->template_key, $pph21?->account_type]);
        $this->assertSame($accounts + 19, Account::count()); // 17 tax-role + 2 FX-role accounts (5.1)

        // STOCK_TRANSFER (no lines in 4.x) gets the template lines on the mapped inventory account.
        $inventory = Account::where('code', '1201')->value('id');
        $this->assertSame([$inventory, $inventory], ServiceAccount::where('service_id', Service::where('service_code', 'STOCK_TRANSFER')->value('id'))->orderBy('position')->pluck('account_id')->all());

        // Doctor (deep): no errors and no warnings.
        $findings = array_values(array_filter(app(DoctorService::class)->run(true), fn ($f) => $f['severity'] !== 'ok'));
        $this->assertSame([], $findings, json_encode($findings));

        // Re-running the map is a no-op for accounts.
        $this->artisan('accounting:coa:migrate', ['--map' => $map])->assertSuccessful();
        $this->assertSame($accounts + 19, Account::count()); // 17 tax-role + 2 FX-role accounts (5.1)
    }

    /** 5.1.2 -> 5.2: only the two 5.2 migrations run on a 5.1.2 schema, keep the ledger, and re-running them is a no-op. */
    public function test_upgrade_from_5_1_2_applies_the_5_2_migrations_idempotently(): void
    {
        $new = ['2027_01_02_700001_create_acc_closing_run_tables', '2027_01_02_700002_create_acc_period_reopen_histories_table'];
        $tables = ['acc_closing_runs', 'acc_closing_run_items', 'acc_period_reopen_histories'];
        // 5.1.2 = every shipped migration but the 5.2 ones (dependency migrations, e.g. elgibor/support, unchanged).
        $dir = realpath(dirname(__DIR__, 2).'/database/migrations/accounting');
        $others = array_values(array_filter(app('migrator')->paths(), fn ($path) => realpath($path) !== $dir));
        $old = sys_get_temp_dir().'/acc512-'.uniqid();
        File::ensureDirectoryExists($old);
        foreach (File::files($dir) as $file) {
            if (! in_array($file->getBasename('.php'), $new, true)) {
                File::copy($file->getPathname(), $old.'/'.$file->getFilename());
            }
        }
        try {
            $this->artisan('migrate', ['--force' => true, '--path' => [$old, ...$others], '--realpath' => true])->assertSuccessful();
        } finally {
            File::deleteDirectory($old);
        }
        $this->assertSame([false, false, false], array_map(fn ($t) => DB::getSchemaBuilder()->hasTable($t), $tables));
        $balances = $this->balances();
        $ran = DB::table('migrations')->count();

        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $this->assertSame([true, true, true], array_map(fn ($t) => DB::getSchemaBuilder()->hasTable($t), $tables));
        $this->assertSame($new, DB::table('migrations')->orderBy('id')->pluck('migration')->slice($ran)->values()->all());
        $this->assertSame($balances, $this->balances());

        // Re-run with the tables already there (e.g. migrations table restored from an older backup): no error.
        DB::table('migrations')->whereIn('migration', $new)->delete();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $this->assertSame($ran + 2, DB::table('migrations')->count());
        $this->artisan('migrate', ['--force' => true])->expectsOutputToContain('Nothing to migrate')->assertSuccessful();
    }
}
