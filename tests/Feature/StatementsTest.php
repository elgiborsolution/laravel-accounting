<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Database\Seeders\AccountingSeeder;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Services\JournalService;
use ESolution\LaravelAccounting\Services\StatementService;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

/** Statement math on a ledger posted against the seeded dagang / PT / SAK EP template. */
class StatementsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        (new AccountingSeeder)->withOptions(['industry' => 'dagang', 'entity' => 'pt', 'tier' => 'sak_ep', 'locale' => 'id'])->run();

        // 2025 (comparative year): capital, stock purchase, one cash sale -> profit 6,000
        $this->book('2025-06-01', '110103', '3101', 50000);
        $this->book('2025-07-01', '110401', '110103', 20000);
        $this->book('2025-08-01', '110103', '4101', 15000);
        $this->book('2025-08-01', '5101', '110401', 9000);

        // 2026
        $this->book('2026-01-02', '110101', '110103', 5000);   // bank -> petty cash (cash to cash)
        $this->book('2026-01-10', '110201', '4101', 30000);    // credit sale
        $this->book('2026-01-11', '5101', '110401', 10000);    // cost of sales
        $this->book('2026-01-12', '4103', '110201', 2000);     // sales return (contra revenue)
        $this->book('2026-02-01', '110103', '110201', 20000);  // collection
        $this->book('2026-02-05', '6101', '210101', 3000);     // advertising on credit (selling)
        $this->book('2026-02-06', '6204', '110101', 1000);     // rent (general & admin)
        $this->book('2026-03-01', '120104', '110103', 12000);  // office equipment
        $this->book('2026-03-31', '6206', '120204', 500);      // depreciation
        $this->book('2026-04-01', '110103', '2201', 10000);    // long-term bank loan
        $this->book('2026-04-15', '8101', '110103', 200);      // interest expense (finance cost)
        $this->book('2026-04-20', '110103', '7101', 100);      // interest income
        $this->book('2026-05-01', '9101', '210511', 1000);     // current income tax
        $this->book('2026-06-01', '3107', '110103', 1500);     // dividends
        $this->book('2026-06-30', '120101', '110103', 4000);   // land
        $this->book('2026-12-31', '120101', '310601', 1000);   // land revaluation (OCI, not recycled)
    }

    private function book(string $date, string $debit, string $credit, int $amount): void
    {
        app(JournalService::class)->journalManual([
            'trx_date' => $date,
            'details' => [
                ['account_id' => $this->id($debit), 'type' => 'D', 'amount' => $amount],
                ['account_id' => $this->id($credit), 'type' => 'K', 'amount' => $amount],
            ],
        ]);
    }

    private function id(string $code): string
    {
        return (string) Account::where('code', $code)->value('id');
    }

    private function row(array $statement, string $key): array
    {
        foreach ($statement['rows'] as $row) {
            if (($row['key'] ?? null) === $key || ($row['code'] ?? null) === $key) {
                return $row;
            }
        }
        $this->fail("Row {$key} not found");
    }

    public function test_profit_or_loss_subtotals_with_comparative_and_oci(): void
    {
        $pl = app(StatementService::class)->profitOrLoss('2026-01-01', '2026-12-31');

        $this->assertSame('Laporan Laba Rugi dan Penghasilan Komprehensif Lain', $pl['title']);
        $expect = [
            'total_pendapatan' => ['28000.00', '15000.00'],
            'total_beban_pokok' => ['10000.00', '9000.00'],
            'laba_kotor' => ['18000.00', '6000.00'],
            'total_beban_usaha' => ['4500.00', '0.00'],
            'laba_usaha' => ['13500.00', '6000.00'],
            'total_pendapatan_lain' => ['100.00', '0.00'],
            'total_biaya_keuangan' => ['200.00', '0.00'],
            'laba_sebelum_pajak' => ['13400.00', '6000.00'],
            'total_beban_pajak' => ['1000.00', '0.00'],
            'laba_tahun_berjalan' => ['12400.00', '6000.00'],
            'total_pkl' => ['1000.00', '0.00'],
            'total_penghasilan_komprehensif' => ['13400.00', '6000.00'],
        ];
        foreach ($expect as $key => [$current, $comparative]) {
            $this->assertSame(['current' => $current, 'comparative' => $comparative], $pl['totals'][$key], $key);
        }
        $this->assertSame('-2000.00', $this->row($pl, '4103')['amounts']['current']);
        $this->assertSame('heading', $this->row($pl, 'beban_penjualan')['type']);
        $this->assertSame('3000.00', $this->row($pl, '6101')['amounts']['current']);
        $this->assertSame('Laba Kotor', $this->row($pl, 'laba_kotor')['label']);
        $this->assertSame('Laba (Rugi) Tahun Berjalan', $this->row($pl, 'laba_tahun_berjalan')['label']);
        $this->assertSame(['debit', true], [Account::where('code', '3107')->value('normal_balance'), Account::where('code', '3107')->first()->is_contra]); // dividen

        $emkm = app(StatementService::class)->profitOrLoss('2026-01-01', '2026-12-31', tier: 'sak_emkm');
        $this->assertSame('Laporan Laba Rugi', $emkm['title']);
        $this->assertArrayNotHasKey('total_pkl', $emkm['totals']);
    }

    public function test_financial_position_balances_with_default_comparative(): void
    {
        $bs = app(StatementService::class)->financialPosition('2026-12-31');

        $this->assertSame('Laporan Posisi Keuangan', $bs['title']);
        $this->assertSame('2025-12-31', $bs['columns']['comparative']['as_of']);
        $this->assertSame(['current' => true, 'comparative' => true], $bs['checks']['is_balanced']);
        // cash 11,400 + 45,000 opening bank, receivable 8,000, stock 1,000, equipment net 11,500, land 5,000
        $this->assertSame('81900.00', $bs['totals']['total_aset']['current']);
        $this->assertSame('56000.00', $bs['totals']['total_aset']['comparative']);
        $this->assertSame('14000.00', $bs['totals']['total_liabilitas']['current']);
        $this->assertSame('67900.00', $bs['totals']['total_ekuitas']['current']);
        $this->assertSame('6000.00', $this->row($bs, 'saldo_laba_belum_ditutup')['amounts']['current']);
        $this->assertSame('12400.00', $this->row($bs, 'laba_tahun_berjalan')['amounts']['current']);
        // accumulated depreciation (contra asset) reduces assets; the header carries its children
        $this->assertSame('-500.00', $this->row($bs, '120204')['amounts']['current']);
        $this->assertSame('-500.00', $this->row($bs, '1202')['amounts']['current']);
    }

    public function test_changes_in_equity_matches_financial_position(): void
    {
        $eq = app(StatementService::class)->changesInEquity('2026-01-01', '2026-12-31');

        $this->assertSame(['current' => true, 'comparative' => true], $eq['checks']['matches_financial_position']);
        $closing = $this->row($eq, 'saldo_akhir')['amounts']['current'];
        $this->assertSame(['modal' => '50000.00', 'saldo_laba' => '16900.00', 'pkl' => '1000.00', 'total' => '67900.00'], $closing);
        $this->assertSame('-1500.00', $this->row($eq, 'dividen')['amounts']['current']['saldo_laba']);
        $this->assertSame('6000.00', $this->row($eq, 'saldo_awal')['amounts']['current']['saldo_laba']);
    }

    public function test_cash_flow_indirect_and_direct_reconcile(): void
    {
        $service = app(StatementService::class);
        $indirect = $service->cashFlow('2026-01-01', '2026-12-31');
        $direct = $service->cashFlow('2026-01-01', '2026-12-31', 'direct');

        foreach ([$indirect, $direct] as $cf) {
            $this->assertSame(['current' => true, 'comparative' => true], $cf['checks']['is_reconciled']);
            $this->assertSame('11400.00', $cf['totals']['kenaikan_bersih']['current']);
            $this->assertSame('45000.00', $cf['totals']['kas_awal']['current']);
            $this->assertSame('56400.00', $cf['totals']['kas_akhir']['current']);
        }

        $this->assertSame('18900.00', $indirect['totals']['net_operating']['current']);
        $this->assertSame('500.00', $this->row($indirect, 'depreciation')['amounts']['current']);
        $this->assertSame('-5000.00', $indirect['totals']['net_operating']['comparative']); // profit 6,000 - stock build-up 11,000

        $this->assertSame('20000.00', $this->row($direct, 'receipts_from_customers')['amounts']['current']);
        $this->assertSame('-200.00', $this->row($direct, 'interest_paid')['amounts']['current']);
        $this->assertSame('18900.00', $direct['totals']['net_operating']['current']);
        $this->assertSame('-16000.00', $direct['totals']['net_investing']['current']);
        $this->assertSame('8500.00', $direct['totals']['net_financing']['current']);
    }

    public function test_trial_balance_columns_balance(): void
    {
        $tb = app(StatementService::class)->trialBalance('2026-01-01', '2026-12-31');

        $this->assertTrue($tb['checks']['is_balanced']);
        $bank = collect($tb['rows'])->firstWhere('code', '110103');
        $this->assertSame('45000.00', $bank['opening_debit']);
        $this->assertSame('30100.00', $bank['movement_debit']);
        $this->assertSame('22700.00', $bank['movement_credit']);
        $this->assertSame('52400.00', $bank['closing_debit']);
    }

    public function test_general_ledger_pagination_keeps_running_balance(): void
    {
        $service = app(StatementService::class);
        $all = $service->generalLedger($this->id('110103'), '2026-01-01', '2026-12-31', 1, 100);
        $page2 = $service->generalLedger($this->id('110103'), '2026-01-01', '2026-12-31', 2, 3);

        $this->assertSame('45000.00', $all['opening_balance']);
        $this->assertSame('52400.00', $all['closing_balance']);
        $this->assertSame(8, $all['meta']['total']);
        $this->assertSame(array_slice($all['rows'], 3, 3), $page2['rows']);
        $this->assertSame(end($all['rows'])['balance'], $all['closing_balance']);

        // header account: the ledger covers its sub-accounts
        $header = $service->generalLedger($this->id('1101'), '2026-01-01', '2026-12-31');
        $this->assertSame('56400.00', $header['closing_balance']);
    }

    public function test_http_endpoints_json_csv_and_journal_listing(): void
    {
        $this->getJson('/api/accounting/statements?tier=sak_emkm')
            ->assertOk()->assertJsonCount(5, 'data.statements');

        $this->getJson('/api/accounting/statements/financial-position?as_of=2026-12-31')
            ->assertOk()->assertJsonPath('data.checks.is_balanced.current', true);

        $this->getJson('/api/accounting/statements/general-journal?start_date=2026-01-01&end_date=2026-01-31&per_page=2')
            ->assertOk()
            ->assertJsonPath('data.meta.total', 4)
            ->assertJsonCount(2, 'data.rows')
            ->assertJsonPath('data.rows.0.lines.0.code', '110101');

        Account::where('code', '110103')->update(['name' => ' =HYPERLINK("x")']);
        $csv = $this->get('/api/accounting/statements/trial-balance?start_date=2026-01-01&end_date=2026-12-31&format=csv');
        $csv->assertOk();
        $this->assertStringContainsString('text/csv', $csv->headers->get('Content-Type'));
        $body = $csv->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $body);
        $this->assertStringContainsString('110103', $body);
        $this->assertStringContainsString('Kode Akun', strtok($body, "\n"));
        $this->assertStringContainsString('Saldo Awal Debit', strtok($body, "\n"));
        $this->assertStringNotContainsString('opening_debit', $body);
        $this->assertStringContainsString("' =HYPERLINK", $body);

        // Unknown project: nothing matches (filter applied, never silently ignored).
        $this->getJson('/api/accounting/statements/profit-or-loss?start_date=2026-01-01&end_date=2026-12-31&project_id=p1')
            ->assertOk()->assertJsonPath('data.filters.project_id', 'p1');
    }

    public function test_ledger_and_journal_csv_export_every_page(): void
    {
        config(['accounting.statements.max_per_page' => 3]);
        $rows = fn (string $url) => array_slice(array_map('str_getcsv', explode("\n", trim($this->get($url.'&format=csv')->assertOk()->streamedContent()))), 1);

        $ledger = $rows('/api/accounting/statements/general-ledger?account_id='.$this->id('110103').'&start_date=2026-01-01&end_date=2026-12-31&page=2&per_page=1');
        $this->assertCount(8, $ledger);
        $this->assertContains('52400.00', end($ledger), 'running balance continues across pages');

        $this->assertCount(32, $rows('/api/accounting/statements/general-journal?start_date=2026-01-01&end_date=2026-12-31'));
    }

    public function test_dimension_filters_use_the_journal_columns(): void
    {
        $post = fn (array $header, array $line, int $amount) => app(JournalService::class)->journalManual($header + [
            'trx_date' => '2026-08-10',
            'details' => [
                $line + ['account_id' => $this->id('110103'), 'type' => 'D', 'amount' => $amount],
                $line + ['account_id' => $this->id('4101'), 'type' => 'K', 'amount' => $amount],
            ],
        ]);
        $post(['branch_id' => 'JKT', 'entity_id' => 'PT-A'], ['project_id' => 'P1', 'cost_center_id' => 'CC1'], 700);
        $post(['branch_id' => 'SBY'], ['project_id' => 'P2'], 300);

        $revenue = fn (array $filters) => $this->row(app(StatementService::class)->profitOrLoss('2026-08-01', '2026-08-31', filters: $filters), '4101')['amounts']['current'];

        // branch / entity: daily balance table; project / cost centre: journal lines.
        $this->assertSame('700.00', $revenue(['branch_id' => 'JKT']));
        $this->assertSame('700.00', $revenue(['entity_id' => 'PT-A']));
        $this->assertSame('300.00', $revenue(['project_id' => 'P2']));
        $this->assertSame('700.00', $revenue(['cost_center_id' => 'CC1']));
        $this->assertSame('1000.00', $revenue([]));

        $this->getJson('/api/accounting/statements/trial-balance?start_date=2026-08-01&end_date=2026-08-31&branch_id=SBY')
            ->assertOk()->assertJsonPath('data.filters.branch_id', 'SBY');
    }

    public function test_statement_totals_read_the_daily_balance_table(): void
    {
        // Tamper with the daily table only: an unfiltered statement must reflect it (proves the read path).
        \Illuminate\Support\Facades\DB::table('acc_daily_balances')->where('account_id', $this->id('4101'))
            ->where('balance_date', '2026-01-10')->update(['credit' => 30001]);

        $pl = app(StatementService::class)->profitOrLoss('2026-01-01', '2026-01-31');
        $this->assertSame('30001.00', $this->row($pl, '4101')['amounts']['current']);
    }

    /** 5.4: every category total is its subcategories plus its accounts. */
    private function assertRolledUp(array $nodes): void
    {
        foreach ($nodes as $node) {
            $this->assertRolledUp($node['children']);
            $sum = \ESolution\LaravelAccounting\Support\Money::sum([...array_column($node['children'], 'total'), ...array_column($node['accounts'], 'balance')]);
            $this->assertSame($sum, $node['total'], $node['code']);
        }
    }

    public function test_category_tree_totals_equal_the_statements(): void
    {
        $statements = app(StatementService::class);
        $journal = app(JournalService::class);
        $wrong = $journal->journalManual(['trx_date' => '2026-03-15', 'details' => [
            ['account_id' => $this->id('110103'), 'type' => 'D', 'amount' => 777], ['account_id' => $this->id('4101'), 'type' => 'K', 'amount' => 777]]]);
        $journal->reverse($wrong->id, 'salah input'); // reversed original + reversal net to zero, as in the statements
        $journal->journalManual(['trx_date' => '2026-08-10', 'branch_id' => 'JKT', 'details' => [
            ['account_id' => $this->id('110103'), 'type' => 'D', 'amount' => 700], ['account_id' => $this->id('4101'), 'type' => 'K', 'amount' => 700]]]);

        foreach ([['2026-01-01', '2026-12-31', []], [null, '2026-03-31', []], ['2026-01-01', '2026-12-31', ['branch_id' => 'JKT']], ['2025-01-01', '2025-12-31', []]] as [$start, $end, $filters]) {
            $tree = $statements->categoryTree($start, $end, $filters);
            $position = $statements->financialPosition($end, null, $filters);
            $pl = $statements->profitOrLoss($start ?? substr($end, 0, 4).'-01-01', $end, filters: $filters);
            foreach (['total_aset', 'total_liabilitas', 'total_ekuitas', 'total_liabilitas_dan_ekuitas'] as $key) {
                $this->assertSame($position['totals'][$key]['current'], $tree['totals'][$key]['current'], "{$key} {$end}");
            }
            $this->assertSame($pl['totals']['laba_tahun_berjalan']['current'], $tree['totals']['laba_periode_berjalan']['current'], "laba {$end}");
            $this->assertTrue($tree['checks']['is_balanced']['current']);
            $this->assertSame(array_column($tree['sections'], 'total'), array_map(fn ($k) => $tree['totals']["total_{$k}"]['current'], array_column($tree['sections'], 'key')));
            foreach ($tree['sections'] as $section) {
                $this->assertRolledUp($section['categories']);
            }
            $this->assertSame($filters, $tree['filters']);
        }

        $tree = $statements->categoryTree('2026-01-01', '2026-12-31');
        $this->assertSame(['aset', 'liabilitas', 'ekuitas', 'pendapatan', 'beban'], array_column($tree['sections'], 'key'));
        $this->assertSame(['ASET', 'Saldo per Kategori Akun'], [$tree['sections'][0]['label'], $tree['title']]);
        $this->assertSame('30700.00', $this->row($tree, '4101')['amounts']['current']); // credit sale + JKT sale; the reversed 777 nets out
        $this->assertSame('2026-01-01', $statements->categoryTree(null, '2026-12-31')['columns']['current']['start_date']);
        // Mid-year start: the P&L subtotal is the range, the equity row stays fiscal year to date (distinct keys).
        $half = $statements->categoryTree('2026-07-01', '2026-12-31');
        $this->assertSame($statements->profitOrLoss('2026-07-01', '2026-12-31')['totals']['laba_tahun_berjalan']['current'], $this->row($half, 'laba_periode_berjalan')['amounts']['current']);
        $this->assertSame($statements->financialPosition('2026-12-31')['totals']['total_ekuitas']['current'], $half['totals']['total_ekuitas']['current']);
        $this->assertCount(1, array_filter($half['rows'], fn ($row) => ($row['key'] ?? null) === 'laba_tahun_berjalan'));
        // Zero accounts and empty categories are left out unless include_zero.
        $this->assertGreaterThan(count($tree['rows']), count($statements->categoryTree('2026-01-01', '2026-12-31', [], true)['rows']));
    }

    public function test_category_tree_reads_the_daily_balance_table_and_http_exports(): void
    {
        $this->getJson('/api/accounting/statements/category-tree?end_date=2026-12-31')->assertOk()
            ->assertJsonPath('data.statement', 'category_tree')->assertJsonPath('data.sections.0.key', 'aset')
            ->assertJsonPath('data.checks.is_balanced.current', true);
        $this->getJson('/api/accounting/statements/category-tree?start_date=2027-01-01&end_date=2026-12-31')->assertStatus(422)->assertJsonValidationErrors('start_date');

        $csv = $this->get('/api/accounting/statements/category-tree?start_date=2026-01-01&end_date=2026-12-31&format=csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('Periode Berjalan', strtok($csv, "\n"));
        $this->assertStringContainsString('JUMLAH ASET', $csv);

        // Last: tampering unbalances the ledger. The tree reads the daily table like the statements.
        \Illuminate\Support\Facades\DB::table('acc_daily_balances')->where('account_id', $this->id('4101'))
            ->where('balance_date', '2026-01-10')->update(['credit' => 30001]);
        $this->assertSame('30001.00', $this->row(app(StatementService::class)->categoryTree('2026-01-01', '2026-01-31'), '4101')['amounts']['current']);
    }

    public function test_category_tree_classifies_accounts_like_the_statements(): void
    {
        // A legacy account without account_type is an asset in the statements, whatever its category says.
        \Illuminate\Support\Facades\DB::table('acc_accounts')->where('id', $this->id('7101'))->update(['account_type' => null]);
        $statements = app(StatementService::class);
        $tree = $statements->categoryTree('2026-01-01', '2026-12-31');
        $position = $statements->financialPosition('2026-12-31');

        foreach (['total_aset', 'total_liabilitas', 'total_ekuitas'] as $key) {
            $this->assertSame($position['totals'][$key]['current'], $tree['totals'][$key]['current'], $key);
        }
        $this->assertSame($statements->profitOrLoss('2026-01-01', '2026-12-31')['totals']['laba_tahun_berjalan']['current'], $tree['totals']['laba_periode_berjalan']['current']);
        $aset = json_encode($tree['sections'][0]);
        $this->assertStringContainsString($this->id('7101'), $aset); // under its (revenue) category, inside the aset section
        $this->assertStringNotContainsString($this->id('7101'), json_encode($tree['sections'][3]));
    }
}
