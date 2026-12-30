<?php

namespace ESolution\LaravelAccounting\Http\Controllers\Api;

use Dedoc\Scramble\Attributes\Response;
use ESolution\LaravelAccounting\Http\Controllers\BaseController;
use ESolution\LaravelAccounting\Models\FixedAssetCategory;
use ESolution\LaravelAccounting\Services\FixedAssetService;
use Illuminate\Http\Request;

/**
 * Fixed asset categories (5.1, docs/fixed-assets.md): code, name, method (straight_line | declining_balance | none),
 * useful_life_months, declining_rate (annual %), fiscal_group (PMK 72/2023), fiscal_method, optional
 * asset_account_id / accumulated_account_id / expense_account_id (null = account role), is_active.
 */
class FixedAssetCategoryController extends BaseController
{
    public function __construct(protected FixedAssetService $assets) {}

    /** List categories. */
    #[Response(200, type: 'array{status: int, message: string, data: list<FixedAssetCategory>}')]
    public function index(Request $request)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));

        return $this->successResponse('Fixed asset categories retrieved successfully', FixedAssetCategory::query()->orderBy('code')->get());
    }

    /** Create a category. */
    #[Response(201, type: 'array{status: int, message: string, data: FixedAssetCategory}')]
    public function store(Request $request)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));

        return $this->successResponse('Fixed asset category created successfully', $this->assets->saveCategory($request->all())->fresh(), 201);
    }

    /** Show a category. */
    #[Response(200, type: 'array{status: int, message: string, data: FixedAssetCategory}')]
    public function show(Request $request, string $id)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));

        return $this->successResponse('Fixed asset category retrieved successfully', FixedAssetCategory::query()->findOrFail($id));
    }

    /** Edit a category (its defaults apply to assets registered afterwards; accounts apply to later postings). */
    #[Response(200, type: 'array{status: int, message: string, data: FixedAssetCategory}')]
    public function update(Request $request, string $id)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));
        $category = FixedAssetCategory::query()->findOrFail($id);

        return $this->successResponse('Fixed asset category updated successfully', $this->assets->saveCategory($request->all(), $category)->fresh());
    }

    /** Delete a category that has no assets. */
    #[Response(200, type: 'array{status: int, message: string, data: null}')]
    public function destroy(Request $request, string $id)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));
        $this->assets->deleteCategory(FixedAssetCategory::query()->findOrFail($id));

        return $this->successResponse('Fixed asset category deleted successfully');
    }
}
