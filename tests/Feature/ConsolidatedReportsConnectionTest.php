<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Database\Seeders\AccountingSeeder;
use ESolution\LaravelAccounting\Services\ConsolidatedStatementService;
use ESolution\LaravelAccounting\Services\ProfitLossSummaryService;
use ESolution\LaravelAccounting\Tests\Support\ConsolidatedLedger;
use ESolution\LaravelAccounting\Tests\Support\FakeTenancy;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Support\Facades\DB;

/** Combined reports in connection tenancy: 3 tenant databases (SQLite files) switched by tenancy() (5.2 G7a). */
class ConsolidatedReportsConnectionTest extends TestCase
{
    private const TENANTS = ['outlet-1' => 1, 'outlet-2' => 2, 'outlet-3' => 3];

    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        FakeTenancy::$instance = new SwitchingTenancy;
        config(['accounting.consolidation.tenants' => '*']);

        foreach (self::TENANTS as $tenant => $n) {
            $this->registerTenant($tenant);
            $this->files[] = $file = tempnam(sys_get_temp_dir(), 'acc-g7a-');
            config(["database.connections.tenant_{$tenant}" => ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => true]]);
            $this->migrateAccounting("tenant_{$tenant}");

            DB::setDefaultConnection("tenant_{$tenant}");
            (new AccountingSeeder)->withOptions(['industry' => 'dagang', 'entity' => 'pt', 'tier' => 'sak_ep', 'locale' => 'id'])->run();
            ConsolidatedLedger::book($n, '110101');
            DB::setDefaultConnection('testbench');
        }
    }

    protected function tearDown(): void
    {
        foreach (array_keys(self::TENANTS) as $tenant) {
            DB::purge("tenant_{$tenant}");
        }
        array_map('unlink', $this->files);

        parent::tearDown();
    }

    public function test_statements_combine_tenant_databases_and_restore_the_central_connection(): void
    {
        $service = app(ConsolidatedStatementService::class);

        $pl = $service->profitOrLoss(array_keys(self::TENANTS), '2026-01-01', '2026-01-31');
        $this->assertTrue($pl['complete']);
        $this->assertSame('3000.00', $pl['totals']['total_pendapatan']['current']);
        $this->assertSame('200.00', $pl['tenant_totals']['outlet-2']['laba_tahun_berjalan']['current']);

        $tb = $service->trialBalance(array_keys(self::TENANTS), '2026-01-01', '2026-01-31');
        $this->assertTrue($tb['checks']['is_balanced']);
        $this->assertSame('10200.00', collect($tb['rows'])->firstWhere('code', '110101')['closing_debit']);

        $this->assertSame('testbench', DB::getDefaultConnection());
        $this->assertFalse(tenancy()->initialized);
    }

    public function test_unknown_tenant_fails_alone_and_http_lists_stancl_tenants(): void
    {
        $summary = app(ProfitLossSummaryService::class)->summary(['outlet-1', 'missing', 'outlet-3'], '2026-01-01', '2026-01-31');
        $this->assertSame(['succeeded', 'failed', 'succeeded'], array_column($summary['tenants'], 'status'));
        $this->assertSame('400.00', $summary['total']['current']['laba_bersih']);

        $this->getJson('/api/accounting/consolidated/tenants')->assertOk()->assertJsonPath('data.tenants', array_keys(self::TENANTS));
        $this->getJson('/api/accounting/consolidated/financial-position?as_of=2026-01-31')
            ->assertOk()->assertJsonPath('data.totals.total_aset.current', '10200.00')->assertJsonPath('data.checks.is_balanced.current', true);
    }
}

/** tenancy() stand-in that switches the default connection like stancl's DatabaseTenancyBootstrapper. */
class SwitchingTenancy extends FakeTenancy
{
    public function initialize(object $tenant): void
    {
        parent::initialize($tenant);
        DB::setDefaultConnection('tenant_'.$tenant->getKey());
    }

    public function end(): void
    {
        parent::end();
        DB::setDefaultConnection('testbench');
    }
}
