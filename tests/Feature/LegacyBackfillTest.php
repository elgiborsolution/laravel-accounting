<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Services\JournalService;
use ESolution\LaravelAccounting\Services\StatementService;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The 5.0 backfill migration on a 4.x-shaped database (old seed incl. pre-5.0 names, customised rows). */
class LegacyBackfillTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['AccountCategorySeeder', 'ServiceSeeder'] as $seeder) {
            $this->artisan('db:seed', ['--class' => 'ESolution\\LaravelAccounting\\Database\\Seeders\\'.$seeder]);
        }
        // 4.x state: no category defaults, accounts written without any 5.0 attribute.
        DB::table('acc_account_categories')->update(['account_defaults' => null]);
        $categories = DB::table('acc_account_categories')->pluck('id', 'category_code');
        $rows = require dirname(__DIR__, 2).'/database/seeders/data/id/accounts.php';
        $rows[] = ['category_code' => 'OTHER_REVENUE', 'code' => '4999', 'name' => 'Pendapatan Potongan Pembelian'];
        $rename = ['3101' => 'Laba Ditahan', '5701' => 'Retur Penjualan Toko', '3000' => 'Modal Pemilik'];
        foreach ($rows as $row) {
            DB::table('acc_accounts')->insert([
                'id' => (string) Str::uuid(), 'category_id' => $categories[$row['category_code']], 'code' => $row['code'],
                'name' => $rename[$row['code']] ?? $row['name'], 'is_postable' => true, 'status' => true,
            ]);
        }

        (require dirname(__DIR__, 2).'/database/migrations/accounting/2026_12_30_000017_add_coa_attributes_to_acc_accounts_table.php')->up();
    }

    private function account(string $code): Account
    {
        return Account::where('code', $code)->firstOrFail();
    }

    public function test_classifies_from_category_defaults_and_seed_rows_only(): void
    {
        $expect = [
            '1000' => ['asset', 'cash', 'lancar', false],
            '1101' => ['asset', 'receivables', 'lancar', false],
            '1201' => ['asset', 'inventories', 'lancar', false],
            '1301' => ['asset', 'prepayments', 'lancar', false],
            '1230' => ['asset', 'fixed_assets', 'tidak_lancar', false],
            '1251' => ['asset', 'depreciation', 'tidak_lancar', true],
            '1502' => ['asset', 'depreciation', 'tidak_lancar', true],
            '1601' => ['asset', 'vat', 'lancar', false],
            '2200' => ['liability', 'borrowings', 'tidak_lancar', false],
            '3101' => ['equity', 'retained_earnings', null, false],  // pre-5.0 seed name "Laba Ditahan"
            '3020' => ['equity', 'dividends', null, true],
            '5601' => ['revenue', 'revenue', null, true],
            '5701' => ['other_income', 'other_income', null, false], // customised name: left for coa:migrate
            '4999' => ['other_income', 'other_income', null, false], // "Potongan" in a custom name is not contra
            '5001' => ['cost_of_revenue', 'cost_of_revenue', null, false],
        ];
        foreach ($expect as $code => [$type, $tag, $class, $contra]) {
            $account = $this->account($code);
            $this->assertSame([$type, $tag, $class, $contra], [$account->account_type, $account->cash_flow_tag, $account->current_class, $account->is_contra], $code);
        }
        $this->assertSame('debit', $this->account('3020')->normal_balance);
        $this->assertSame('credit', $this->account('4999')->normal_balance);
        $this->assertFalse($this->account('3201')->oci_recycle);
        $this->assertNotNull(DB::table('acc_account_categories')->where('category_code', 'FIXED_ASSET')->value('account_defaults'));
    }

    public function test_statements_on_the_migrated_chart(): void
    {
        $post = fn (string $d, string $c, int $amount, string $date) => app(JournalService::class)->journalManual(['trx_date' => $date, 'details' => [
            ['account_id' => $this->account($d)->id, 'type' => 'D', 'amount' => $amount],
            ['account_id' => $this->account($c)->id, 'type' => 'K', 'amount' => $amount],
        ]]);
        $post('1010', '3000', 10000, '2026-01-02');
        $post('1101', '4001', 3000, '2026-01-10');
        $post('5601', '1101', 200, '2026-01-11');
        $post('1230', '1010', 4000, '2026-01-12');
        $post('5401', '1251', 100, '2026-01-31');
        $post('3020', '1010', 500, '2026-01-31');

        $service = app(StatementService::class);
        $this->assertTrue($service->financialPosition('2026-01-31')['checks']['is_balanced']['current']);
        $this->assertSame('2800.00', $service->profitOrLoss('2026-01-01', '2026-01-31')['totals']['total_pendapatan']['current']);

        $equity = $service->changesInEquity('2026-01-01', '2026-01-31');
        $this->assertTrue($equity['checks']['matches_financial_position']['current']);
        $rows = collect($equity['rows'])->keyBy('key');
        $this->assertSame('-500.00', $rows['dividen']['amounts']['current']['saldo_laba']);
        $this->assertSame('10000.00', $rows['setoran_modal']['amounts']['current']['modal']);

        $cash = $service->cashFlow('2026-01-01', '2026-01-31');
        $this->assertTrue($cash['checks']['is_reconciled']['current']);
        $this->assertSame('100.00', collect($cash['rows'])->firstWhere('key', 'depreciation')['amounts']['current']);
    }
}
