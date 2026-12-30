<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\LaravelAccounting\Database\Seeders\AccountingSeeder;
use ESolution\LaravelAccounting\Enums\FiscalGroup;
use ESolution\LaravelAccounting\Exceptions\PeriodLockedException;
use ESolution\LaravelAccounting\Exceptions\StructureLockedException;
use ESolution\LaravelAccounting\Facades\Accounting;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\FixedAsset;
use ESolution\LaravelAccounting\Models\FixedAssetCategory;
use ESolution\LaravelAccounting\Models\FixedAssetDepreciation;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Models\AuditLog;
use ESolution\LaravelAccounting\Services\FixedAssetService;
use ESolution\LaravelAccounting\Support\FixedAssets\DepreciationCalculator;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Fixed assets (5.1 G5a): hand-computed schedules per PMK 72/2023 group, monthly run, disposal, deferred-tax feed. */
class FixedAssetsTest extends TestCase
{
    use RefreshDatabase;

    private FixedAssetService $fa;

    protected function setUp(): void
    {
        parent::setUp();
        (new AccountingSeeder)->withOptions(['industry' => 'dagang', 'entity' => 'pt', 'tier' => 'sak_ep', 'locale' => 'id'])->run();
        $this->fa = Accounting::fixedAssets();
    }

    private function id(string $code): string
    {
        return (string) Account::query()->where('code', $code)->value('id');
    }

    /** [account code => [debit, credit]] of a journal. */
    private function lines(JournalEntry $journal): array
    {
        $result = [];
        foreach ($journal->details()->get() as $detail) {
            $code = Account::query()->whereKey($detail->account_id)->value('code');
            $result[$code] = [bcadd($result[$code][0] ?? '0', (string) $detail->debit, 2), bcadd($result[$code][1] ?? '0', (string) $detail->credit, 2)];
        }
        ksort($result, SORT_STRING);

        return $result;
    }

    private function vehicles(array $overrides = []): FixedAssetCategory
    {
        return $this->fa->saveCategory($overrides + [
            'code' => 'KEND', 'name' => 'Kendaraan', 'method' => 'straight_line', 'useful_life_months' => 60,
            'fiscal_group' => 'bukan_bangunan_2', 'asset_account_id' => $this->id('120103'), 'accumulated_account_id' => $this->id('120203'),
        ]);
    }

    private function car(array $overrides = []): FixedAsset
    {
        return $this->fa->saveAsset($overrides + ['category_id' => $this->vehicles()->id, 'code' => 'AT-001', 'name' => 'Mobil Box', 'acquisition_date' => '2026-01-10', 'cost' => '120000000']);
    }

    private function sum(array $schedule, string $from, string $to): string
    {
        $total = '0';
        foreach ($schedule as $period => $amount) {
            $total = $period >= $from && $period <= $to ? bcadd($total, $amount, 2) : $total;
        }

        return bcadd($total, '0', 2);
    }

    // ---- Calculator: hand-computed fiscal schedules, cost 100.000.000 acquired April 2026, calendar fiscal year ----

    public static function straightLineGroups(): array
    {
        // first fiscal year = 9 months (Apr-Dec): rate x 9/12
        return [
            'kelompok 1 (4 th, 25%)' => ['bukan_bangunan_1', '18750000.00', 48],
            'kelompok 2 (8 th, 12,5%)' => ['bukan_bangunan_2', '9375000.00', 96],
            'kelompok 3 (16 th, 6,25%)' => ['bukan_bangunan_3', '4687500.00', 192],
            'kelompok 4 (20 th, 5%)' => ['bukan_bangunan_4', '3750000.00', 240],
            'bangunan permanen (20 th, 5%)' => ['bangunan_permanen', '3750000.00', 240],
            'bangunan tidak permanen (10 th, 10%)' => ['bangunan_tidak_permanen', '7500000.00', 120],
            'takberwujud kelompok 1' => ['takberwujud_1', '18750000.00', 48],
            'takberwujud kelompok 4' => ['takberwujud_4', '3750000.00', 240],
            'tanah (tidak disusutkan)' => ['tanah', '0.00', 0],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('straightLineGroups')]
    public function test_fiscal_straight_line_per_group(string $group, string $firstYear, int $months): void
    {
        $enum = FiscalGroup::from($group);
        $schedule = DepreciationCalculator::schedule('100000000.00', '0', $enum->depreciable() ? 'straight_line' : 'none', $enum->usefulLifeMonths(), Carbon::parse('2026-04-15'));

        $this->assertSame($months, count($schedule));
        $this->assertSame($firstYear, $this->sum($schedule, '2026-01', '2026-12'));
        if ($months > 0) {
            $this->assertSame('100000000.00', $this->sum($schedule, '0000-00', '9999-99'));
            $this->assertSame('2026-04', array_key_first($schedule));
        }
    }

    public function test_fiscal_declining_balance_kelompok_1_hand_computed(): void
    {
        // 50%: 2026 100jt x 50% x 9/12 = 37.500.000; 2027 31.250.000; 2028 15.625.000; 2029 7.812.500;
        // 2030 (3 months) 7.812.500 x 50% x 3/12 = 976.562,50 plus the remaining book value at once in March 2030.
        $s = DepreciationCalculator::schedule('100000000.00', '0', 'declining_balance', 48, Carbon::parse('2026-04-15'));

        $this->assertSame(['37500000.00', '31250000.00', '15625000.00', '7812500.00', '7812500.00'], array_map(fn ($y) => $this->sum($s, "{$y}-01", "{$y}-12"), [2026, 2027, 2028, 2029, 2030]));
        $this->assertSame(['4166666.67', '4166666.66', '4166666.67'], [$s['2026-04'], $s['2026-05'], $s['2026-06']]);
        $this->assertSame(['325520.83', '325520.84', '7161458.33'], [$s['2030-01'], $s['2030-02'], $s['2030-03']]);
        $this->assertSame('2030-03', array_key_last($s));
    }

    public function test_fiscal_declining_balance_kelompok_2_to_4_first_year(): void
    {
        foreach (['bukan_bangunan_2' => '18750000.00', 'bukan_bangunan_3' => '9375000.00', 'bukan_bangunan_4' => '7500000.00'] as $group => $firstYear) {
            $s = DepreciationCalculator::schedule('100000000.00', '0', 'declining_balance', FiscalGroup::from($group)->usefulLifeMonths(), Carbon::parse('2026-04-01'));
            $this->assertSame($firstYear, $this->sum($s, '2026-01', '2026-12'), $group);
            $this->assertSame('100000000.00', $this->sum($s, '0000-00', '9999-99'), $group);
        }
    }

    public function test_commercial_straight_line_cumulative_rounding_and_residual(): void
    {
        $s = DepreciationCalculator::schedule('10000000.00', '0', 'straight_line', 36, Carbon::parse('2026-01-20'));
        $this->assertSame(['277777.78', '277777.78', '277777.77'], [$s['2026-01'], $s['2026-02'], $s['2026-03']]);
        $this->assertSame('10000000.00', $this->sum($s, '0000-00', '9999-99'));

        $withResidual = DepreciationCalculator::schedule('10000000.00', '1000000.00', 'declining_balance', 36, Carbon::parse('2026-01-01'));
        $this->assertSame('9000000.00', $this->sum($withResidual, '0000-00', '9999-99'), 'never below the residual');
    }

    public function test_commercial_start_convention_is_configurable(): void
    {
        $asset = $this->car(['acquisition_date' => '2026-01-20']);
        $this->assertSame('2026-01', array_key_first($this->fa->commercialSchedule($asset)));
        config(['accounting.fixed_assets.commercial_convention' => 'next_month']);
        $this->assertSame('2026-02', array_key_first($this->fa->commercialSchedule($asset)));
        config(['accounting.fixed_assets.commercial_convention' => 'mid_month']);
        $this->assertSame('2026-02', array_key_first($this->fa->commercialSchedule($asset)));
        $asset->acquisition_date = Carbon::parse('2026-01-15');
        $this->assertSame('2026-01', array_key_first($this->fa->commercialSchedule($asset)));
        // fiscal always from the month of acquisition
        $this->assertSame('2026-01', array_key_first($this->fa->fiscalSchedule($asset)));
    }

    public function test_permanent_building_may_use_a_longer_actual_life_straight_line_only(): void
    {
        $category = $this->vehicles(['code' => 'BGN', 'name' => 'Bangunan', 'useful_life_months' => 360, 'fiscal_group' => 'bangunan_permanen']);
        $building = $this->fa->saveAsset(['category_id' => $category->id, 'code' => 'BG-1', 'name' => 'Gudang', 'acquisition_date' => '2026-04-01', 'cost' => '100000000', 'fiscal_useful_life_months' => 360]);
        $this->assertSame('2500000.00', $this->sum($this->fa->fiscalSchedule($building), '2026-01', '2026-12'));
        $this->assertSame('straight_line', $building->fiscal_method);

        $this->expectException(ValidationException::class);
        $this->fa->saveAsset(['category_id' => $this->vehicles(['code' => 'X'])->id, 'code' => 'K-9', 'name' => 'Truk', 'acquisition_date' => '2026-04-01', 'cost' => '1000', 'fiscal_useful_life_months' => 200]);
    }

    public function test_buildings_refuse_fiscal_declining_balance(): void
    {
        $this->expectException(ValidationException::class);
        $this->vehicles(['code' => 'BGN', 'fiscal_group' => 'bangunan_tidak_permanen', 'fiscal_method' => 'declining_balance']);
    }

    // ---- Monthly run -------------------------------------------------------------------------------------------

    public function test_run_posts_through_category_accounts_and_roles_and_is_idempotent(): void
    {
        $car = $this->car();
        $result = $this->fa->depreciate('2026-01');

        $this->assertSame('2000000.00', $result['total']);
        $journal = JournalEntry::query()->findOrFail($result['journals'][0]['id']);
        $this->assertSame(['120203' => ['0.00', '2000000.00'], '6206' => ['2000000.00', '0.00']], $this->lines($journal));
        $this->assertSame('2026-01-31', $journal->trx_date->toDateString());
        $this->assertSame(FixedAssetService::DEPRECIATION_SOURCE, $journal->source_type);
        $this->assertSame('2000000.00', (string) FixedAssetDepreciation::query()->where('fixed_asset_id', $car->id)->sole()->amount);

        $again = $this->fa->depreciate('2026-01');
        $this->assertSame([], $again['rows']);
        $this->assertSame(1, JournalEntry::query()->where('source_type', FixedAssetService::DEPRECIATION_SOURCE)->count());

        $dry = $this->fa->depreciate('2026-02', ['dry_run' => true]);
        $this->assertSame('2000000.00', $dry['total']);
        $this->assertSame(1, JournalEntry::query()->where('source_type', FixedAssetService::DEPRECIATION_SOURCE)->count());
    }

    public function test_intangible_assets_amortise_through_the_amortisation_roles(): void
    {
        $category = $this->fa->saveCategory(['code' => 'SW', 'name' => 'Perangkat Lunak', 'useful_life_months' => 48, 'fiscal_group' => 'takberwujud_1']);
        $this->fa->saveAsset(['category_id' => $category->id, 'code' => 'TB-1', 'name' => 'ERP', 'acquisition_date' => '2026-01-05', 'cost' => '48000000']);

        $result = $this->fa->depreciate('2026-01');
        $this->assertSame('amortisation', $result['rows'][0]['kind']);
        $this->assertSame(['1206' => ['0.00', '1000000.00'], '6207' => ['1000000.00', '0.00']], $this->lines(JournalEntry::query()->findOrFail($result['journals'][0]['id'])));
    }

    public function test_one_journal_per_entity_and_branch(): void
    {
        $category = $this->vehicles();
        foreach ([['A', 'PT-1', 'JKT'], ['B', 'PT-1', 'JKT'], ['C', 'PT-1', 'SBY']] as [$code, $entity, $branch]) {
            $this->fa->saveAsset(['category_id' => $category->id, 'code' => $code, 'name' => $code, 'acquisition_date' => '2026-01-01', 'cost' => '6000000', 'entity_id' => $entity, 'branch_id' => $branch]);
        }

        $result = $this->fa->depreciate('2026-01');
        $this->assertCount(2, $result['journals']);
        $this->assertSame(['JKT', 'SBY'], JournalEntry::query()->whereIn('id', array_column($result['journals'], 'id'))->orderBy('branch_id')->pluck('branch_id')->all());
        $this->assertCount(1, $this->fa->depreciate('2026-02', ['branch_id' => 'SBY'])['rows']);
    }

    public function test_run_refuses_a_closed_period(): void
    {
        $this->car();
        Accounting::closing()->closeMonth(2026, 1);

        $this->expectException(PeriodLockedException::class);
        $this->fa->depreciate('2026-01');
    }

    public function test_reversed_depreciation_frees_the_period_for_a_new_run(): void
    {
        $this->car();
        $first = $this->fa->depreciate('2026-01')['journals'][0]['id'];
        Accounting::journal()->reverse($first, 'salah', 'original');

        $this->assertSame(0, FixedAssetDepreciation::query()->count());
        $second = $this->fa->depreciate('2026-01');
        $this->assertNotSame($first, $second['journals'][0]['id']);
        $this->assertStringEndsWith(':v2', (string) JournalEntry::query()->findOrFail($second['journals'][0]['id'])->idempotency_key);
    }

    public function test_opening_period_is_not_posted_but_counts_as_depreciated(): void
    {
        $car = $this->car(['acquisition_date' => '2025-01-01', 'opening_period' => '2025-12']);
        $this->assertSame([], $this->fa->depreciate('2025-06')['rows']);
        $this->assertSame('2000000.00', $this->fa->depreciate('2026-01')['total']);

        $row = $this->fa->register('2026-01-31')['rows'][0];
        $this->assertSame(['26000000.00', '94000000.00'], [$row['accumulated'], $row['book_value']]);
        $this->assertSame($car->code, $row['code']);
    }

    public function test_financial_fields_lock_after_the_first_posting_and_changes_are_audited(): void
    {
        $car = $this->car();
        $this->fa->depreciate('2026-01');

        $this->fa->saveAsset(['name' => 'Mobil Box L300'], $car);
        // accounts fixed at the first posting + the rename
        $this->assertSame(2, AuditLog::query()->where('auditable_id', $car->id)->where('event', 'updated')->count());
        $this->fa->saveAsset(['cost' => '120000000.00'], $car); // unchanged value is fine

        try {
            $this->fa->saveAsset(['cost' => '130000000'], $car);
            $this->fail('cost changed after posting');
        } catch (StructureLockedException $e) {
            $this->assertSame(409, $e::STATUS);
            $this->assertStringContainsString('cost', $e->getMessage());
        }
        $this->expectException(ValidationException::class);
        $this->fa->deleteAsset($car);
    }

    public function test_land_is_never_depreciated_commercially(): void
    {
        $land = $this->fa->saveCategory(['code' => 'TNH', 'name' => 'Tanah', 'fiscal_group' => 'tanah']);
        $this->assertSame('none', $land->method);
        $asset = $this->fa->saveAsset(['category_id' => $land->id, 'code' => 'T-1', 'name' => 'Tanah Gudang', 'acquisition_date' => '2026-01-01', 'cost' => '500000000']);
        $this->assertSame([], $this->fa->commercialSchedule($asset));

        $this->expectException(ValidationException::class);
        $this->fa->saveCategory(['code' => 'TNH2', 'name' => 'Tanah 2', 'fiscal_group' => 'tanah', 'method' => 'straight_line', 'useful_life_months' => 12]);
    }

    public function test_category_accounts_lock_once_an_asset_has_postings(): void
    {
        $car = $this->car();
        $category = $car->category;
        $this->fa->saveCategory(['accumulated_account_id' => $this->id('120205')], $category); // no posting yet: allowed
        $this->fa->saveCategory(['accumulated_account_id' => $this->id('120203')], $category);
        $this->fa->depreciate('2026-01');

        $this->fa->saveCategory(['name' => 'Kendaraan Operasional', 'expense_account_id' => $this->id('6206')], $category->fresh());
        $this->expectException(StructureLockedException::class);
        $this->fa->saveCategory(['accumulated_account_id' => $this->id('120205')], $category->fresh());
    }

    public function test_category_accounts_lock_for_assets_with_opening_accumulated_depreciation(): void
    {
        $car = $this->car(['acquisition_date' => '2025-01-01', 'opening_period' => '2025-12']);
        $this->expectException(StructureLockedException::class);
        $this->fa->saveCategory(['accumulated_account_id' => $this->id('120205')], $car->category);
    }

    public function test_disposal_debits_the_accounts_stored_at_posting_not_the_current_role_mapping(): void
    {
        // category without accounts: roles aset_tetap / akumulasi_penyusutan (120104 / 120204)
        $category = $this->fa->saveCategory(['code' => 'KOM', 'name' => 'Komputer', 'useful_life_months' => 48, 'fiscal_group' => 'bukan_bangunan_1']);
        $pc = $this->fa->saveAsset(['category_id' => $category->id, 'code' => 'K-1', 'name' => 'PC', 'acquisition_date' => '2026-01-01', 'cost' => '4800000']);
        $this->fa->depreciate('2026-01');
        $this->assertSame([$this->id('120104'), $this->id('120204')], [$pc->fresh()->asset_account_id, $pc->fresh()->accumulated_account_id]);

        Accounting::roles()->assign('akumulasi_penyusutan', $this->id('120205'));
        Accounting::roles()->assign('aset_tetap', $this->id('120105'));
        $this->fa->depreciate('2026-02');
        $result = $this->fa->dispose($pc->fresh(), ['disposed_at' => '2026-03-01', 'type' => 'write_off']);

        $this->assertSame(['120104' => ['0.00', '4800000.00'], '120204' => ['200000.00', '0.00'], '8104' => ['4600000.00', '0.00']], $this->lines($result['journal']));
    }

    public function test_reversing_depreciation_of_a_disposed_asset_is_refused_and_changes_nothing(): void
    {
        $car = $this->car();
        $journal = $this->fa->depreciate('2026-01')['journals'][0]['id'];
        $disposal = $this->fa->dispose($car, ['disposed_at' => '2026-02-01', 'type' => 'write_off']);

        try {
            Accounting::journal()->reverse($journal, 'salah', 'original');
            $this->fail('reversal accepted');
        } catch (StructureLockedException $e) {
            $this->assertStringContainsString('AT-001', $e->getMessage());
        }
        $this->assertSame('posted', JournalEntry::query()->findOrFail($journal)->status->value);
        $this->assertSame(1, FixedAssetDepreciation::query()->count());
        $this->assertSame(0, JournalEntry::query()->where('reversal_of_id', $journal)->count());

        // after reversing the disposal the depreciation can be reversed
        Accounting::journal()->reverse($disposal['journal']->id, 'batal', 'original');
        Accounting::journal()->reverse($journal, 'salah', 'original');
        $this->assertSame(0, FixedAssetDepreciation::query()->count());
    }

    // ---- Disposal and deferred-tax feed ------------------------------------------------------------------------

    public function test_sale_books_gain_stops_depreciation_and_feeds_the_fiscal_reconciliation(): void
    {
        $car = $this->car();
        foreach (['2026-01', '2026-02', '2026-03'] as $period) {
            $this->fa->depreciate($period);
        }
        $bank = Accounting::roles()->resolve('bank');

        // register: commercial 3 x 2.000.000; fiscal kelompok 2 garis lurus 120jt / 96 = 1.250.000 x 3
        $row = $this->fa->register('2026-03-31')['rows'][0];
        $this->assertSame(['6000000.00', '114000000.00', '3750000.00', '116250000.00', '-2250000.00'], [$row['accumulated'], $row['book_value'], $row['fiscal_accumulated'], $row['fiscal_book_value'], $row['temporary_difference']]);

        $result = $this->fa->dispose($car, ['disposed_at' => '2026-04-15', 'type' => 'sale', 'proceeds' => '115000000', 'proceeds_account_id' => $bank]);
        $bankCode = Account::query()->whereKey($bank)->value('code');
        $this->assertSame(['114000000.00', '1000000.00'], [$result['book_value'], $result['gain_loss']]);
        $this->assertSame('110103', $bankCode);
        $this->assertSame([
            '110103' => ['115000000.00', '0.00'], '120103' => ['0.00', '120000000.00'], '120203' => ['6000000.00', '0.00'], '7103' => ['0.00', '1000000.00'],
        ], $this->lines($result['journal']));
        $this->assertSame(FixedAsset::STATUS_DISPOSED, $car->fresh()->status);
        $this->assertSame([], $this->fa->depreciate('2026-04')['rows']);
        $this->assertSame([], $this->fa->register('2026-04-30')['rows']);

        // 2026: commercial 6.000.000, fiscal 4 x 1.250.000 (incl. the disposal month), disposal 5.000.000 - 6.000.000
        $timing = Accounting::taxReports()->fiscalReconciliation(2026)['beda_waktu_aset_tetap'];
        $this->assertSame(['commercial_depreciation' => '6000000.00', 'fiscal_depreciation' => '5000000.00', 'disposal_difference' => '-1000000.00', 'koreksi' => '0.00'], $timing['totals']);

        // reversing the disposal reactivates the asset
        Accounting::journal()->reverse($result['journal']->id, 'batal jual', 'original');
        $this->assertSame(FixedAsset::STATUS_ACTIVE, $car->fresh()->status);
    }

    public function test_write_off_books_the_book_value_as_loss(): void
    {
        $car = $this->car();
        $this->fa->depreciate('2026-01');
        $result = $this->fa->dispose($car, ['disposed_at' => '2026-02-01', 'type' => 'write_off']);

        $this->assertSame(['120103' => ['0.00', '120000000.00'], '120203' => ['2000000.00', '0.00'], '8104' => ['118000000.00', '0.00']], $this->lines($result['journal']));
    }

    public function test_disposal_refuses_unposted_earlier_months_and_postings_after_it(): void
    {
        $car = $this->car();
        $this->fa->depreciate('2026-01');
        try {
            $this->fa->dispose($car, ['disposed_at' => '2026-03-10', 'type' => 'write_off']);
            $this->fail('missing 2026-02 accepted');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('2026-02', $e->errors()['disposed_at'][0]);
        }
        $this->expectException(ValidationException::class);
        $this->fa->dispose($car, ['disposed_at' => '2026-01-20', 'type' => 'write_off']);
    }

    public function test_annual_timing_difference_without_disposal(): void
    {
        $this->car();
        foreach (range(1, 12) as $m) {
            $this->fa->depreciate(sprintf('2026-%02d', $m));
        }
        $totals = $this->fa->annualDifferences(2026)['totals'];
        // 24.000.000 commercial (60 months) - 15.000.000 fiscal (kelompok 2) = koreksi positif 9.000.000
        $this->assertSame(['24000000.00', '15000000.00', '0.00', '9000000.00'], array_values($totals));
    }

    // ---- HTTP, command, tenancy --------------------------------------------------------------------------------

    public function test_http_flow_and_permissions(): void
    {
        $category = $this->postJson('/api/accounting/fixed-asset-categories', ['code' => 'KOM', 'name' => 'Komputer', 'useful_life_months' => 48, 'fiscal_group' => 'bukan_bangunan_1'])->assertCreated()->json('data');
        $asset = $this->postJson('/api/accounting/fixed-assets', ['category_id' => $category['id'], 'code' => 'K-1', 'name' => 'Laptop', 'acquisition_date' => '2026-01-02', 'cost' => '24000000'])->assertCreated()->json('data');
        $this->assertSame(['24000000.00', '2026-01-02', 'straight_line', 48], [$asset['cost'], $asset['acquisition_date'], $asset['method'], $asset['useful_life_months']]);

        $this->postJson('/api/accounting/fixed-assets/depreciate', ['period' => '2026-01'])->assertOk()->assertJsonPath('data.total', '500000.00');
        $this->postJson('/api/accounting/fixed-assets/depreciate', ['period' => '2026-13'])->assertUnprocessable();
        $this->getJson("/api/accounting/fixed-assets/{$asset['id']}")->assertOk()->assertJsonPath('data.rows.0.status', 'posted')->assertJsonPath('data.rows.0.fiscal_depreciation', '500000.00');
        $this->getJson('/api/accounting/fixed-assets/register?as_of=2026-01-31')->assertOk()->assertJsonPath('data.rows.0.book_value', '23500000.00');
        $this->deleteJson("/api/accounting/fixed-asset-categories/{$category['id']}")->assertUnprocessable();

        $this->grantAllAbilities = false;
        $granted = ['Accounting.FixedAssets.View'];
        Gate::before(fn ($user, string $ability) => str_starts_with($ability, 'Accounting.') ? in_array($ability, $granted, true) : null);
        $this->getJson('/api/accounting/fixed-assets')->assertOk();
        $this->postJson('/api/accounting/fixed-assets/depreciate', ['period' => '2026-02'])->assertForbidden();
        $this->postJson("/api/accounting/fixed-assets/{$asset['id']}/dispose", ['disposed_at' => '2026-02-01', 'type' => 'write_off'])->assertForbidden();
        $this->postJson('/api/accounting/fixed-assets', [])->assertForbidden();
    }

    public function test_command_runs_and_dry_run_posts_nothing(): void
    {
        $this->car();
        $this->artisan('accounting:depreciate', ['--period' => '2026-01', '--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, FixedAssetDepreciation::query()->count());
        $this->artisan('accounting:depreciate', ['--period' => '2026-01'])->assertSuccessful();
        $this->assertSame(1, FixedAssetDepreciation::query()->count());
        $this->artisan('accounting:depreciate', ['--period' => 'x'])->assertFailed();
    }

    public function test_column_tenancy_scopes_assets_and_runs(): void
    {
        config(['accounting.tenancy.mode' => 'column']);
        $resolver = app(TenantResolver::class);
        foreach (['t-a', 't-b'] as $tenant) {
            $resolver->runAs($tenant, fn () => (new AccountingSeeder)->withOptions(['industry' => 'dagang', 'entity' => 'pt', 'tier' => 'sak_ep', 'locale' => 'id'])->run());
        }
        $resolver->runAs('t-a', fn () => $this->car());

        $this->assertSame([], $resolver->runAs('t-b', fn () => $this->fa->depreciate('2026-01')['rows']));
        $this->assertSame('2000000.00', $resolver->runAs('t-a', fn () => $this->fa->depreciate('2026-01')['total']));
        // same code is free in another tenant
        $this->assertSame('AT-001', $resolver->runAs('t-b', fn () => $this->car()->code));
    }
}
