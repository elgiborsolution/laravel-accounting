<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Database\Seeders\AccountingSeeder;
use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\AccountCategory;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Models\JournalEntryDetail;
use ESolution\LaravelAccounting\Models\Service;
use ESolution\LaravelAccounting\Models\ServiceAccount;
use ESolution\LaravelAccounting\Services\ClosingService;
use ESolution\LaravelAccounting\Services\ConsolidatedReportService;
use ESolution\LaravelAccounting\Services\JournalService;
use ESolution\LaravelAccounting\Services\ReportService;
use ESolution\LaravelAccounting\Tests\Feature\Concerns\CentralReportingFixture;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CashFlowStatementServicesTest extends TestCase
{
    use CentralReportingFixture;

    private int $sequence = 0;

    private const JULY = ['start_date' => '2026-07-01', 'end_date' => '2026-07-31'];

    // ---------------------------------------------------------------- PRD example (single database, seeded chart)

    public function test_prd_example_reproduces_totals_lines_and_reconciliation_with_the_seeded_chart(): void
    {
        $this->travelTo(Carbon::parse('2026-10-26 09:15:00'));
        config()->set('accounting.default_language', 'id');
        foreach (glob(dirname(__DIR__, 2).'/database/migrations/accounting/*.php') as $file) {
            (require $file)->up();
        }
        $seeder = app(AccountingSeeder::class);
        $seeder->setContainer(app());
        $seeder->run();
        Account::create(['category_id' => AccountCategory::where('category_code', 'OPERATING_EXPENSE')->value('id'),
            'code' => '5231', 'name' => 'Beban Kebersihan', 'is_postable' => true, 'status' => true, 'tenant_id' => 'outlet-fatmawati']);

        // Saldo Awal 101.038.000 (PRD §4.9 rekonsiliasi) through the opening-balance journal before the period.
        app(JournalService::class)->journalOpeningBalance(['trx_date' => '2026-09-30', 'details' => [
            ['account_id' => $this->id('1000'), 'amount' => 7999400], ['account_id' => $this->id('1003'), 'amount' => 2000000],
            ['account_id' => $this->id('1010'), 'amount' => 42654100], ['account_id' => $this->id('1011'), 'amount' => 45407600],
            ['account_id' => $this->id('1020'), 'amount' => 2976900], ['account_id' => $this->id('3000'), 'amount' => 101038000],
        ]]);
        // Compound cash sale with VAT and cost of sales (PRD §4.3 a): only 4001 and 2301 reach the report.
        $this->postCash('2026-10-02', ['1010' => 26620000, '4001' => -25874000, '2301' => -746000, '5001' => 9000000, '1201' => -9000000]);
        $this->postCash('2026-10-03', ['1000' => 100000000, '4001' => -100000000]);
        // Credit sale and depreciation never touch cash.
        $this->postCash('2026-10-04', ['1101' => 5000000, '4001' => -5000000, '5001' => 2000000, '1201' => -2000000]);
        $this->postCash('2026-10-05', ['5401' => 1000000, '1502' => -1000000]);
        // Internal transfer BCA -> Mandiri (PRD §4.9 rekonsiliasi: net 0).
        $this->postCash('2026-10-06', ['1011' => 3000000, '1010' => -3000000]);
        $this->servicePost('2026-10-07', 'ASSET_PURCHASE', ['1230' => 6500000, '1010' => -6500000]);
        foreach ([
            '4020' => 30458000, '5601' => -1917000, '5701' => -1200000, '1101' => 17871000, '1031' => -1000000,
            '1201' => -46413000, '1050' => -2500000, '1301' => -3600000, '1601' => -1950000, '2001' => -64854000,
            '2050' => 3500000, '2201' => -1450000, '4101' => 480000, '4030' => 350000, '5101' => -18000000,
            '5150' => -8000000, '5110' => -2450000, '5120' => -780000, '5130' => -650000, '5160' => -2227000,
            '5170' => -746000, '5180' => -1430000, '5190' => -310000, '5201' => -4040000, '5220' => -2000000,
            '5231' => -600000, '5320' => -150000, '5210' => -970000, '3000' => 10000000, '3020' => -12000000,
            '2200' => -5000000, '4040' => 320000, '5300' => -640000,
        ] as $code => $effect) {
            // Effect = credit - debit on the counter account; the other side is Bank BCA.
            $this->postCash('2026-10-'.str_pad((string) (8 + $this->sequence % 18), 2, '0', STR_PAD_LEFT), [$code => -$effect, '1010' => $effect]);
        }

        $range = ['start_date' => '2026-10-01', 'end_date' => '2026-10-26'];
        $report = app(ReportService::class)->cashFlowStatement($range, ['format' => 'detail']);

        $this->assertSame(['opening_cash' => 101038000.0, 'operating' => 12042000.0, 'investing' => -6500000.0,
            'financing' => -7320000.0, 'net_cash_flow' => -1778000.0, 'closing_cash' => 99260000.0], $report['summary']);
        $this->assertSame([
            'AK-01' => 125874000.0, 'AK-02' => 30458000.0, 'AK-03' => -3117000.0, 'AK-04' => 16871000.0, 'AK-05' => -46413000.0,
            'AK-06' => -8050000.0, 'AK-07' => -62058000.0, 'AK-08' => 830000.0, 'AK-10' => -41233000.0, 'AK-11' => -150000.0,
            'AK-12' => -970000.0, 'AK-21' => -6500000.0, 'AK-31' => -2000000.0, 'AK-32' => -5000000.0,
            'AK-33' => 320000.0, 'AK-34' => -640000.0,
        ], $this->lines($report));
        $this->assertSame(['operating' => 12042000.0, 'investing' => -6500000.0, 'financing' => -7320000.0],
            array_column($report['sections'], 'amount', 'key'));
        $this->assertSame(['Operating Activities', 'Pendapatan Penjualan'], [$report['sections'][0]['label'], $this->line($report, 'AK-01')['label']],
            'section labels are translated; category-based lines follow the category name');
        $this->assertSame(['5601' => -1917000.0, '5701' => -1200000.0], $this->accounts($report, 'AK-03'), 'sales deductions follow the service mappings');
        $this->assertSame(['2001' => -64854000.0, '2050' => 3500000.0, '2201' => -1450000.0, '2301' => 746000.0], $this->accounts($report, 'AK-07'));
        $local = collect($this->line($report, 'AK-10')['accounts'])->firstWhere('code', '5231');
        $this->assertTrue($local['is_local']);
        $this->assertSame('outlet-fatmawati', $local['tenant_id']);
        $this->assertNull($this->line($report, 'AK-09'), 'cost of sales paired with inventory is eliminated (NC-1)');
        $this->assertNull($this->line($report, 'AK-23'));
        $this->assertTrue($report['reconciliation']['balanced']);
        $this->assertSame(99260000.0, $report['reconciliation']['ledger_closing_cash']);
        $this->assertSame('not_applicable', $report['reconciliation']['checks']['RC-05']['status']);
        $this->assertSame('provisional', $report['period_status']['status']);
        $this->assertSame([['year' => 2026, 'month' => 10, 'status' => 'open']], $report['period_status']['months']);
        $this->assertSame([null], array_column($report['coverage'], 'tenant_id'));
        $this->assertSame('live', $report['coverage'][0]['read_source']);
        $this->assertSame(['provisional_period'], array_column($report['warnings'], 'code'));

        // Summary format: the same figures without accounts; include_zero lists every line.
        $summary = app(ReportService::class)->cashFlowStatement($range);
        $this->assertSame('summary', $summary['format'], 'summary is the default format');
        $this->assertSame($report['summary'], $summary['summary']);
        $this->assertSame($this->lines($report), $this->lines($summary));
        $this->assertSameTotalsInBothFormats($report);
        $this->assertSameTotalsInBothFormats(app(ReportService::class)->cashFlowStatement($range, ['format' => 'detail', 'include_zero' => true]));
        $this->assertArrayNotHasKey('accounts', $summary['sections'][0]['lines'][0]);
        $zero = app(ReportService::class)->cashFlowStatement($range, ['include_zero' => true]);
        $this->assertCount(19, array_merge(...array_column($zero['sections'], 'lines')));
        $this->assertSame(0.0, $this->line($zero, 'AK-09')['amount']);

        // Cash-account reconciliation: opening per account, transfers net to zero, totals reconcile.
        $panel = app(ReportService::class)->cashFlowReconciliation($range);
        $this->assertSame(['opening_balance' => 101038000.0, 'external_movement' => -1778000.0, 'internal_transfer' => 0.0,
            'excluded_movement' => 0.0, 'closing_balance' => 99260000.0], $panel['totals']);
        $rows = collect($panel['accounts'])->keyBy('code');
        $this->assertSame(3000000.0, $rows['1011']['internal_transfer']);
        $this->assertSame(-3000000.0, $rows['1010']['internal_transfer']);
        $this->assertSame(7999400.0, $rows['1000']['opening_balance']);
        $this->assertSame(['1000', '1001', '1002', '1003', '1010', '1011', '1012', '1020'], array_column($panel['accounts'], 'code'), 'every cash account, including empty ones');

        // Every account's drill-down total equals its statement figure exactly, across pages.
        foreach ($report['sections'] as $section) {
            foreach ($section['lines'] as $line) {
                foreach ($line['accounts'] as $account) {
                    $detail = app(ReportService::class)->cashFlowAccountJournals($range, $account['code'], ['line' => $line['code'], 'per_page' => 1]);
                    $this->assertSame($account['amount'], $detail['total_cash_effect'], $account['code']);
                    $this->assertSame($account['amount'], round(array_sum(array_map(fn (int $page) => array_sum(array_column(
                        app(ReportService::class)->cashFlowAccountJournals($range, $account['code'], ['line' => $line['code'], 'per_page' => 1, 'page' => $page])['data'],
                        'cash_effect'
                    )), range(1, $detail['last_page']))), 2), $account['code'].' pages');
                }
            }
        }
        $sales = app(ReportService::class)->cashFlowAccountJournals($range, '4001');
        $this->assertSame(125874000.0, $sales['total_cash_effect']);
        $this->assertSame(2, $sales['total'], 'only journals that touch cash; the credit sale is not listed');
        $this->assertSame([25874000.0, 100000000.0], array_column($sales['data'], 'cash_effect'));
        $this->assertSame('AK-01', $sales['data'][0]['line']);
        $this->assertSame('operating', $sales['data'][0]['section']);
        $this->assertSame('2026-10-02', $sales['data'][0]['trx_date']);
        $asset = app(ReportService::class)->cashFlowAccountJournals($range, '1230');
        $this->assertSame('ASSET_PURCHASE', $asset['data'][0]['service_code']);
        $this->assertSame('AK-21', $asset['data'][0]['line']);
    }

    // ---------------------------------------------------------------- tenants, consolidation and central parity

    public function test_tenant_reports_consolidate_and_match_between_live_and_central_reads(): void
    {
        $this->prepareCashFlow();
        $this->seedCashFlowScenario();
        $consolidated = app(ConsolidatedReportService::class);
        $ids = ['tenant-a', 'beta', 'tenant-a'];

        // Active tenant (the runner initializes tenant-a only for this closure).
        $a = $this->asTenant('tenant-a', fn () => app(ReportService::class)->cashFlowStatement(self::JULY, ['format' => 'detail']));
        $this->assertSame(['opening_cash' => 6200.0, 'operating' => -150.7, 'investing' => -650.0, 'financing' => 46.8,
            'net_cash_flow' => -753.9, 'closing_cash' => 5446.1], $a['summary']);
        $this->assertSame(['AK-01' => 100.0, 'AK-03' => -20.0, 'AK-04' => 40.0, 'AK-05' => -50.0, 'AK-06' => -11.0, 'AK-07' => -69.0,
            'AK-10' => -131.0, 'AK-12' => -9.7, 'AK-21' => -650.0, 'AK-31' => 100.0, 'AK-32' => -50.0, 'AK-33' => 3.2, 'AK-34' => -6.4,
        ], $this->lines($a));
        $this->assertSame(['5110' => -125.0, '5231' => -6.0], $this->accounts($a, 'AK-10'), 'the reversed expense still counts in July');
        $this->assertSame(['2001' => -80.0, '2301' => 11.0], $this->accounts($a, 'AK-07'));
        $this->assertTrue($a['reconciliation']['balanced']);
        $warnings = array_column($a['warnings'], 'code');
        $this->assertSame(['provisional_period', 'opening_balance_journal', 'transit_balance'], $warnings);
        $this->assertStringContainsString('30.00', collect($a['warnings'])->firstWhere('code', 'transit_balance')['message']);
        $this->assertFalse($this->tenancy->initialized);

        // The reversal is dated when it was made (August) and offsets the July expense there.
        $august = $this->asTenant('tenant-a', fn () => app(ReportService::class)->cashFlowStatement(
            ['start_date' => '2026-08-01', 'end_date' => '2026-08-20'], ['format' => 'detail']));
        $this->assertSame(['AK-10' => 25.0], $this->lines($august));
        $this->assertSame(5446.1, $august['summary']['opening_cash']);
        $this->assertSame(5471.1, $august['summary']['closing_cash']);
        $reversal = $this->asTenant('tenant-a', fn () => app(ReportService::class)->cashFlowAccountJournals(
            ['start_date' => '2026-07-01', 'end_date' => '2026-08-20'], '5110'));
        $this->assertSame([-100.0, -25.0, 25.0], array_column($reversal['data'], 'cash_effect'));
        $this->assertSame([false, false, true], array_column($reversal['data'], 'is_reversal'));
        $this->assertSame(-100.0, $reversal['total_cash_effect']);

        // Cash accounts of tenant-a: descendants of CASH_CASH_EQUIVALENT included, transfers kept.
        $panel = $this->asTenant('tenant-a', fn () => app(ReportService::class)->cashFlowReconciliation(self::JULY));
        $this->assertSame([
            '1000' => [1200.0, -76.0, -500.0, 624.0], '1001' => [5000.0, -677.9, -30.0, 4292.1],
            '1002' => [0.0, 0.0, 30.0, 30.0], '1011' => [0.0, 0.0, 500.0, 500.0],
        ], collect($panel['accounts'])->mapWithKeys(fn ($row) => [$row['code'] => [
            $row['opening_balance'], $row['external_movement'], $row['internal_transfer'], $row['closing_balance'],
        ]])->all());

        // Consolidation: aliases deduplicated, amounts summed by line and account.
        $live = $this->cashFlowReports($ids);
        $total = $live['statement'];
        $this->assertSame(['tenant-a', 'tenant-b'], $total['tenant_ids']);
        $this->assertSame(['opening_cash' => 6500.0, 'operating' => -100.7, 'investing' => -650.0, 'financing' => 46.8,
            'net_cash_flow' => -703.9, 'closing_cash' => 5796.1], $total['summary']);
        $this->assertSame(['5110' => -155.0, '5231' => -6.0], $this->accounts($total, 'AK-10'));
        $this->assertSame(['code' => 'AK-01', 'label' => 'SALES_REVENUE', 'amount' => 180.0, 'accounts' => [
            ['code' => '4001', 'name' => 'Account 4001', 'category_code' => 'SALES_REVENUE', 'is_local' => false, 'tenant_id' => null, 'amount' => 180.0],
        ]], $this->line($total, 'AK-01'));
        $this->assertSame(['tenant_ids', 'period', 'format', 'sections', 'summary', 'reconciliation', 'period_status', 'coverage', 'warnings'], array_keys($total));
        // Another period is a separate call: June alone.
        $juneOnly = $consolidated->cashFlowSummary(['start_date' => '2026-06-01', 'end_date' => '2026-06-30'], $ids)['summary'];
        $this->assertSame(['opening_cash' => 0.0, 'operating' => 200.0, 'investing' => 0.0, 'financing' => 0.0,
            'net_cash_flow' => 200.0, 'closing_cash' => 200.0, 'cash_change_percent' => null], $juneOnly);
        $this->assertSame(['tenant-a', 'tenant-b'], array_column($total['coverage'], 'tenant_id'));

        $byTenant = $live['statement by tenant'];
        $this->assertSame(['tenant-a', 'tenant-b'], array_column($byTenant['reports'], 'tenant_id'));
        $this->assertSame(350.0, $byTenant['reports'][1]['report']['summary']['closing_cash']);
        $this->assertSame($total['summary'], $byTenant['consolidated']['summary']);
        $this->assertContains('opening_balance_journal', array_column($byTenant['reports'][1]['report']['warnings'], 'code'),
            'the ACCOUNT_OPENING_BALANCE marker is opening cash too');
        $this->assertSame([-703.9, 5796.1, -10.83], [$live['summary']['summary']['net_cash_flow'], $live['summary']['summary']['closing_cash'],
            $live['summary']['summary']['cash_change_percent']]);
        $this->assertSame([[6200.0, 5446.1], [300.0, 350.0]], array_map(fn ($row) => [$row['summary']['opening_cash'], $row['summary']['closing_cash']],
            $live['summary by tenant']['summaries']));
        $this->assertSame(5796.1, $live['reconciliation by tenant']['consolidated']['totals']['closing_balance']);
        $this->assertSame(-155.0, $live['journals 5110']['total_cash_effect']);
        $this->assertSame([['tenant-b', '2026-07-05'], ['tenant-a', '2026-07-09'], ['tenant-a', '2026-07-14']],
            array_map(fn ($row) => [$row['tenant_id'], $row['trx_date']], $live['journals 5110']['data']));

        // Partially closed month across tenants (June closed in tenant-a only).
        $june = $consolidated->cashFlowSummary(['start_date' => '2026-06-01', 'end_date' => '2026-07-31'], $ids);
        $partial = collect($june['warnings'])->firstWhere('code', 'partial_closing');
        $this->assertStringContainsString('2026-06', $partial['message']);
        $this->assertStringContainsString('tenant-b', $partial['message']);
        $this->assertSame([['tenant_id' => 'tenant-a', 'status' => 'closed'], ['tenant_id' => 'tenant-b', 'status' => 'open']],
            $june['period_status']['months'][0]['tenants']);

        // Context restored after every tenant-list call.
        $this->assertFalse($this->tenancy->initialized);
        $this->assertSame('rp_caller', DB::getDefaultConnection());

        // Central reads answer from the reporting copies without touching tenant databases.
        $this->backfill();
        $this->useCentral();
        $this->disconnectTenants();
        DB::setDefaultConnection('rp_caller');
        $this->tenancy->initializations = [];
        $central = $this->cashFlowReports($ids);
        foreach ($live as $name => $result) {
            $this->assertSame($this->withoutCoverage($result), $this->withoutCoverage($central[$name]), $name.' differs between live and central');
        }
        $this->assertSame([], $this->tenancy->initializations, 'central cash-flow reports must not initialize tenants');
        $this->assertSame('central', $central['statement']['coverage'][0]['read_source']);
        $this->assertNotNull($central['statement']['coverage'][0]['as_of']);
        $this->assertSame('live', $live['statement']['coverage'][0]['read_source']);

        // Readiness is unchanged: an unregistered tenant rejects the whole request, never partial totals.
        try {
            $consolidated->cashFlowStatement(self::JULY, ['tenant-a', 'tenant-c']);
            $this->fail('An unready tenant must reject the request.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Tenant [tenant-c] central reporting is not ready', implode(' ', $e->errors()['reporting_sync']));
        }
    }

    public function test_tenant_local_accounts_stay_isolated(): void
    {
        $this->prepareCashFlow();
        $this->seedCashFlowScenario();
        $service = app(ConsolidatedReportService::class);

        $zeroA = $service->cashFlowStatement(self::JULY, ['tenant-a'], ['format' => 'detail', 'include_zero' => true]);
        $zeroB = $service->cashFlowStatement(self::JULY, ['tenant-b'], ['format' => 'detail', 'include_zero' => true]);
        $this->assertArrayHasKey('5231', $this->accounts($zeroA, 'AK-10'));
        $this->assertArrayNotHasKey('5231', $this->accounts($zeroB, 'AK-10'), 'another tenant\'s local account is never listed');
        $this->assertSame(0.0, $this->accounts($zeroB, 'AK-34')['5300'], 'zero rows use the account\'s default line');
        $codes = collect($zeroA['sections'])->flatMap(fn ($section) => $section['lines'])->flatMap(fn ($line) => $line['accounts'])->pluck('code')->all();
        $this->assertSame([], array_values(array_intersect(['1000', '1001', '1002', '1011'], $codes)), 'cash accounts are never flow lines');

        foreach ([fn () => $service->cashFlowAccountJournals(self::JULY, '5231', ['tenant-b']),
            fn () => $this->asTenant('tenant-b', fn () => app(ReportService::class)->cashFlowAccountJournals(self::JULY, '5231'))] as $call) {
            try {
                $call();
                $this->fail('A local account of another tenant must not be reachable.');
            } catch (ValidationException $e) {
                $this->assertStringStartsWith('Account [5231] was not found', $e->errors()['account_code'][0]);
            }
        }
        $this->assertFalse($this->tenancy->initialized, 'context restored after a rejected tenant run');
        $this->assertSame(-6.0, $service->cashFlowAccountJournals(self::JULY, '5231', ['tenant-a'])['total_cash_effect']);

        // The consolidated statement shows tenant-a's local account; its drill-down covers tenant-a only.
        $both = $service->cashFlowAccountJournalsByTenant(self::JULY, '5231', ['tenant-a', 'tenant-b']);
        $this->assertSame([true, false], array_column($both['reports'], 'account_found'));
        $this->assertSame([-6.0, 0.0], array_map(fn ($entry) => $entry['report']['total_cash_effect'], $both['reports']));
        $this->assertSame(['total_cash_effect' => -6.0, 'total' => 1], $both['consolidated']);
        $this->assertSame(['tenant-a'], array_column($service->cashFlowAccountJournals(self::JULY, '5231', ['tenant-a', 'tenant-b'])['data'], 'tenant_id'));
    }

    // ---------------------------------------------------------------- tenant filters and consolidation

    public function test_consolidated_results_sum_only_selected_tenants_once_and_match_central_reads(): void
    {
        $this->prepareCashFlow();
        $this->seedCashFlowScenario();
        // tenant-c has activity but is never selected below unless named.
        $this->asTenant('tenant-c', fn () => $this->journal('2026-07-02', ['1000' => 999, '3001' => -999]));
        $service = app(ConsolidatedReportService::class);
        $ids = ['tenant-a', 'alpha', 'beta', 'tenant-b', 'tenant-a'];
        $options = ['format' => 'detail'];
        $june = ['start_date' => '2026-06-01', 'end_date' => '2026-07-31'];

        $run = fn () => [
            'statement' => $service->cashFlowStatement($june, $ids, $options),
            'statement by tenant' => $service->cashFlowStatementByTenant($june, $ids, $options),
            'summary' => $service->cashFlowSummary($june, $ids),
            'summary by tenant' => $service->cashFlowSummaryByTenant($june, $ids),
            'reconciliation' => $service->cashFlowReconciliation($june, $ids),
            'reconciliation by tenant' => $service->cashFlowReconciliationByTenant($june, $ids),
            // ReportService with a tenant list: separate statements, never combined.
            'report service tenants' => app(ReportService::class)->cashFlowStatement($june, ['format' => 'detail'], $ids),
            'report service one tenant' => app(ReportService::class)->cashFlowStatement($june, [], ['alpha']),
            'journals' => $service->cashFlowAccountJournals($june, '4001', $ids, ['per_page' => 2, 'page' => 1]),
            'journals by tenant' => $service->cashFlowAccountJournalsByTenant($june, '4001', $ids, ['per_page' => 2]),
            'single tenant' => $service->cashFlowSummary($june, ['beta']),
        ];
        $live = $run();
        $this->assertFalse($this->tenancy->initialized);
        $this->assertSame('rp_caller', DB::getDefaultConnection());

        // Aliases and repeats resolve to two tenants, in first-seen order; tenant-c is not included.
        foreach (['statement', 'statement by tenant', 'summary', 'summary by tenant', 'reconciliation', 'reconciliation by tenant', 'journals', 'journals by tenant'] as $name) {
            $this->assertSame(['tenant-a', 'tenant-b'], $live[$name]['tenant_ids'], $name);
        }
        $this->assertSame(['tenant-b'], $live['single tenant']['tenant_ids']);
        $this->assertSame([300.0, 350.0], [$live['single tenant']['summary']['opening_cash'], $live['single tenant']['summary']['closing_cash']]);

        // Consolidated = sum of the per-tenant results: summary fields, lines and sections.
        $sum = fn (array $rows) => round(array_sum($rows), 2);
        $tenants = $live['statement by tenant']['reports'];
        foreach (['opening_cash', 'operating', 'investing', 'financing', 'net_cash_flow', 'closing_cash'] as $field) {
            $perTenant = $sum(array_map(fn ($entry) => $entry['report']['summary'][$field], $tenants));
            $this->assertSame($perTenant, $live['statement']['summary'][$field], $field);
            $this->assertSame($perTenant, $live['statement by tenant']['consolidated']['summary'][$field], $field);
            $this->assertSame($perTenant, $live['summary']['summary'][$field], $field);
            $this->assertSame($sum(array_map(fn ($row) => $row['summary'][$field], $live['summary by tenant']['summaries'])), $live['summary by tenant']['consolidated']['summary'][$field]);
        }
        // Opening-balance journals dated in the range are opening cash: tenant-a 6000 + tenant-b 300.
        $this->assertSame([6300.0, 5796.1], [$live['statement']['summary']['opening_cash'], $live['statement']['summary']['closing_cash']]);
        $lines = fn (array $report) => $this->lines($report);
        $perLine = [];
        foreach ($tenants as $entry) {
            foreach ($lines($entry['report']) as $code => $amount) {
                $perLine[$code] = round(($perLine[$code] ?? 0) + $amount, 2);
            }
        }
        ksort($perLine);
        $consolidatedLines = $lines($live['statement']);
        ksort($consolidatedLines);
        $this->assertSame($perLine, $consolidatedLines);

        // Reconciliation: totals add up across tenants.
        foreach (['opening_balance', 'external_movement', 'internal_transfer', 'excluded_movement', 'closing_balance'] as $field) {
            $rows = $live['reconciliation by tenant']['reconciliations'];
            $this->assertSame($sum(array_map(fn ($row) => $row['totals'][$field], $rows)), $live['reconciliation']['totals'][$field], $field);
        }
        $this->assertSame($live['reconciliation']['totals'], $live['reconciliation by tenant']['consolidated']['totals']);
        $this->assertSame($live['statement']['summary']['closing_cash'], $live['reconciliation']['totals']['closing_balance']);
        $this->assertSame(['1000', 974.0], [$live['reconciliation']['accounts'][0]['code'], $live['reconciliation']['accounts'][0]['closing_balance']],
            'account 1000 combines tenant-a (624, June sale included) and tenant-b (350)');

        // Drill-down: consolidated total equals the statement figure and the per-tenant totals.
        $statementSales = $this->accounts($live['statement'], 'AK-01')['4001'];
        $this->assertSame($statementSales, $live['journals']['total_cash_effect']);
        $this->assertSame($statementSales, $live['journals by tenant']['consolidated']['total_cash_effect']);
        $this->assertSame($statementSales, $sum(array_map(fn ($entry) => $entry['report']['total_cash_effect'], $live['journals by tenant']['reports'])));
        $this->assertSame($live['journals']['total'], $live['journals by tenant']['consolidated']['total']);
        $this->assertSame(2, count($live['journals']['data']));

        // The active-context methods apply the same range as the tenant-list rows.
        $active = $this->asTenant('tenant-a', fn () => app(ReportService::class)->cashFlowReconciliation($june));
        $row = $live['reconciliation by tenant']['reconciliations'][0];
        $this->assertSame([$row['accounts'], $row['totals']], [$active['accounts'], $active['totals']]);

        // ReportService tenant lists: one separate statement per tenant (aliases deduplicated), equal to the
        // ByTenant rows of the consolidated service; a single tenant works the same way.
        $separate = $live['report service tenants'];
        $this->assertSame(['tenant_ids', 'period', 'reports'], array_keys($separate));
        $this->assertSame(['tenant-a', 'tenant-b'], $separate['tenant_ids']);
        $this->assertSame(['tenant-a', 'tenant-b'], array_column($separate['reports'], 'tenant_id'));
        $this->assertSame($live['statement by tenant']['reports'], $separate['reports']);
        $this->assertSame(['tenant-a'], $live['report service one tenant']['tenant_ids']);
        $this->assertSame($tenants[0]['report']['summary'], $live['report service one tenant']['reports'][0]['report']['summary']);
        $this->assertSame('summary', $live['report service one tenant']['reports'][0]['report']['format']);

        // Summary and detail formats: same totals everywhere; detail account rows add up to their line.
        foreach ([$live['statement'], $tenants[0]['report'], $tenants[1]['report']] as $detail) {
            $this->assertSameTotalsInBothFormats($detail);
        }
        $summaryFormat = $service->cashFlowStatement($june, $ids);
        $this->assertSame($live['statement']['summary'], $summaryFormat['summary']);
        $this->assertSame($this->lines($live['statement']), $this->lines($summaryFormat));
        $this->assertSame(array_column($live['statement']['sections'], 'amount', 'key'), array_column($summaryFormat['sections'], 'amount', 'key'));
        $this->assertSame($live['statement']['reconciliation'], $summaryFormat['reconciliation']);
        $this->assertArrayNotHasKey('accounts', $summaryFormat['sections'][0]['lines'][0]);

        // Central reads of the same synchronized data give identical results without tenant databases.
        $this->backfill(['tenant-a', 'tenant-b']);
        $this->useCentral();
        $this->disconnectTenants();
        DB::setDefaultConnection('rp_caller');
        $this->tenancy->initializations = [];
        $central = $run();
        foreach ($live as $name => $result) {
            $this->assertSame($this->withoutCoverage($result), $this->withoutCoverage($central[$name]), $name.' differs between live and central');
        }
        $this->assertSame([], $this->tenancy->initializations);
        $this->assertSame(['central', 'central'], array_column($central['statement']['coverage'], 'read_source'));

        // Central readiness still applies to every new entry point: tenant-c was never synchronized.
        foreach ([fn () => $service->cashFlowReconciliation($june, ['tenant-a', 'tenant-c']),
            fn () => $service->cashFlowAccountJournalsByTenant($june, '4001', ['tenant-c'])] as $call) {
            try {
                $call();
                $this->fail('An unready tenant must reject the request.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('reporting_sync', $e->errors());
            }
        }
    }

    public function test_closing_journals_snapshots_period_status_and_validation(): void
    {
        $this->prepareCashFlow();
        $this->seedCashFlowScenario();
        $service = app(ConsolidatedReportService::class);

        // A closing-marker journal that touches cash is excluded and surfaces as a reconciliation failure.
        $this->asTenant('tenant-c', function () {
            $this->journal('2026-07-02', ['1000' => 500, '3001' => -500]);
            $this->journal('2026-07-20', ['1000' => 5, '3001' => -5], ['source_type' => 'YEAR_END_CLOSING']);
        });
        $c = $service->cashFlowStatement(self::JULY, ['tenant-c']);
        $this->assertSame(500.0, $c['summary']['closing_cash']);
        $this->assertSame(505.0, $c['reconciliation']['ledger_closing_cash']);
        $this->assertSame(['passed' => false, 'difference' => -5.0], $c['reconciliation']['checks']['RC-01']);
        $this->assertFalse($c['reconciliation']['balanced']);
        $this->assertSame(['provisional_period', 'excluded_closing_journals', 'reconciliation_failed'], array_column($c['warnings'], 'code'));
        $this->assertSame(5.0, $service->cashFlowReconciliationByTenant(self::JULY, ['tenant-c'])['reconciliations'][0]['accounts'][0]['excluded_movement']);

        // RC-05: a range ending on a closed month matches the stored cash snapshot.
        $june = ['start_date' => '2026-06-01', 'end_date' => '2026-06-30'];
        $closed = $service->cashFlowStatement($june, ['tenant-a']);
        $this->assertSame(['status' => 'matched', 'passed' => true, 'difference' => 0.0], $closed['reconciliation']['checks']['RC-05']);
        $this->assertSame('final', $closed['period_status']['status']);
        $this->assertSame([], array_column($closed['warnings'], 'code'));

        // Reopened months stay provisional and are flagged; snapshots are no longer compared.
        $this->asTenant('tenant-a', fn () => app(ClosingService::class)->reopenMonth(2026, 6, 'auditor'));
        $reopened = $service->cashFlowStatement($june, ['tenant-a']);
        $this->assertSame('reopened', $reopened['period_status']['status']);
        $this->assertSame('reopened_period', $reopened['warnings'][0]['code']);
        $this->assertSame('not_applicable', $reopened['reconciliation']['checks']['RC-05']['status']);
        $this->assertSame(200.0, $reopened['summary']['closing_cash']);

        // Validation happens before any tenant is initialized.
        $this->tenancy->initializations = [];
        foreach ([
            [fn () => $service->cashFlowStatement(['start_date' => '2026-01-01', 'end_date' => '2027-01-02'], ['tenant-a']), 'end_date'],
            [fn () => $service->cashFlowStatement(['start_date' => '2026-07-31', 'end_date' => '2026-07-01'], ['tenant-a']), 'end_date'],
            [fn () => app(ReportService::class)->cashFlowStatement(self::JULY, ['format' => 'tree'], ['tenant-a']), 'format'],
            [fn () => app(ReportService::class)->cashFlowStatement(self::JULY, [], []), 'tenant_ids'],
            [fn () => $service->cashFlowStatement(self::JULY, ['tenant-a'], ['format' => 'tree']), 'format'],
            [fn () => $service->cashFlowAccountJournals(self::JULY, '5110', ['tenant-a'], ['line' => 'AK-99']), 'line'],
            [fn () => $service->cashFlowAccountJournals(self::JULY, '5110', ['tenant-a'], ['per_page' => 101]), 'per_page'],
            [fn () => $service->cashFlowStatement(self::JULY, []), 'tenant_ids'],
        ] as [$call, $field]) {
            try {
                $call();
                $this->fail('Expected a validation error on '.$field);
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($field, $e->errors());
            }
        }
        $this->assertSame([], $this->tenancy->initializations);
        $this->expectException(ValidationException::class);
        $service->cashFlowAccountJournals(self::JULY, '1000', ['tenant-a']);
    }

    // ---------------------------------------------------------------- configurable cash accounts

    public function test_cash_accounts_follow_configured_codes_and_categories_in_live_and_central_reads(): void
    {
        $this->prepareCashFlow();
        // E_WALLET is a grandchild of CASH_CASH_EQUIVALENT (via CASH); its account is later deactivated.
        $category = fn (string $code) => (string) AccountCategory::on('rp_master')->where('category_code', $code)->value('id');
        AccountCategory::on('rp_master')->create(['parent_id' => $category('CASH'), 'type' => 'ASSET', 'sequence_no' => 200,
            'category_code' => 'E_WALLET', 'category_name' => 'E_WALLET', 'status' => true, 'report_type' => 'BS']);
        Account::on('rp_master')->create(['category_id' => $category('E_WALLET'), 'code' => '1020', 'name' => 'E-wallet',
            'is_postable' => true, 'status' => true]);
        $this->asTenant('tenant-c', function () {
            $this->journal('2026-07-02', ['1000' => 500, '3001' => -500]);   // capital into 1000 (CASH_CASH_EQUIVALENT)
            $this->journal('2026-07-03', ['1001' => 200, '4001' => -200]);   // sale into 1001 (CASH, child)
            $this->journal('2026-07-04', ['1001' => 100, '1000' => -100]);   // 1000 -> 1001
            $this->journal('2026-07-05', ['5110' => 30, '1001' => -30]);
            $this->journal('2026-07-06', ['1020' => 40, '4001' => -40]);     // sale into 1020 (E_WALLET, grandchild)
        });
        Account::on('rp_master')->where('code', '1020')->update(['status' => false]);
        $without = fn () => config()->set('accounting', array_diff_key(config('accounting'), ['cash_flow' => true]));

        // [config, opening/operating/investing/financing/net/closing, cash accounts in the panel]
        $default = [[0.0, 210.0, 0.0, 500.0, 710.0, 710.0], ['1000', '1001', '1002', '1011', '1020']];
        $cases = [
            'missing configuration' => [$without, ...$default],
            'null configuration' => [fn () => config()->set('accounting.cash_flow', null), ...$default],
            'published default' => [fn () => config()->set('accounting.cash_flow', ['account_codes' => [], 'category_codes' => ['CASH_CASH_EQUIVALENT']]), ...$default],
            'category only, account key missing' => [fn () => config()->set('accounting.cash_flow', ['category_codes' => ['CASH_CASH_EQUIVALENT']]), ...$default],
            'account only, category key missing' => [fn () => config()->set('accounting.cash_flow', ['account_codes' => ['1000']]), ...$default],
            'descendant category' => [fn () => config()->set('accounting.cash_flow', ['account_codes' => [], 'category_codes' => ['CASH']]),
                [0.0, 210.0, 100.0, 0.0, 310.0, 310.0], ['1001', '1011', '1020']],
            'account only' => [fn () => config()->set('accounting.cash_flow', ['account_codes' => ['1000'], 'category_codes' => []]),
                [0.0, 0.0, -100.0, 500.0, 400.0, 400.0], ['1000']],
            'integer account code' => [fn () => config()->set('accounting.cash_flow', ['account_codes' => [1000], 'category_codes' => []]),
                [0.0, 0.0, -100.0, 500.0, 400.0, 400.0], ['1000']],
            'combined' => [fn () => config()->set('accounting.cash_flow', ['account_codes' => ['1000'], 'category_codes' => ['CASH']]),
                [0.0, 210.0, 0.0, 500.0, 710.0, 710.0], ['1000', '1001', '1011', '1020']],
            'empty' => [fn () => config()->set('accounting.cash_flow', ['account_codes' => [], 'category_codes' => []]),
                [0.0, 0.0, 0.0, 0.0, 0.0, 0.0], []],
        ];

        $run = function () use ($cases) {
            $service = app(ConsolidatedReportService::class);
            $results = [];
            foreach ($cases as $name => [$configure, $summary, $cash]) {
                $configure();
                $statement = $service->cashFlowStatement(self::JULY, ['tenant-c'], ['format' => 'detail']);
                $panel = $service->cashFlowReconciliationByTenant(self::JULY, ['tenant-c']);
                $this->assertSame($summary, array_values($statement['summary']), $name);
                $this->assertSame($cash, array_column($panel['consolidated']['accounts'], 'code'), $name);
                $this->assertTrue($statement['reconciliation']['balanced'], $name);
                $this->assertSame($statement['summary']['closing_cash'], $panel['consolidated']['totals']['closing_balance'], $name);
                $results[$name] = [
                    'statement' => $statement,
                    'summary' => $service->cashFlowSummaryByTenant(self::JULY, ['tenant-c']),
                    'panel' => $panel,
                ];
            }

            return $results;
        };
        $live = $run();

        // Grandchild and inactive accounts keep their history; listed codes match by code, not id.
        $this->assertSame(['4001' => 240.0], $this->accounts($live['missing configuration']['statement'], 'AK-01'));
        $this->assertSame(['1000' => 100.0], $this->accounts($live['descendant category']['statement'], 'AK-23'), 'unlisted parent account becomes a counter account');
        $this->assertSame(['1001' => -100.0], $this->accounts($live['account only']['statement'], 'AK-23'));
        $this->assertSame(['cash_accounts_missing', 'no_cash_activity'],
            array_values(array_diff(array_column($live['empty']['statement']['warnings'], 'code'), ['provisional_period'])));
        $this->assertSame([], $this->lines($live['empty']['statement']));

        // Drill-down and the active-context methods use the same rules.
        $service = app(ConsolidatedReportService::class);
        $cases['account only'][0]();
        $journals = $service->cashFlowAccountJournals(self::JULY, '1001', ['tenant-c']);
        $this->assertSame([-100.0, 'AK-23'], [$journals['total_cash_effect'], $journals['data'][0]['line']]);
        $active = $this->asTenant('tenant-c', fn () => app(ReportService::class)->cashFlowStatement(self::JULY, ['format' => 'detail']));
        $this->assertSame($live['account only']['statement']['sections'], $active['sections']);
        $cases['published default'][0]();
        try {
            $service->cashFlowAccountJournals(self::JULY, '1001', ['tenant-c']);
            $this->fail('A configured cash account is reconciled, not drilled into.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('account_code', $e->errors());
        }

        // Tenant isolation: listing another tenant's local account code never shows it to tenant-c.
        config()->set('accounting.cash_flow', ['account_codes' => ['5231'], 'category_codes' => ['CASH_CASH_EQUIVALENT']]);
        $this->assertNotContains('5231', array_column($service->cashFlowReconciliationByTenant(self::JULY, ['tenant-c'])['consolidated']['accounts'], 'code'));

        // Invalid configuration is rejected before any tenant is initialized.
        $this->tenancy->initializations = [];
        foreach (['CASH', ['category_codes' => 'CASH'], ['account_codes' => ['']], ['account_codes' => ['a' => '1000']], ['category_codes' => [['CASH']]]] as $invalid) {
            config()->set('accounting.cash_flow', $invalid);
            try {
                $service->cashFlowSummary(self::JULY, ['tenant-c']);
                $this->fail('Invalid cash_flow configuration must be rejected: '.json_encode($invalid));
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('cash_flow', $e->errors());
            }
        }
        $this->assertSame([], $this->tenancy->initializations);

        // Central reads apply the same rules to the reporting copies.
        $this->backfill(['tenant-c']);
        $this->useCentral();
        $this->disconnectTenants();
        DB::setDefaultConnection('rp_caller');
        $this->tenancy->initializations = [];
        $central = $run();
        foreach ($live as $name => $result) {
            $this->assertSame($this->withoutCoverage($result), $this->withoutCoverage($central[$name]), $name.' differs between live and central');
        }
        $this->assertSame([], $this->tenancy->initializations, 'central reads never initialize tenants');
    }

    // ---------------------------------------------------------------- fixture

    private function prepareCashFlow(): void
    {
        $this->prepareReporting();
        $this->runMigration('2026_01_01_000004_create_acc_service_accounts_table.php', 'up', 'rp_master');
        $category = fn (string $code) => (string) AccountCategory::on('rp_master')->where('category_code', $code)->value('id');
        $sequence = 100;
        foreach ([
            'CASH_CASH_EQUIVALENT' => ['CURRENT_ASSET', 'ASSET'], 'ACCOUNT_RECEIVABLE' => ['CURRENT_ASSET', 'ASSET'],
            'INVENTORY' => ['CURRENT_ASSET', 'ASSET'], 'FIXED_ASSET' => ['ASSET', 'ASSET'], 'OTHER_ASSET' => ['ASSET', 'ASSET'],
            'LONG_TERM_LIABILITY' => ['LIABILITY', 'LIABILITY'], 'OTHER_REVENUE' => ['REVENUE', 'REVENUE'],
            'COST_OF_GOODS_SOLD' => ['EXPENSE', 'EXPENSE'], 'OTHER_EXPENSE' => ['EXPENSE', 'EXPENSE'],
        ] as $code => [$parent, $type]) {
            AccountCategory::on('rp_master')->create(['parent_id' => $category($parent), 'type' => $type, 'sequence_no' => ++$sequence,
                'category_code' => $code, 'category_name' => $code, 'status' => true,
                'report_type' => in_array($type, ['REVENUE', 'EXPENSE'], true) ? 'PL' : 'BS']);
        }
        // The fixture's CASH category (account 1001) becomes a descendant of CASH_CASH_EQUIVALENT.
        AccountCategory::on('rp_master')->where('category_code', 'CASH')->update(['parent_id' => $category('CASH_CASH_EQUIVALENT')]);
        Account::on('rp_master')->where('code', '1101')->update(['category_id' => $category('ACCOUNT_RECEIVABLE')]);
        foreach ([
            '1000' => 'CASH_CASH_EQUIVALENT', '1002' => 'CASH_CASH_EQUIVALENT', '1011' => 'CASH', '1201' => 'INVENTORY',
            '1230' => 'FIXED_ASSET', '1601' => 'OTHER_ASSET', '2200' => 'LONG_TERM_LIABILITY', '2301' => 'CURRENT_LIABILITY',
            '4040' => 'OTHER_REVENUE', '5002' => 'COST_OF_GOODS_SOLD', '5110' => 'OPERATING_EXPENSE', '5210' => 'OPERATING_EXPENSE',
            '5300' => 'OTHER_EXPENSE', '5701' => 'OTHER_REVENUE',
        ] as $code => $categoryCode) {
            Account::on('rp_master')->create(['category_id' => $category($categoryCode), 'code' => $code, 'name' => 'Account '.$code,
                'is_postable' => true, 'status' => true]);
        }
        Account::on('rp_master')->create(['category_id' => $category('OPERATING_EXPENSE'), 'code' => '5231', 'name' => 'Cleaning (local)',
            'is_postable' => true, 'status' => true, 'tenant_id' => 'tenant-a']);
        foreach (['SALES_RETURN', 'ASSET_PURCHASE', 'YEAR_END_CLOSING'] as $code) {
            Service::on('rp_master')->create(['service_code' => $code, 'service_name' => $code, 'module_name' => 'TEST', 'is_active' => true]);
        }
        ServiceAccount::on('rp_master')->create([
            'service_id' => Service::on('rp_master')->where('service_code', 'SALES_RETURN')->value('id'),
            'mapping_key' => 'sales_return_sales_return_d', 'mapping_name' => 'Sales return', 'position' => 'D',
            'account_id' => Account::on('rp_master')->where('code', '5701')->value('id'), 'sequence_no' => 1,
            'is_dynamic' => false, 'is_required' => true, 'status' => true,
        ]);
    }

    /** tenant-a: June sale (closed), July PRD §4.3 cases, transit transfer and an August reversal; tenant-b: small July. */
    private function seedCashFlowScenario(): void
    {
        $this->asTenant('tenant-a', function () {
            $this->journal('2026-06-15', ['1000' => 200, '4001' => -200]);
            app(ClosingService::class)->closeMonth(2026, 6, 'closer');
            app(JournalService::class)->journalOpeningBalance(['trx_date' => '2026-07-01', 'details' => [
                ['account_id' => $this->accountId('1000'), 'amount' => 1000], ['account_id' => $this->accountId('1001'), 'amount' => 5000],
                ['account_id' => $this->accountId('3001'), 'amount' => 6000],
            ]]);
            $this->journal('2026-07-03', ['1001' => 111, '4001' => -100, '2301' => -11, '5002' => 70, '1201' => -70]);
            $this->servicePost('2026-07-05', 'SALES_RETURN', ['5701' => 20, '1000' => -20, '1201' => 14, '5002' => -14]);
            $this->journal('2026-07-06', ['1201' => 50, '1000' => -50]);
            $this->journal('2026-07-07', ['1101' => 40, '4001' => -40]);
            $this->journal('2026-07-08', ['1001' => 40, '1101' => -40]);
            $this->journal('2026-07-09', ['5110' => 100, '1601' => 11, '1001' => -111]);
            $this->servicePost('2026-07-10', 'ASSET_PURCHASE', ['1230' => 650, '1001' => -650]);
            $this->journal('2026-07-11', ['1011' => 500, '1000' => -500]);
            $this->journal('2026-07-12', ['5001' => 10, '1230' => -10]);
            $this->journal('2026-07-13', ['1001' => 3.2, '4040' => -3.2]);
            $this->journal('2026-07-13', ['5300' => 6.4, '1001' => -6.4]);
            $this->journal('2026-07-13', ['5210' => 9.7, '1001' => -9.7]);
            $this->journal('2026-07-13', ['2200' => 50, '1001' => -50]);
            $this->journal('2026-07-13', ['1001' => 100, '3001' => -100]);
            $this->journal('2026-07-13', ['5231' => 6, '1000' => -6]);
            $reversed = $this->journal('2026-07-14', ['5110' => 25, '1001' => -25]);
            $this->journal('2026-07-15', ['1002' => 30, '1001' => -30]);
            $this->journal('2026-07-16', ['2001' => 80, '1001' => -80]);
            app(JournalService::class)->reverse($reversed->id, 'duplicate bill', 'reverser');
        });
        $this->asTenant('tenant-b', function () {
            $this->journal('2026-07-02', ['1000' => 300, '3001' => -300], ['source_type' => 'ACCOUNT_OPENING_BALANCE']);
            $this->journal('2026-07-04', ['1000' => 80, '4001' => -80]);
            $this->journal('2026-07-05', ['5110' => 30, '1000' => -30]);
        });
    }

    private function cashFlowReports(array $ids): array
    {
        $service = app(ConsolidatedReportService::class);

        return [
            'statement' => $service->cashFlowStatement(self::JULY, $ids, ['format' => 'detail']),
            'statement by tenant' => $service->cashFlowStatementByTenant(self::JULY, $ids, ['format' => 'detail', 'include_zero' => true]),
            'summary' => $service->cashFlowSummary(self::JULY, $ids),
            'summary by tenant' => $service->cashFlowSummaryByTenant(self::JULY, $ids),
            'report service tenants' => app(ReportService::class)->cashFlowStatement(self::JULY, ['format' => 'detail', 'include_zero' => true], $ids),
            'reconciliation by tenant' => $service->cashFlowReconciliationByTenant(self::JULY, $ids),
            'journals 5110' => $service->cashFlowAccountJournals(self::JULY, '5110', $ids),
            'journals 4001 page 2' => $service->cashFlowAccountJournals(self::JULY, '4001', $ids, ['per_page' => 1, 'page' => 2]),
            'august' => $service->cashFlowStatement(['start_date' => '2026-08-01', 'end_date' => '2026-08-20'], $ids, ['format' => 'detail']),
        ];
    }

    /** Detail account rows add up to their line, lines to their section, sections to the summary. */
    private function assertSameTotalsInBothFormats(array $detail): void
    {
        $cents = fn (float $amount) => (int) round($amount * 100);
        foreach ($detail['sections'] as $section) {
            foreach ($section['lines'] as $line) {
                $this->assertSame($cents($line['amount']), array_sum(array_map($cents, array_column($line['accounts'], 'amount'))), $line['code']);
            }
            $this->assertSame($cents($section['amount']), array_sum(array_map($cents, array_column($section['lines'], 'amount'))), $section['key']);
            $this->assertSame($section['amount'], $detail['summary'][$section['key']]);
        }
        $summary = $detail['summary'];
        $this->assertSame($cents($summary['net_cash_flow']), $cents($summary['operating']) + $cents($summary['investing']) + $cents($summary['financing']));
        $this->assertSame($cents($summary['closing_cash']), $cents($summary['opening_cash']) + $cents($summary['net_cash_flow']));
    }

    /** Coverage legitimately differs by read source (live time versus central synced_through). */
    private function withoutCoverage(array $result): array
    {
        unset($result['coverage']);
        foreach ($result as $key => $value) {
            if (is_array($value)) {
                $result[$key] = $this->withoutCoverage($value);
            }
        }

        return $result;
    }

    /** Posted service journal ($lines: account code => signed amount, positive debit). */
    private function servicePost(string $date, string $serviceCode, array $lines): JournalEntry
    {
        $journal = JournalEntry::create([
            'journal_no' => 'A-SVC-'.str_pad((string) ++$this->sequence, 5, '0', STR_PAD_LEFT), 'trx_date' => $date,
            'service_id' => Service::query()->where('service_code', $serviceCode)->value('id'), 'source_type' => $serviceCode,
            'status' => JournalStatus::POSTED, 'amount' => array_sum(array_filter($lines, fn ($amount) => $amount > 0)),
        ]);
        foreach ($lines as $code => $amount) {
            JournalEntryDetail::create(['journal_entry_id' => $journal->id, 'account_id' => $this->accountId((string) $code),
                'debit' => max($amount, 0), 'credit' => max(-$amount, 0)]);
        }

        return $journal;
    }

    private function postCash(string $date, array $lines): void
    {
        $this->sequence++;
        $this->journal($date, $lines);
    }

    private function id(string $code): string
    {
        return $this->accountId($code);
    }

    private function line(array $report, string $code): ?array
    {
        foreach ($report['sections'] as $section) {
            foreach ($section['lines'] as $line) {
                if ($line['code'] === $code) {
                    return $line;
                }
            }
        }

        return null;
    }

    private function lines(array $report): array
    {
        return array_column(array_merge(...array_column($report['sections'], 'lines')), 'amount', 'code');
    }

    private function accounts(array $report, string $code): array
    {
        return array_column($this->line($report, $code)['accounts'] ?? [], 'amount', 'code');
    }
}
