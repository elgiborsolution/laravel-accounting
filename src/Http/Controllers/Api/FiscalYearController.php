<?php

namespace ESolution\LaravelAccounting\Http\Controllers\Api;

use ESolution\LaravelAccounting\Http\Controllers\BaseController;
use ESolution\LaravelAccounting\Services\ClosingService;
use Illuminate\Http\Request;

class FiscalYearController extends BaseController
{
    /**
     * Close a fiscal year (posts the closing journal).
     */
    public function close(Request $request, $tenantId = null, $year = null)
    {
        [$tenantId, $year] = $year === null ? [null, $tenantId] : [$tenantId, $year];
        $this->initializeTenantIfNeeded($tenantId);

        $closing = app(ClosingService::class)->closeYear($this->validYear($year), auth()->id());

        return $this->successResponse('Fiscal year closed successfully', [
            'fiscal_year' => $closing->fiscal_year,
            'closing_journal_id' => $closing->journal_entry_id,
        ], 201);
    }

    /**
     * Reopen a closed fiscal year (reverses its closing journal).
     */
    public function reopen(Request $request, $tenantId = null, $year = null)
    {
        [$tenantId, $year] = $year === null ? [null, $tenantId] : [$tenantId, $year];
        $this->initializeTenantIfNeeded($tenantId);

        $reversal = app(ClosingService::class)->reopenYear($this->validYear($year), auth()->id());

        return $this->successResponse('Fiscal year reopened successfully', [
            'fiscal_year' => (int) $year,
            'reversal_journal_id' => $reversal?->id,
        ]);
    }

    protected function validYear($year): int
    {
        if (! is_numeric($year) || (int) $year < 1900 || (int) $year > 9999) {
            abort(422, 'Invalid fiscal year.');
        }

        return (int) $year;
    }
}
