<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\LaravelAccounting\Database\Seeders\AccountingSeeder;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Services\ConsolidatedStatementService;
use ESolution\LaravelAccounting\Services\ProfitLossSummaryService;
use ESolution\LaravelAccounting\Tests\Support\ConsolidatedLedger;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;

/** Combined reports in column tenancy: 3 tenants with the same ledger scaled x1, x2, x3 (5.2 G7a). */
class ConsolidatedReportsTest extends TestCase
{
    use RefreshDatabase;

    private const TENANTS = ['toko-a' => 1, 'toko-b' => 2, 'toko-c' => 3];

    protected function setUp(): void
    {
        parent::setUp();

        config(['accounting.tenancy.mode' => 'column', 'accounting.consolidation.tenants' => '*']);

        foreach (self::TENANTS as $tenant => $n) {
            app(TenantResolver::class)->runAs($tenant, function () use ($tenant, $n) {
                (new AccountingSeeder)->withOptions(['industry' => 'dagang', 'entity' => 'pt', 'tier' => 'sak_ep', 'locale' => 'id'])->run();
                if ($tenant === 'toko-c') {
                    // Same role (kas), different code: merges only with group_by=role.
                    Account::query()->where('code', '110101')->firstOrFail()->update(['code' => 'K-001']);
                }
                ConsolidatedLedger::book($n, $tenant === 'toko-c' ? 'K-001' : '110101');
            });
        }
    }

    public function test_profit_or_loss_adds_up_tenants_with_per_tenant_columns(): void
    {
        $report = app(ConsolidatedStatementService::class)->profitOrLoss(array_keys(self::TENANTS), '2026-01-01', '2026-01-31');

        $this->assertSame('Laporan Laba Rugi dan Penghasilan Komprehensif Lain Gabungan', $report['title']);
        $this->assertFalse($report['eliminations']);
        $this->assertTrue($report['complete']);
        $this->assertSame('3000.00', $report['totals']['total_pendapatan']['current']);
        $this->assertSame('600.00', $report['totals']['laba_tahun_berjalan']['current']);
        $this->assertSame('300.00', $report['tenant_totals']['toko-c']['laba_tahun_berjalan']['current']);

        $sales = collect($report['rows'])->firstWhere('code', '4101');
        $this->assertSame('3000.00', $sales['amounts']['current']);
        $this->assertSame(['toko-a' => '500.00', 'toko-b' => '1000.00', 'toko-c' => '1500.00'], array_map(fn ($a) => $a['current'], $sales['tenants']));
        // Comparative column default: same period last year.
        $this->assertSame('1200.00', $sales['amounts']['comparative']);
    }

    public function test_financial_position_balances_and_role_grouping_merges_different_codes(): void
    {
        $service = app(ConsolidatedStatementService::class);
        $byCode = $service->financialPosition(array_keys(self::TENANTS), '2026-01-31');

        $this->assertSame('10200.00', $byCode['totals']['total_aset']['current']);
        $this->assertTrue($byCode['checks']['is_balanced']['current']);
        $this->assertSame('5100.00', collect($byCode['rows'])->firstWhere('code', '110101')['amounts']['current']);
        $this->assertNotNull(collect($byCode['rows'])->firstWhere('code', 'K-001'));

        $byRole = $service->financialPosition(array_keys(self::TENANTS), '2026-01-31', null, [], ['group_by' => 'role']);
        $kas = collect($byRole['rows'])->firstWhere('role', 'kas');
        $this->assertSame('10200.00', $kas['amounts']['current']);
        $this->assertSame(['toko-a' => '110101', 'toko-b' => '110101', 'toko-c' => 'K-001'], $kas['codes']);
        $this->assertNull(collect($byRole['rows'])->firstWhere('code', 'K-001'));
        $this->assertSame($byCode['totals'], $byRole['totals']);
    }

    public function test_trial_balance_nets_tenants_and_stays_balanced(): void
    {
        $report = app(ConsolidatedStatementService::class)->trialBalance(array_keys(self::TENANTS), '2026-01-01', '2026-01-31', [], ['group_by' => 'role']);

        $this->assertTrue($report['checks']['is_balanced']);
        $kas = collect($report['rows'])->firstWhere('role', 'kas');
        $this->assertSame('3600.00', $kas['opening_debit']);
        $this->assertSame('10200.00', $kas['closing_debit']);
        $this->assertSame(['3000.00', '800.00'], [$kas['tenants']['toko-b']['movement_debit'], $kas['tenants']['toko-b']['movement_credit']]);
    }

    public function test_a_failing_tenant_is_reported_not_dropped(): void
    {
        $report = app(ConsolidatedStatementService::class)->profitOrLoss(['toko-a', 'hantu', 'toko-c'], '2026-01-01', '2026-01-31');

        $this->assertFalse($report['complete']);
        $this->assertSame(['succeeded', 'failed', 'succeeded'], array_column($report['tenants'], 'status'));
        $this->assertStringContainsString('hantu', $report['tenants'][1]['error']);
        $this->assertSame('2000.00', $report['totals']['total_pendapatan']['current']);
        $this->assertSame(['toko-a', 'toko-c'], array_keys($report['tenant_totals']));
    }

    public function test_summary_kpis_margins_and_mom_yoy(): void
    {
        $summary = app(ProfitLossSummaryService::class)->summary(array_keys(self::TENANTS), '2026-01-01', '2026-01-31');

        $this->assertSame(['start_date' => '2025-12-01', 'end_date' => '2025-12-31'], $summary['previous_period']);
        $this->assertSame(['start_date' => '2025-01-01', 'end_date' => '2025-01-31'], $summary['last_year_period']);
        $b = collect($summary['rows'])->firstWhere('tenant', 'toko-b');
        $this->assertSame(['pendapatan' => '1000.00', 'beban_pokok' => '600.00', 'laba_kotor' => '400.00', 'beban_usaha' => '200.00', 'laba_usaha' => '200.00', 'laba_bersih' => '200.00',
            'margin_laba_kotor' => '40.00', 'margin_laba_usaha' => '20.00', 'margin_laba_bersih' => '20.00'], $b['current']);

        $total = $summary['total'];
        $this->assertSame('3000.00', $total['current']['pendapatan']);
        $this->assertSame('20.00', $total['current']['margin_laba_bersih']);
        $this->assertSame(['delta' => '600.00', 'percent' => '25.00'], $total['mom']['pendapatan']);
        $this->assertSame(['delta' => '1800.00', 'percent' => '150.00'], $total['yoy']['pendapatan']);
        $this->assertSame(['delta' => '-80.00'], $total['mom']['margin_laba_bersih']);
        $this->assertSame('100.00', $total['previous']['margin_laba_bersih']);
    }

    public function test_account_breakdown_and_detail(): void
    {
        $service = app(ProfitLossSummaryService::class);
        $breakdown = $service->accountBreakdown(array_keys(self::TENANTS), '110101', '2026-01-01', '2026-01-31');

        // toko-c has no 110101 (renamed): reported as failed, the others still add up.
        $this->assertFalse($breakdown['complete']);
        $this->assertSame('failed', $breakdown['tenants'][2]['status']);
        $this->assertSame(['debit' => '4500.00', 'credit' => '1200.00', 'net' => '3300.00', 'opening_balance' => '1800.00', 'closing_balance' => '5100.00'], $breakdown['totals']);

        $detail = $service->detail('toko-a', '2026-01-01', '2026-01-31');
        $this->assertSame('100.00', $detail['summary']['current']['laba_bersih']);
        $this->assertSame('profit_or_loss', $detail['summary']['statement']['statement']);
    }

    public function test_http_scope_fails_closed_and_checks_each_tenant(): void
    {
        config(['accounting.consolidation.tenants' => []]);
        $this->getJson('/api/accounting/consolidated/profit-or-loss?start_date=2026-01-01&end_date=2026-01-31')->assertForbidden();

        config(['accounting.consolidation.tenants' => ['toko-a', 'toko-b']]);
        $this->getJson('/api/accounting/consolidated/profit-or-loss?start_date=2026-01-01&end_date=2026-01-31&tenants[]=toko-c')->assertForbidden();
        $this->getJson('/api/accounting/consolidated/tenants')->assertOk()->assertJsonPath('data.tenants', ['toko-a', 'toko-b']);
        $this->getJson('/api/accounting/consolidated/profit-or-loss?start_date=2026-01-01&end_date=2026-01-31')
            ->assertOk()->assertJsonPath('data.totals.total_pendapatan.current', '1500.00');

        // The tenant-access Gate still applies inside the configured list.
        config(['accounting.consolidation.tenants' => '*']);
        Gate::define('elgibor.tenant-access', fn ($user, string $tenant) => $tenant !== 'toko-b');
        $this->getJson('/api/accounting/summary/profit-or-loss?start_date=2026-01-01&end_date=2026-01-31')
            ->assertOk()->assertJsonPath('data.total.current.pendapatan', '2000.00');
        $this->getJson('/api/accounting/summary/profit-or-loss/toko-b?start_date=2026-01-01&end_date=2026-01-31')->assertForbidden();
        $this->getJson('/api/accounting/summary/profit-or-loss/toko-c?start_date=2026-01-01&end_date=2026-01-31')
            ->assertOk()->assertJsonPath('data.summary.current.laba_bersih', '300.00');

        // No user: nothing visible.
        auth('api')->logout();
        $this->getJson('/api/accounting/consolidated/tenants')->assertStatus(401);
    }

    public function test_http_permission_and_exports(): void
    {
        $this->grantAllAbilities = false;
        Gate::define('Accounting.ConsolidatedReports.View', fn () => true);
        $this->getJson('/api/accounting/consolidated/trial-balance?start_date=2026-01-01&end_date=2026-01-31')->assertOk();
        $this->get('/api/accounting/consolidated/trial-balance?start_date=2026-01-01&end_date=2026-01-31&format=csv')->assertForbidden();

        Gate::define('Accounting.ConsolidatedReports.Export', fn () => true);
        $csv = $this->get('/api/accounting/consolidated/profit-or-loss?start_date=2026-01-01&end_date=2026-01-31&format=csv&tenants[]=toko-a&tenants[]=toko-b');
        $csv->assertOk();
        $content = $csv->streamedContent();
        $this->assertStringContainsString('Jumlah Gabungan - Periode Berjalan', $content);
        $this->assertStringContainsString('Tenant - toko-b - Periode Berjalan', $content);

        // XLSX in column mode from a central request: no tenant-taxpayer lookup, basis note in the header.
        $xlsx = $this->get('/api/accounting/consolidated/financial-position?as_of=2026-01-31&format=xlsx');
        $xlsx->assertOk();
        $file = tempnam(sys_get_temp_dir(), 'g7a');
        file_put_contents($file, $xlsx->streamedContent());
        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($file)->getActiveSheet();
        unlink($file);
        $this->assertSame('Laporan Posisi Keuangan Gabungan', $sheet->getCell('A1')->getValue());
        $this->assertStringContainsString('PSAK 110', (string) $sheet->getCell('A2')->getValue());

        // Incomplete: export refused unless allow_partial.
        config(['accounting.consolidation.tenants' => ['toko-a', 'hantu']]);
        $this->get('/api/accounting/summary/account-breakdown?account_code=4101&start_date=2026-01-01&end_date=2026-01-31&format=csv', ['Accept' => 'application/json'])->assertStatus(422);
        $this->get('/api/accounting/summary/account-breakdown?account_code=4101&start_date=2026-01-01&end_date=2026-01-31&format=csv&allow_partial=1')->assertOk();
        $this->getJson('/api/accounting/summary/account-breakdown?account_code=4101&start_date=2026-01-01&end_date=2026-01-31')
            ->assertOk()->assertJsonPath('data.complete', false)->assertJsonPath('data.tenants.1.status', 'failed');
    }

    public function test_cached_results_are_invalidated_when_the_tenant_posts(): void
    {
        config(['accounting.consolidation.cache_ttl' => 3600]);
        $service = app(ConsolidatedStatementService::class);
        $first = $service->profitOrLoss(['toko-a', 'toko-b'], '2026-01-01', '2026-01-31');
        $this->assertSame('1500.00', $first['totals']['total_pendapatan']['current']);

        app(TenantResolver::class)->runAs('toko-a', fn () => ConsolidatedLedger::sale('2026-01-25', '110101', 50));

        $this->assertSame('1550.00', $service->profitOrLoss(['toko-a', 'toko-b'], '2026-01-01', '2026-01-31')['totals']['total_pendapatan']['current']);
    }

    public function test_trial_balance_keeps_the_same_code_with_different_types_apart(): void
    {
        // Legacy chart: 9999 is equity in toko-a, revenue in toko-b (and named differently).
        foreach (['toko-a' => ['3101', 'Modal Lama'], 'toko-b' => ['4101', 'Penjualan Lain']] as $tenant => [$like, $name]) {
            app(TenantResolver::class)->runAs($tenant, function () use ($like, $name) {
                $account = Account::query()->where('code', $like)->firstOrFail()->replicate();
                $account->forceFill(['code' => '9999', 'name' => $name, 'template_key' => null])->save();
                ConsolidatedLedger::journal('2026-01-15', '110101', '9999', 70);
            });
        }

        $report = app(ConsolidatedStatementService::class)->trialBalance(['toko-a', 'toko-b'], '2026-01-01', '2026-01-31');
        $rows = collect($report['rows'])->where('code', '9999')->values();

        $this->assertCount(2, $rows);
        $this->assertSame(['equity', 'revenue'], $rows->pluck('account_type')->sort()->values()->all());
        $this->assertSame([true, true], $rows->pluck('type_conflict')->all());
        $this->assertSame(['70.00', '70.00'], $rows->pluck('closing_credit')->all());
        $this->assertTrue($report['checks']['is_balanced']);
        $this->assertFalse(collect($report['rows'])->firstWhere('code', '4101')['type_conflict']);

        // Same code + type, different names: one row, flagged with the names per tenant.
        app(TenantResolver::class)->runAs('toko-b', fn () => Account::query()->where('code', '4101')->firstOrFail()->update(['name' => 'Penjualan Sparepart']));
        $sales = collect(app(ConsolidatedStatementService::class)->trialBalance(['toko-a', 'toko-b'], '2026-01-01', '2026-01-31')['rows'])->firstWhere('code', '4101');
        $this->assertTrue($sales['name_conflict']);
        $this->assertSame('Penjualan Sparepart', $sales['names']['toko-b']);
    }

    public function test_without_a_tenant_access_gate_star_scope_is_only_the_users_own_tenant(): void
    {
        config(['elgibor.tenancy.gate' => 'app.no-such-gate']); // the app defines no tenant-access Gate
        $this->actingAs($this->makeUser(2)->forceFill(['tenant_id' => 'toko-b']), 'api');

        $this->getJson('/api/accounting/consolidated/tenants')->assertOk()->assertJsonPath('data.tenants', ['toko-b']);
        $this->getJson('/api/accounting/consolidated/profit-or-loss?start_date=2026-01-01&end_date=2026-01-31&tenants[]=toko-a')->assertForbidden();
        $this->getJson('/api/accounting/summary/profit-or-loss/toko-c?start_date=2026-01-01&end_date=2026-01-31')->assertForbidden();

        $this->actingAs($this->makeUser(3), 'api'); // central user without a tenant attribute
        $this->getJson('/api/accounting/consolidated/tenants')->assertForbidden();
    }

    public function test_summary_reads_each_period_once_and_account_edits_clear_the_cache(): void
    {
        \Illuminate\Support\Facades\DB::enableQueryLog();
        app(ProfitLossSummaryService::class)->summary(['toko-a'], '2026-01-01', '2026-01-31', [], ['cache' => false]);
        $ledgerReads = fn () => collect(\Illuminate\Support\Facades\DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'journal_entr') || str_contains($q['query'], 'daily_balances'))->count();
        $memoized = $ledgerReads();
        \Illuminate\Support\Facades\DB::flushQueryLog();
        app(TenantResolver::class)->runAs('toko-a', function () {
            app(\ESolution\LaravelAccounting\Services\StatementService::class)->profitOrLoss('2026-01-01', '2026-01-31', '2025-12-01', '2025-12-31');
            app(\ESolution\LaravelAccounting\Services\StatementService::class)->profitOrLoss('2026-01-01', '2026-01-31', '2025-01-01', '2025-01-31');
        });
        $this->assertSame(3, $memoized); // current, previous, last year
        $this->assertSame(4, $ledgerReads());

        config(['accounting.consolidation.cache_ttl' => 3600]);
        $label = fn () => collect(app(ConsolidatedStatementService::class)->profitOrLoss(['toko-a'], '2026-01-01', '2026-01-31')['rows'])->firstWhere('code', '4101')['label'];
        $before = $label();
        app(TenantResolver::class)->runAs('toko-a', fn () => Account::query()->where('code', '4101')->firstOrFail()->update(['name' => 'Penjualan Ban']));
        $this->assertNotSame('Penjualan Ban', $before);
        $this->assertSame('Penjualan Ban', $label());
    }

    public function test_account_save_without_a_tenant_never_fails_and_clears_the_cache(): void
    {
        config(['accounting.consolidation.cache_ttl' => 3600]);
        $service = app(ConsolidatedStatementService::class);
        $this->assertSame('500.00', $service->profitOrLoss(['toko-a'], '2026-01-01', '2026-01-31')['totals']['total_pendapatan']['current']);

        // A rename the hook did not see yet (events muted), then the saved event fired outside any tenant context
        // (column mode, console/maintenance): the hook uses the row's tenant_id and never throws.
        app(TenantResolver::class)->runAs('toko-a', fn () => Account::withoutEvents(fn () => Account::query()->where('code', '4101')->firstOrFail()->update(['name' => 'Penjualan Oli'])));
        $this->assertNotSame('Penjualan Oli', collect($service->profitOrLoss(['toko-a'], '2026-01-01', '2026-01-31')['rows'])->firstWhere('code', '4101')['label']);
        $service->forgetFor(Account::query()->withoutGlobalScopes()->where('tenant_id', 'toko-a')->where('code', '4101')->firstOrFail());
        $this->assertSame('Penjualan Oli', collect($service->profitOrLoss(['toko-a'], '2026-01-01', '2026-01-31')['rows'])->firstWhere('code', '4101')['label']);
        // A model without any tenant: clears every tenant instead of throwing.
        $service->forgetFor(new Account);

        $rows = $service->profitOrLoss(['toko-a'], '2026-01-01', '2026-01-31')['rows'];
        $this->assertSame('Penjualan Oli', collect($rows)->firstWhere('code', '4101')['label']);
    }

    public function test_conflict_flags_appear_in_exports_as_a_note_column(): void
    {
        app(TenantResolver::class)->runAs('toko-b', fn () => Account::query()->where('code', '4101')->firstOrFail()->update(['name' => 'Penjualan Sparepart']));

        $csv = $this->get('/api/accounting/consolidated/trial-balance?start_date=2026-01-01&end_date=2026-01-31&format=csv&tenants[]=toko-a&tenants[]=toko-b')->assertOk()->streamedContent();
        $this->assertStringContainsString('Catatan', $csv);
        $this->assertStringContainsString('Nama akun berbeda antar-tenant', $csv);

        $xlsx = $this->get('/api/accounting/consolidated/profit-or-loss?start_date=2026-01-01&end_date=2026-01-31&format=xlsx&tenants[]=toko-a&tenants[]=toko-b')->assertOk();
        $file = tempnam(sys_get_temp_dir(), 'g7a');
        file_put_contents($file, $xlsx->streamedContent());
        $cells = json_encode(\PhpOffice\PhpSpreadsheet\IOFactory::load($file)->getActiveSheet()->toArray());
        unlink($file);
        $this->assertStringContainsString('Catatan', $cells);
        $this->assertStringContainsString('Nama akun berbeda antar-tenant', $cells);
    }
}
