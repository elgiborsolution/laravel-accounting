<?php

namespace ESolution\LaravelAccounting\Http\Controllers\Api;

use Dedoc\Scramble\Attributes\Response;
use ESolution\LaravelAccounting\Enums\BudgetStatus;
use ESolution\LaravelAccounting\Http\Concerns\StreamsCsv;
use ESolution\LaravelAccounting\Http\Controllers\BaseController;
use ESolution\LaravelAccounting\Models\Budget;
use ESolution\LaravelAccounting\Services\BudgetService;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Budgets (Anggaran, 5.1): header per fiscal year (+ entity / branch, name, version, status draft -> approved ->
 * locked), monthly lines per account x optional project / cost centre, copy from a budget or prior-year actuals,
 * CSV import / export and the Laporan Anggaran vs Realisasi. Only drafts are edited or deleted (409 otherwise).
 */
class BudgetController extends BaseController
{
    use StreamsCsv;

    public function __construct(protected BudgetService $budgets) {}

    /** List budgets (filters fiscal_year, status, name). */
    #[Response(200, type: 'array{status: int, message: string, data: list<Budget>}')]
    public function index(Request $request)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));
        $data = $request->validate([
            'fiscal_year' => 'nullable|integer|min:2000|max:2999',
            'status' => ['nullable', Rule::in(array_column(BudgetStatus::cases(), 'value'))],
            'name' => 'nullable|string|max:255',
        ]);
        $query = Budget::query()->orderByDesc('fiscal_year')->orderBy('name')->orderByDesc('version');
        foreach (['fiscal_year', 'status', 'name'] as $field) {
            if (isset($data[$field])) {
                $query->where($field, $data[$field]);
            }
        }

        return $this->successResponse(Trans::get('budgets.responses.listed'), $query->get());
    }

    /** Show a budget with its lines. */
    #[Response(200, type: 'array{status: int, message: string, data: Budget}')]
    public function show(Request $request, string $id)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));

        return $this->successResponse(Trans::get('budgets.responses.shown'), Budget::query()->with('lines')->findOrFail($id));
    }

    /**
     * Create a draft budget (fiscal_year, name, entity_id?, branch_id?, notes?, lines?). The version is the next one for
     * the year and name. Lines: account_id | account_code, project_id?, cost_center_id?, and `amounts` (12 fiscal months)
     * or `annual` + `spread` (even | pattern with 12 `pattern` weights).
     */
    #[Response(201, type: 'array{status: int, message: string, data: Budget}')]
    public function store(Request $request)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));
        $data = $request->validate($this->headerRules(true) + $this->lineRules());

        return $this->successResponse(Trans::get('budgets.responses.created'), $this->budgets->create($data), 201);
    }

    /** Edit the header of a draft (name, entity_id, branch_id, notes). */
    #[Response(200, type: 'array{status: int, message: string, data: Budget}')]
    public function update(Request $request, string $id)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));

        return $this->successResponse(Trans::get('budgets.responses.updated'), $this->budgets->update($id, $request->validate($this->headerRules(false))));
    }

    /** Replace all lines of a draft. */
    #[Response(200, type: 'array{status: int, message: string, data: Budget}')]
    public function lines(Request $request, string $id)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));
        $data = $request->validate(['lines' => 'present|array|max:20000'] + $this->lineRules());

        return $this->successResponse(Trans::get('budgets.responses.updated'), $this->budgets->replaceLines($id, $data['lines']));
    }

    /** Delete a draft budget. */
    #[Response(200, type: 'array{status: int, message: string, data: null}')]
    public function destroy(Request $request, string $id)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));
        $this->budgets->delete($id);

        return $this->successResponse(Trans::get('budgets.responses.deleted'));
    }

    /** Approve a draft (records approved_by / approved_at). */
    #[Response(200, type: 'array{status: int, message: string, data: Budget}')]
    public function approve(Request $request, string $id)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));
        $user = $request->user()?->getAuthIdentifier();

        return $this->successResponse(Trans::get('budgets.responses.approved'), $this->budgets->approve($id, $user === null ? null : (string) $user));
    }

    /** Lock an approved budget (final; changes need a new version). */
    #[Response(200, type: 'array{status: int, message: string, data: Budget}')]
    public function lock(Request $request, string $id)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));

        return $this->successResponse(Trans::get('budgets.responses.locked'), $this->budgets->lock($id));
    }

    /**
     * New draft copied from a budget (`source` = budget, `source_budget_id`) or from the posted actuals of a fiscal
     * year (`source` = actuals, `source_fiscal_year`, `include_balance_sheet`?), times 1 + adjust_percent / 100.
     */
    #[Response(201, type: 'array{status: int, message: string, data: Budget}')]
    public function copy(Request $request)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));
        $data = $request->validate($this->headerRules(true) + [
            'source' => 'required|in:budget,actuals',
            'source_budget_id' => 'required_if:source,budget|nullable|string|max:64',
            'source_fiscal_year' => 'required_if:source,actuals|nullable|integer|min:2000|max:2999',
            'adjust_percent' => 'nullable|numeric|min:-100|max:1000',
            'include_balance_sheet' => 'nullable|boolean',
        ]);

        $budget = $data['source'] === 'budget'
            ? $this->budgets->copyFromBudget((string) $data['source_budget_id'], $data)
            : $this->budgets->copyFromActuals((int) $data['source_fiscal_year'], $data);

        return $this->successResponse(Trans::get('budgets.responses.created'), $budget, 201);
    }

    /** Replace a draft's lines from a CSV file (columns account_code, project_id, cost_center_id, m01..m12). */
    #[Response(200, type: 'array{status: int, message: string, data: Budget}')]
    public function import(Request $request, string $id)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));
        $request->validate(['file' => 'required|file|mimes:csv,txt|max:10240']);

        return $this->successResponse(Trans::get('budgets.responses.updated'), $this->budgets->importCsv($id, (string) $request->file('file')->getRealPath()));
    }

    /** Download the lines as CSV (same columns as the import). */
    public function export(Request $request, string $id)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));
        $rows = $this->budgets->exportRows($id);

        return $this->streamCsv('anggaran-'.$id.'.csv', BudgetService::CSV_COLUMNS, BudgetService::CSV_COLUMNS, $rows);
    }

    /**
     * Laporan Anggaran vs Realisasi: month `period` (1..12 of the fiscal year, default 12) and year to date, variance
     * amount and %, P&L accounts (+ balance-sheet lines with include_balance_sheet). format=json|csv.
     */
    #[Response(200, type: 'array{status: int, message: string, data: array{report: string, title: string, budget: array<string, mixed>, period: int, period_start: string, period_end: string, ytd_start: string, rows: list<array<string, mixed>>, totals: array<string, array<string, string|null>>}}')]
    public function report(Request $request, string $id)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));
        $data = $request->validate([
            'period' => 'nullable|integer|min:1|max:12',
            'include_balance_sheet' => 'nullable|boolean',
            'format' => 'nullable|in:json,csv',
        ]);
        $report = $this->budgets->report($id, (int) ($data['period'] ?? 12), (bool) ($data['include_balance_sheet'] ?? false));

        if (($data['format'] ?? 'json') !== 'csv') {
            return $this->successResponse($report['title'], $report);
        }

        $columns = ['code', 'account', 'element', 'project_id', 'cost_center_id', 'budget_period', 'actual_period', 'variance_period', 'variance_period_percent', 'budget_ytd', 'actual_ytd', 'variance_ytd', 'variance_ytd_percent', 'budget_annual'];
        $locale = (string) config('accounting.default_language', 'id');

        return $this->streamCsv('anggaran-vs-realisasi-'.now()->format('Ymd-His').'.csv', $columns, array_map(fn ($c) => (string) __('accounting::budgets.columns.'.$c, [], $locale), $columns), $report['rows']);
    }

    protected function headerRules(bool $creating): array
    {
        return [
            'fiscal_year' => [$creating ? 'required' : 'prohibited', 'integer', 'min:2000', 'max:2999'],
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:255'],
            'entity_id' => 'nullable|string|max:64',
            'branch_id' => 'nullable|string|max:64',
            'notes' => 'nullable|string|max:1000',
        ];
    }

    protected function lineRules(): array
    {
        return [
            'lines' => 'sometimes|array|max:20000',
            'lines.*.account_id' => 'nullable|string|max:64',
            'lines.*.account_code' => 'nullable|string|max:50',
            'lines.*.project_id' => 'nullable|string|max:64',
            'lines.*.cost_center_id' => 'nullable|string|max:64',
            'lines.*.amounts' => 'nullable|array|size:12',
            'lines.*.amounts.*' => 'numeric',
            'lines.*.annual' => 'nullable|numeric',
            'lines.*.spread' => 'nullable|in:even,pattern',
            'lines.*.pattern' => 'nullable|array|size:12',
            'lines.*.pattern.*' => 'numeric|min:0',
        ];
    }
}
