<?php

namespace ESolution\LaravelAccounting\Http\Controllers\Api;

use Dedoc\Scramble\Attributes\Response;
use ESolution\LaravelAccounting\Http\Controllers\BaseController;
use ESolution\LaravelAccounting\Models\FixedAsset;
use ESolution\LaravelAccounting\Services\FixedAssetService;
use Illuminate\Http\Request;

/**
 * Fixed asset register, depreciation run, disposal and reports (5.1, docs/fixed-assets.md).
 *
 * Asset body: category_id, code, name, description, entity_id, branch_id, acquisition_date, cost, residual_value,
 * method, useful_life_months, declining_rate, fiscal_group, fiscal_method, fiscal_useful_life_months, opening_period
 * (omitted depreciation terms come from the category).
 */
class FixedAssetController extends BaseController
{
    public function __construct(protected FixedAssetService $assets) {}

    /** List assets; filter by status (active | disposed), category_id, entity_id, branch_id. */
    #[Response(200, type: 'array{status: int, message: string, data: list<FixedAsset>}')]
    public function index(Request $request)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));
        $data = $request->validate([
            'status' => 'nullable|in:active,disposed',
            'category_id' => 'nullable|string|max:64',
            'entity_id' => 'nullable|string|max:64',
            'branch_id' => 'nullable|string|max:64',
        ]);
        $query = FixedAsset::query()->orderBy('code');
        foreach ($data as $column => $value) {
            $query->where($column, $value);
        }

        return $this->successResponse('Fixed assets retrieved successfully', $query->get());
    }

    /** Register an asset. */
    #[Response(201, type: 'array{status: int, message: string, data: FixedAsset}')]
    public function store(Request $request)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));

        return $this->successResponse('Fixed asset created successfully', $this->assets->saveAsset($request->all())->fresh(), 201);
    }

    /** Kartu Aset: the asset with its commercial and fiscal schedule (posted, opening and scheduled months). */
    #[Response(200, type: 'array{status: int, message: string, data: array{report: string, title: string, asset: FixedAsset, rows: list<array<string, mixed>>}}')]
    public function show(Request $request, string $id)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));

        return $this->successResponse('Fixed asset retrieved successfully', $this->assets->card(FixedAsset::query()->findOrFail($id)));
    }

    /** Edit an asset; after the first depreciation or a disposal only code, name and description change (422 otherwise). */
    #[Response(200, type: 'array{status: int, message: string, data: FixedAsset}')]
    public function update(Request $request, string $id)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));
        $asset = FixedAsset::query()->findOrFail($id);

        return $this->successResponse('Fixed asset updated successfully', $this->assets->saveAsset($request->all(), $asset)->fresh());
    }

    /** Delete an asset that was never depreciated nor disposed. */
    #[Response(200, type: 'array{status: int, message: string, data: null}')]
    public function destroy(Request $request, string $id)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));
        $this->assets->deleteAsset(FixedAsset::query()->findOrFail($id));

        return $this->successResponse('Fixed asset deleted successfully');
    }

    /**
     * Monthly depreciation / amortisation run for a period (YYYY-MM): one journal per entity x branch, idempotent per
     * asset x period; dry_run computes without posting. 409 when the period is closed.
     */
    #[Response(200, type: 'array{status: int, message: string, data: array{period: string, dry_run: bool, total: string, journals: list<array{id: string, journal_no: string}>, rows: list<array<string, mixed>>}}')]
    public function depreciate(Request $request)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));
        $data = $request->validate([
            'period' => 'required|string',
            'entity_id' => 'nullable|string|max:64',
            'branch_id' => 'nullable|string|max:64',
            'dry_run' => 'nullable|boolean',
        ]);

        return $this->successResponse('Depreciation run completed successfully', $this->assets->depreciate($data['period'], $data));
    }

    /** Sale or write-off: disposed_at, type (sale | write_off), proceeds, proceeds_account_id. */
    #[Response(200, type: 'array{status: int, message: string, data: array{asset: FixedAsset, journal: mixed, book_value: string, fiscal_book_value: string, gain_loss: string}}')]
    public function dispose(Request $request, string $id)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));
        $asset = FixedAsset::query()->findOrFail($id);

        return $this->successResponse('Fixed asset disposed successfully', $this->assets->dispose($asset, $request->all()));
    }

    /**
     * Daftar Aset Tetap as of a date (default today) with commercial and fiscal book value and the temporary
     * difference per asset (deferred-tax feed). Filters: entity_id, branch_id, category_id.
     */
    #[Response(200, type: 'array{status: int, message: string, data: array{report: string, title: string, as_of: string, rows: list<array<string, mixed>>, totals: array<string, string>}}')]
    public function register(Request $request)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));
        $data = $request->validate([
            'as_of' => 'nullable|date',
            'entity_id' => 'nullable|string|max:64',
            'branch_id' => 'nullable|string|max:64',
            'category_id' => 'nullable|string|max:64',
        ]);

        return $this->successResponse('Fixed asset register retrieved successfully', $this->assets->register($data['as_of'] ?? null, $data));
    }
}
