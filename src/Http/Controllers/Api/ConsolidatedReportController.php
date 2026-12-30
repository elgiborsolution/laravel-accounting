<?php

namespace ESolution\LaravelAccounting\Http\Controllers\Api;

use Dedoc\Scramble\Attributes\Response;
use ESolution\LaravelAccounting\Contracts\ConsolidationScope;
use ESolution\LaravelAccounting\Services\ConsolidatedStatementService;
use ESolution\LaravelAccounting\Services\ProfitLossSummaryService;
use ESolution\LaravelAccounting\Support\Coa\CoaTemplate;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Combined (cross-tenant) reports, central routes only (5.2 G7a, docs/consolidated-reports.md). Tenants come from
 * ConsolidationScope (fail closed: none allowed = 403); `tenants[]` narrows them (a tenant outside the scope = 403,
 * never dropped). A failed tenant is listed in `tenants` with status failed and `complete` is false; csv/xlsx/pdf
 * of an incomplete report are refused (422) unless allow_partial=1. Exports need consolidated_reports.export.
 */
class ConsolidatedReportController extends StatementController
{
    protected string $exportPermission = 'consolidated_reports.export';

    /**
     * Tenants the user may combine.
     */
    #[Response(200, type: 'array{status: int, message: string, data: array{title: string, tenants: list<string>}}')]
    public function tenants(Request $request)
    {
        return $this->successResponse('Tenants retrieved successfully', ['title' => $this->label('titles.tenants'), 'tenants' => $this->tenantKeys($request, [])]);
    }

    /**
     * Laporan Posisi Keuangan Gabungan: per-tenant columns and the combined total (no eliminations).
     */
    #[Response(200, type: 'array{status: int, message: string, data: array{statement: string, title: string, basis: string, eliminations: bool, tenants: list<array{tenant: string, status: string, error?: string}>, complete: bool, rows: list<array<string, mixed>>, totals: array<string, mixed>, tenant_totals: array<string, mixed>, checks: array<string, mixed>}}')]
    public function financialPosition(Request $request)
    {
        $data = $this->combinedInput($request, ['as_of' => 'required|date', 'compare_as_of' => 'nullable|date']);

        return $this->respondCombined($request, app(ConsolidatedStatementService::class)->financialPosition(
            $this->tenantKeys($request, $data), $data['as_of'], $data['compare_as_of'] ?? null, $data, $data
        ));
    }

    /**
     * Laporan Laba Rugi dan Penghasilan Komprehensif Lain Gabungan for a period, with a comparative column.
     */
    #[Response(200, type: 'array{status: int, message: string, data: array{statement: string, title: string, basis: string, eliminations: bool, tenants: list<array{tenant: string, status: string, error?: string}>, complete: bool, rows: list<array<string, mixed>>, totals: array<string, mixed>, tenant_totals: array<string, mixed>, checks: array<string, mixed>}}')]
    public function profitOrLoss(Request $request)
    {
        $data = $this->combinedInput($request, $this->periodRules());

        return $this->respondCombined($request, app(ConsolidatedStatementService::class)->profitOrLoss(
            $this->tenantKeys($request, $data), $data['start_date'], $data['end_date'], $data['compare_start_date'] ?? null, $data['compare_end_date'] ?? null, $data, $data
        ));
    }

    /**
     * Neraca Saldo Gabungan for a period.
     */
    #[Response(200, type: 'array{status: int, message: string, data: array{statement: string, title: string, tenants: list<array{tenant: string, status: string, error?: string}>, complete: bool, rows: list<array<string, mixed>>, totals: array<string, string>, checks: array{is_balanced: bool}}}')]
    public function trialBalance(Request $request)
    {
        $data = $this->combinedInput($request, ['start_date' => 'required|date', 'end_date' => 'required|date|after_or_equal:start_date']);

        return $this->respondCombined($request, app(ConsolidatedStatementService::class)->trialBalance(
            $this->tenantKeys($request, $data), $data['start_date'], $data['end_date'], $data, $data
        ));
    }

    /**
     * Ringkasan Laba Rugi per tenant: KPIs, margins, MoM and YoY deltas, combined total.
     */
    #[Response(200, type: 'array{status: int, message: string, data: array{report: string, title: string, period: array<string, string>, tenants: list<array{tenant: string, status: string, error?: string}>, complete: bool, rows: list<array<string, mixed>>, total: array<string, mixed>}}')]
    public function summary(Request $request)
    {
        $data = $this->combinedInput($request, ['start_date' => 'required|date', 'end_date' => 'required|date|after_or_equal:start_date']);

        return $this->respondCombined($request, app(ProfitLossSummaryService::class)->summary(
            $this->tenantKeys($request, $data), $data['start_date'], $data['end_date'], $data, $data
        ));
    }

    /**
     * Ringkasan Laba Rugi of one tenant with its Laporan Laba Rugi (current vs previous period). JSON only.
     */
    #[Response(200, type: 'array{status: int, message: string, data: array{report: string, title: string, tenants: list<array{tenant: string, status: string, error?: string}>, complete: bool, summary: array<string, mixed>|null}}')]
    public function summaryDetail(Request $request, string $tenant)
    {
        $data = $this->combinedInput($request, ['start_date' => 'required|date', 'end_date' => 'required|date|after_or_equal:start_date', 'format' => 'nullable|in:json']);
        $tenants = $this->tenantKeys($request, ['tenants' => [$tenant]]);

        return $this->successResponse('Profit or loss summary retrieved successfully', app(ProfitLossSummaryService::class)->detail(
            $tenants[0], $data['start_date'], $data['end_date'], $data, $data
        ));
    }

    /**
     * Rincian akun per tenant: mutations and balances of one account code in every tenant.
     */
    #[Response(200, type: 'array{status: int, message: string, data: array{report: string, title: string, tenants: list<array{tenant: string, status: string, error?: string}>, complete: bool, rows: list<array<string, mixed>>, totals: array<string, string|null>, checks: array{normal_balance_consistent: bool}}}')]
    public function accountBreakdown(Request $request)
    {
        $data = $this->combinedInput($request, ['account_code' => 'required|string|max:50', 'start_date' => 'required|date', 'end_date' => 'required|date|after_or_equal:start_date']);

        return $this->respondCombined($request, app(ProfitLossSummaryService::class)->accountBreakdown(
            $this->tenantKeys($request, $data), $data['account_code'], $data['start_date'], $data['end_date'], $data, $data
        ));
    }

    protected function combinedInput(Request $request, array $rules): array
    {
        return $request->validate($rules + [
            'tenants' => 'nullable|array|max:'.max(1, (int) config('accounting.consolidation.max_tenants', 100)),
            'tenants.*' => 'required|string|max:191',
            'group_by' => 'nullable|in:'.implode(',', ConsolidatedStatementService::GROUP_BY),
            'allow_partial' => 'nullable|boolean',
            'tier' => 'nullable|in:'.implode(',', CoaTemplate::TIERS),
            'format' => 'nullable|in:json,csv,xlsx,pdf',
            'entity_id' => 'nullable|string|max:64',
            'branch_id' => 'nullable|string|max:64',
            'project_id' => 'nullable|string|max:64',
            'cost_center_id' => 'nullable|string|max:64',
        ]);
    }

    /**
     * Requested tenants (default: all the scope allows), each checked against ConsolidationScope.
     *
     * @return list<string>
     */
    protected function tenantKeys(Request $request, array $data): array
    {
        $allowed = app(ConsolidationScope::class)->allowedTenants($request->user());
        if ($allowed === []) {
            throw new AuthorizationException(Trans::get('consolidation.no_tenants'));
        }
        $requested = array_values(array_unique(array_map('strval', $data['tenants'] ?? [])));
        foreach ($requested as $tenant) {
            if (! in_array($tenant, $allowed, true)) {
                throw new AuthorizationException(Trans::get('consolidation.tenant_not_allowed', ['tenant' => $tenant]));
            }
        }

        return $requested === [] ? $allowed : $requested;
    }

    protected function respondCombined(Request $request, array $report)
    {
        if (! in_array($request->input('format'), [null, 'json'], true) && ! $report['complete'] && ! $request->boolean('allow_partial')) {
            throw ValidationException::withMessages(['tenants' => [Trans::get('consolidation.incomplete_export')]]);
        }

        return $this->respond($request, $this->withNotes($report) + ['statement' => $report['report'] ?? 'consolidated']);
    }

    /** Exports: conflict flags as a readable "Catatan" column on every row (JSON keeps the flags only). */
    protected function withNotes(array $report): array
    {
        $rows = $report['rows'] ?? [];
        if (! collect($rows)->contains(fn ($row) => isset($row['type_conflict']) || isset($row['name_conflict']))) {
            return $report;
        }
        $report['rows'] = array_map(fn (array $row) => $row + ['catatan' => implode('; ', array_filter([
            ! empty($row['type_conflict']) ? $this->label('notes.type_conflict') : null,
            ! empty($row['name_conflict']) ? $this->label('notes.name_conflict') : null,
        ]))], $rows);

        return $report;
    }

    /** Captions: consolidation columns first (tenant, amounts, KPI names), then the statement columns. */
    protected function caption(string $column): string
    {
        $locale = (string) config('accounting.default_language', 'id');
        $parts = [];
        foreach (explode('.', $column) as $segment) {
            $label = $segment;
            foreach (['consolidation.columns', 'reports.columns'] as $group) {
                $key = "accounting::{$group}.{$segment}";
                if (($found = __($key, [], $locale)) !== $key && is_string($found)) {
                    $label = $found;
                    break;
                }
            }
            $parts[] = $label;
        }

        return implode(' - ', $parts);
    }

    /** XLSX/PDF header: no single taxpayer for a combined report; the basis note (no eliminations) and the period. */
    protected function documentHeader(Request $request): array
    {
        return array_values(array_filter([
            $this->label('note'),
            match (true) {
                $request->filled('as_of') => Trans::get('exports.document.as_of', ['date' => $request->input('as_of')]),
                $request->filled('start_date') => Trans::get('exports.document.period', ['start' => $request->input('start_date'), 'end' => $request->input('end_date')]),
                default => null,
            },
        ]));
    }

    protected function label(string $key): string
    {
        return (string) __('accounting::consolidation.'.$key, [], (string) config('accounting.default_language', 'id'));
    }
}
