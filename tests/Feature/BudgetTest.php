<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Database\Seeders\AccountingSeeder;
use ESolution\LaravelAccounting\Enums\BudgetStatus;
use ESolution\LaravelAccounting\Exceptions\BudgetNotEditableException;
use ESolution\LaravelAccounting\Facades\Accounting;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\AuditLog;
use ESolution\LaravelAccounting\Models\Budget;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** 5.1 G5c: budgets (Anggaran) lifecycle, spreading, copy, CSV, Laporan Anggaran vs Realisasi, API permissions. */
class BudgetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        (new AccountingSeeder)->withOptions(['industry' => 'dagang', 'entity' => 'pt', 'tier' => 'sak_ep', 'locale' => 'id'])->run();
    }

    private function book(string $date, string $debit, string $credit, string $amount, array $line = []): void
    {
        Accounting::journal()->journalManual(['trx_date' => $date, 'details' => [
            ['account_code' => $debit, 'type' => 'D', 'amount' => $amount] + $line,
            ['account_code' => $credit, 'type' => 'K', 'amount' => $amount] + $line,
        ]]);
    }

    private function budget(array $extra = []): Budget
    {
        return Accounting::budgets()->create($extra + ['fiscal_year' => 2026, 'name' => 'Anggaran 2026', 'lines' => [
            ['account_code' => '4101', 'annual' => '12000000'],
            ['account_code' => '6201', 'amounts' => array_fill(0, 12, '500000')],
        ]]);
    }

    public function test_spreading_even_and_pattern_with_remainder_in_last_month(): void
    {
        $budget = Accounting::budgets()->create(['fiscal_year' => 2026, 'name' => 'Spread', 'lines' => [
            ['account_code' => '4101', 'annual' => '1000000'],
            ['account_code' => '6201', 'annual' => '1000', 'spread' => 'pattern', 'pattern' => [1, 1, 1, 0, 0, 0, 0, 0, 0, 0, 0, 0]],
        ]]);

        $revenue = $budget->lines->where('account_id', Account::where('code', '4101')->value('id'))->sortBy('period')->pluck('amount')->values()->all();
        $this->assertSame(array_merge(array_fill(0, 11, '83333.33'), ['83333.37']), $revenue);
        $salaries = $budget->lines->where('account_id', Account::where('code', '6201')->value('id'))->sortBy('period')->pluck('amount', 'period')->all();
        $this->assertSame([1 => '333.33', 2 => '333.33', 3 => '333.34'], $salaries, 'zero-weight months are not stored');
        $this->assertSame([1, BudgetStatus::DRAFT], [$budget->version, $budget->status]);

        try {
            Accounting::budgets()->create(['fiscal_year' => 2026, 'name' => 'Bad', 'lines' => [
                ['account_code' => '4', 'annual' => '1'],                                 // header category code, not an account
                ['account_code' => '6201', 'amounts' => [1, 2, 3]],
                ['account_code' => '4101', 'annual' => '1', 'spread' => 'pattern', 'pattern' => array_fill(0, 12, 0)],
            ]]);
            $this->fail('invalid lines accepted');
        } catch (ValidationException $e) {
            $this->assertSame(['lines.0', 'lines.1', 'lines.2'], array_keys($e->errors()));
        }
        $this->assertSame(1, Budget::count(), 'nothing written on a validation error');
    }

    public function test_budget_vs_actual_report_month_ytd_variance_and_unbudgeted(): void
    {
        $budget = $this->budget();
        $this->book('2026-01-10', '110103', '4101', '1200000');
        $this->book('2026-02-10', '110103', '4101', '900000');
        $this->book('2026-01-25', '6201', '110103', '450000');
        $this->book('2026-02-25', '6201', '110103', '600000');
        $this->book('2026-02-26', '6214', '110103', '10000');      // no budget line
        $this->book('2026-03-01', '110103', '4101', '5000000');    // after the period

        $report = Accounting::budgets()->report($budget->id, 2);
        $rows = collect($report['rows'])->keyBy('code');

        $this->assertSame(['1000000.00', '900000.00', '-100000.00', '-10.00'], [$rows['4101']['budget_period'], $rows['4101']['actual_period'], $rows['4101']['variance_period'], $rows['4101']['variance_period_percent']]);
        $this->assertSame(['2000000.00', '2100000.00', '100000.00', '5.00', true], [$rows['4101']['budget_ytd'], $rows['4101']['actual_ytd'], $rows['4101']['variance_ytd'], $rows['4101']['variance_ytd_percent'], $rows['4101']['favourable']]);
        $this->assertSame(['1000000.00', '1050000.00', '50000.00', '5.00', false], [$rows['6201']['budget_ytd'], $rows['6201']['actual_ytd'], $rows['6201']['variance_ytd'], $rows['6201']['variance_ytd_percent'], $rows['6201']['favourable']]);
        $this->assertSame(['0.00', '10000.00', null], [$rows['6214']['budget_ytd'], $rows['6214']['actual_ytd'], $rows['6214']['variance_ytd_percent']]);
        $this->assertSame('12000000.00', $rows['4101']['budget_annual']);
        $this->assertSame(['1000000.00', '1040000.00', '40000.00', '4.00'], array_values(array_intersect_key($report['totals']['laba_rugi'], array_flip(['budget_ytd', 'actual_ytd', 'variance_ytd', 'variance_ytd_percent']))));
        $this->assertSame('Laporan Anggaran vs Realisasi', $report['title']);
    }

    public function test_dimensioned_lines_get_exact_actuals_and_the_rest_goes_to_the_plain_or_remainder_row(): void
    {
        $this->book('2026-01-05', '6201', '110103', '70000');
        $this->book('2026-01-06', '6201', '110103', '40000', ['project_id' => 'P1']);
        $this->book('2026-01-07', '6201', '110103', '30000', ['project_id' => 'P2']);

        // Mixed: undimensioned line + P1 line. P1 is not counted twice; P2 lands on the undimensioned line.
        $mixed = Accounting::budgets()->create(['fiscal_year' => 2026, 'name' => 'Mixed', 'lines' => [
            ['account_code' => '6201', 'annual' => '1200000'],
            ['account_code' => '6201', 'project_id' => 'P1', 'amounts' => array_fill(0, 12, '50000')],
        ]]);
        $report = Accounting::budgets()->report($mixed->id, 1);
        $this->assertSame([[null, '100000.00', false], ['P1', '40000.00', false]], array_map(fn ($r) => [$r['project_id'], $r['actual_period'], $r['is_remainder']], $report['rows']));
        $this->assertSame(['150000.00', '140000.00'], [$report['totals']['expense']['budget_period'], $report['totals']['expense']['actual_period']]);
        $this->assertSame('-140000.00', $report['totals']['laba_rugi']['actual_period'], 'equals the profit or loss');

        // P1 only: other projects' actuals are not dropped, they show on a remainder row.
        $p1 = Accounting::budgets()->create(['fiscal_year' => 2026, 'name' => 'P1 only', 'lines' => [
            ['account_code' => '6201', 'project_id' => 'P1', 'amounts' => array_fill(0, 12, '50000')],
        ]]);
        $rows = Accounting::budgets()->report($p1->id, 1)['rows'];
        $this->assertSame([[null, '0.00', '100000.00', true], ['P1', '50000.00', '40000.00', false]], array_map(fn ($r) => [$r['project_id'], $r['budget_period'], $r['actual_period'], $r['is_remainder']], $rows));
    }

    public function test_overlapping_dimension_lines_on_one_account_are_refused(): void
    {
        $line = fn (?string $p, ?string $c, string $code = '6201') => ['account_code' => $code, 'project_id' => $p, 'cost_center_id' => $c, 'annual' => '120000'];
        foreach ([[['P1', 'C1'], ['P1', null]], [['P1', null], [null, 'C1']], [[null, 'C1'], ['P2', 'C1']]] as [$a, $b]) {
            try {
                Accounting::budgets()->create(['fiscal_year' => 2026, 'name' => 'Overlap', 'lines' => [$line(...$a), $line(...$b)]]);
                $this->fail('overlap accepted: '.json_encode([$a, $b]));
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('lines.1', $e->errors());
            }
        }

        // Disjoint combinations, the plain line and the same combination on another account are fine.
        $ok = Accounting::budgets()->create(['fiscal_year' => 2026, 'name' => 'Disjoint', 'lines' => [
            $line(null, null), $line('P1', 'C1'), $line('P1', 'C2'), $line('P2', null), $line('P1', null, '6202'),
        ]]);
        $this->assertSame(5 * 12, $ok->lines()->count());
    }

    public function test_versions_are_per_entity_and_branch(): void
    {
        $budgets = Accounting::budgets();
        $a = $budgets->create(['fiscal_year' => 2026, 'name' => 'Operasional', 'entity_id' => 'PT-A']);
        $b = $budgets->create(['fiscal_year' => 2026, 'name' => 'Operasional', 'entity_id' => 'PT-B']);
        $none = $budgets->create(['fiscal_year' => 2026, 'name' => 'Operasional']);
        $a2 = $budgets->create(['fiscal_year' => 2026, 'name' => 'Operasional', 'entity_id' => 'PT-A']);
        $none2 = $budgets->create(['fiscal_year' => 2026, 'name' => 'Operasional']);
        $this->assertSame([1, 1, 1, 2, 2], [$a->version, $b->version, $none->version, $a2->version, $none2->version]);
        $this->assertNull($none->fresh()->entity_id);
    }

    public function test_lifecycle_versions_and_copies(): void
    {
        $budget = $this->budget();
        $budgets = Accounting::budgets();

        $budgets->approve($budget->id, '7');
        // 5.3: no explicit user -> the Accounting::actingAs() key.
        $other = $this->budget(['name' => 'Anggaran B']);
        $this->assertSame('job:budget', Accounting::actingAs('job:budget', fn () => $budgets->approve($other->id))->approved_by);
        try {
            $budgets->replaceLines($budget->id, []);
            $this->fail('approved budget edited');
        } catch (BudgetNotEditableException $e) {
            $this->assertSame(409, $e->status());
        }
        $locked = $budgets->lock($budget->id);
        $this->assertSame([BudgetStatus::LOCKED, '7'], [$locked->status, $locked->approved_by]);
        $this->expectExceptionOnDelete($budget->id);

        // Same year and name = next version; +10%.
        $v2 = $budgets->copyFromBudget($budget->id, ['fiscal_year' => 2026, 'name' => 'Anggaran 2026', 'adjust_percent' => 10]);
        $this->assertSame([2, BudgetStatus::DRAFT], [$v2->version, $v2->status]);
        $this->assertSame('13200000.00', $budgets->report($v2->id)['rows'][0]['budget_annual']);

        // From actuals of 2026 into 2027 (+5%); closing journals are excluded, P&L only.
        $this->book('2026-03-10', '110103', '4101', '1000000');
        $fromActuals = $budgets->copyFromActuals(2026, ['fiscal_year' => 2027, 'name' => 'Anggaran 2027', 'adjust_percent' => 5]);
        $this->assertSame([['4101', 3, '1050000.00']], $fromActuals->lines->map(fn ($l) => [Account::find($l->account_id)->code, $l->period, $l->amount])->all());

        $this->assertTrue(AuditLog::where('auditable_type', (new Budget)->getMorphClass())->where('event', 'updated')->exists(), 'status changes are audited');
    }

    private function expectExceptionOnDelete(string $id): void
    {
        try {
            Accounting::budgets()->delete($id);
            $this->fail('locked budget deleted');
        } catch (BudgetNotEditableException) {
            $this->assertNotNull(Budget::find($id));
        }
    }

    public function test_api_crud_csv_roundtrip_report_csv_and_permissions(): void
    {
        $id = $this->postJson('/api/accounting/budgets', ['fiscal_year' => 2026, 'name' => 'API', 'lines' => [
            ['account_code' => '6201', 'project_id' => 'P1', 'amounts' => array_fill(0, 12, 100)],
        ]])->assertCreated()->json('data.id');

        $csv = $this->get("/api/accounting/budgets/{$id}/export")->assertOk()->streamedContent();
        $this->assertStringContainsString('account_code,project_id,cost_center_id,m01', $csv);
        $this->assertStringContainsString('6201,P1,,100.00', $csv);

        $file = UploadedFile::fake()->createWithContent('b.csv', "account_code,project_id,m01,m12\n4101,,1000,2000\n6201,P1,50,\n");
        $this->post("/api/accounting/budgets/{$id}/import", ['file' => $file], ['Accept' => 'application/json'])->assertOk()->assertJsonCount(3, 'data.lines');
        $bad = UploadedFile::fake()->createWithContent('b.csv', "account_code,m01\n4101,1.000.000\n");
        $this->post("/api/accounting/budgets/{$id}/import", ['file' => $bad], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors('lines.2');

        $this->book('2026-01-05', '6201', '110103', '40', ['project_id' => 'P1']);
        $this->book('2026-01-05', '6201', '110103', '999');        // other project: not in the P1 line
        $this->getJson("/api/accounting/budgets/{$id}/report?period=1")->assertOk()
            ->assertJsonPath('data.rows.1.is_remainder', true)->assertJsonPath('data.rows.1.actual_period', '999.00')
            ->assertJsonPath('data.rows.2.project_id', 'P1')->assertJsonPath('data.rows.2.actual_period', '40.00')->assertJsonPath('data.rows.2.variance_period', '-10.00');
        $report = $this->get("/api/accounting/budgets/{$id}/report?period=1&format=csv")->assertOk()->streamedContent();
        $this->assertStringContainsString('Anggaran Bulan Ini', $report);

        $this->putJson("/api/accounting/budgets/{$id}", ['name' => 'API renamed'])->assertOk()->assertJsonPath('data.name', 'API renamed');
        $this->postJson("/api/accounting/budgets/{$id}/approve")->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.approved_by', '1');
        $this->putJson("/api/accounting/budgets/{$id}/lines", ['lines' => []])->assertStatus(409)->assertJsonPath('code', 'BUDGET_STATUS_INVALID');
        $this->postJson('/api/accounting/budgets/copy', ['source' => 'budget', 'source_budget_id' => $id, 'fiscal_year' => 2026, 'name' => 'API renamed'])
            ->assertCreated()->assertJsonPath('data.version', 2);

        $this->grantAllAbilities = false;
        Gate::define('Accounting.Budgets.View', fn () => true);
        $this->getJson('/api/accounting/budgets?fiscal_year=2026')->assertOk()->assertJsonCount(2, 'data');
        $this->postJson("/api/accounting/budgets/{$id}/lock")->assertForbidden();
        $this->deleteJson("/api/accounting/budgets/{$id}")->assertForbidden();
    }
}
