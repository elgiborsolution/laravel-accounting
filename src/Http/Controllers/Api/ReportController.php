<?php

namespace ESolution\LaravelAccounting\Http\Controllers\Api;

use Dedoc\Scramble\Attributes\Response;
use ESolution\LaravelAccounting\Http\Controllers\BaseController;
use ESolution\LaravelAccounting\Services\ReportService;
use ESolution\LaravelAccounting\Support\Dimensions;
use Illuminate\Http\Request;

class ReportController extends BaseController
{
    protected $reportService;

    public function __construct(ReportService $reportService)
    {
        $this->reportService = $reportService;
    }

    /**
     * General ledger of one account for a date range.
     */
    #[Response(200, type: 'array{status: int, message: string, data: array{account: array<string, mixed>, opening_balance: string, details: list<array<string, mixed>>}}')]
    public function generalLedger(Request $request)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));

        $request->validate([
            'account_id' => 'required|uuid',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
        ]);

        $data = $this->reports($request)->generalLedger(
            $request->account_id,
            $request->start_date,
            $request->end_date
        );

        return $this->successResponse('General Ledger retrieved successfully', $data);
    }

    /**
     * Trial balance as of the end of a month.
     */
    #[Response(200, type: 'array{status: int, message: string, data: array{data: list<array<string, mixed>>, total_assets: string, total_liabilities: string, total_equity: string}}')]
    public function trialBalance(Request $request)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));

        $request->validate([
            'year' => 'required|integer',
            'month' => 'required|integer|between:1,12',
        ]);

        $data = $this->reports($request)->trialBalance($request->year, $request->month);

        return $this->successResponse('Trial Balance retrieved successfully', $data);
    }

    /**
     * Profit and loss for a month or date range.
     */
    #[Response(200, type: 'array{status: int, message: string, data: array{period: array{start_date: string, end_date: string}, data: array{revenue: list<array<string, mixed>>, expense: list<array<string, mixed>>}, net_income: string}}')]
    public function profitLoss(Request $request)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));

        $request->validate([
            'year' => 'required_without:start_date|integer',
            'month' => 'required_without:start_date|integer|between:1,12',
            'start_date' => 'nullable|required_with:end_date|date',
            'end_date' => 'nullable|required_with:start_date|date|after_or_equal:start_date',
        ]);

        $data = $this->reports($request)->profitLoss(
            $request->year,
            $request->month,
            $request->start_date,
            $request->end_date
        );

        return $this->successResponse('Profit & Loss retrieved successfully', $data);
    }

    /**
     * Balance sheet as of the end of a month.
     */
    #[Response(200, type: 'array{status: int, message: string, data: array{data: array{asset: list<array<string, mixed>>, liability: list<array<string, mixed>>, equity: list<array<string, mixed>>, retained_earnings: string, current_year_earnings: string}, total_assets: string, total_liabilities: string, total_equity: string, total_liabilities_and_equity: string}}')]
    public function balanceSheet(Request $request)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));

        $request->validate([
            'year' => 'required|integer',
            'month' => 'required|integer|between:1,12',
        ]);

        $data = $this->reports($request)->balanceSheet($request->year, $request->month);

        return $this->successResponse('Balance Sheet retrieved successfully', $data);
    }

    /**
     * Cash flow statement (indirect method) for a month or date range.
     */
    #[Response(200, type: 'array{status: int, message: string, data: array{method: string, period: array{start_date: string, end_date: string}, data: array{operating: array{net_income: string, adjustments: list<array{account_id: string, code: string, name: string, amount: string}>, total_operating: string}, investing: array{items: list<array{account_id: string, code: string, name: string, amount: string}>, total_investing: string}, financing: array{items: list<array{account_id: string, code: string, name: string, amount: string}>, total_financing: string}}, net_change_in_cash: string, reconciliation: array{opening_cash: string, net_change_in_cash: string, closing_cash: string, difference: string, is_reconciled: bool}}}')]
    public function cashFlow(Request $request)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));

        $request->validate([
            'year' => 'required_without:start_date|integer',
            'month' => 'required_without:start_date|integer|between:1,12',
            'start_date' => 'nullable|required_with:end_date|date',
            'end_date' => 'nullable|required_with:start_date|date|after_or_equal:start_date',
        ]);

        $data = $this->reports($request)->cashFlow($request->year, $request->month, $request->start_date, $request->end_date);

        return $this->successResponse('Cash Flow retrieved successfully', $data);
    }

    /**
     * Report service for the dimension slice in the query (entity_id, branch_id, project_id, cost_center_id;
     * all optional, each limits every report to that value).
     */
    protected function reports(Request $request): ReportService
    {
        $request->validate([
            'entity_id' => 'nullable|string|max:64',
            'branch_id' => 'nullable|string|max:64',
            'project_id' => 'nullable|string|max:64',
            'cost_center_id' => 'nullable|string|max:64',
        ]);

        $filters = Dimensions::filters($request->query());

        return $filters === [] ? $this->reportService : $this->reportService->filtered($filters);
    }
}
