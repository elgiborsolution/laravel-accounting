<?php

namespace ESolution\LaravelAccounting\Http\Controllers\Api;

use Dedoc\Scramble\Attributes\QueryParameter;
use ESolution\LaravelAccounting\Http\Controllers\BaseController;
use ESolution\LaravelAccounting\Services\ClosingService;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Http\Request;

class PeriodController extends BaseController
{
    /**
     * Status of the 12 months of a fiscal year: open, soft_closed or closed (tutup buku).
     */
    #[QueryParameter('fiscal_year', 'Fiscal year (the calendar year it starts in); default: the current one.', type: 'int')]
    public function index(Request $request, $tenantId = null)
    {
        $this->initializeTenantIfNeeded($tenantId);

        $validated = $request->validate(['fiscal_year' => 'nullable|integer|min:1900|max:9999']);
        $closing = app(ClosingService::class);
        $fiscalYear = (int) ($validated['fiscal_year'] ?? $this->currentFiscalYear());

        return $this->successResponse(Trans::get('messages.periods_retrieved'), $closing->periodStatuses($fiscalYear));
    }

    /**
     * Close a month. `mode`: hard (default; snapshots balances, refuses every posting) or soft (refuses
     * regular postings; users with Accounting.Periods.PostSoftClosed may still post adjusting entries).
     */
    public function close(Request $request, $tenantId = null, $year = null, $month = null)
    {
        [$tenantId, $year, $month] = $this->periodIds($tenantId, $year, $month);
        $this->initializeTenantIfNeeded($tenantId);

        $validated = $request->validate(['mode' => 'nullable|in:soft,hard']);
        $closing = app(ClosingService::class);

        if (($validated['mode'] ?? 'hard') === 'soft') {
            $period = $closing->softCloseMonth($year, $month, auth()->id());
            $message = Trans::get('messages.period_soft_closed_ok');
        } else {
            $period = $closing->closeMonth($year, $month, auth()->id());
            $message = Trans::get('messages.period_closed');
        }

        return $this->successResponse($message, $this->periodData($period));
    }

    /**
     * Reopen a soft-closed or closed month (later closed months must be reopened first). `reason` is stored in the
     * reopen history (GET periods/reopen-history).
     */
    public function reopen(Request $request, $tenantId = null, $year = null, $month = null)
    {
        [$tenantId, $year, $month] = $this->periodIds($tenantId, $year, $month);
        $this->initializeTenantIfNeeded($tenantId);

        $validated = $request->validate(['reason' => 'nullable|string|max:1000']);
        $closing = app(ClosingService::class);
        $reason = trim((string) ($validated['reason'] ?? ''));
        // Without a reason the 5.1 entry point, so an app's reopenMonth() override still runs.
        $period = $reason === '' ? $closing->reopenMonth($year, $month, auth()->id()) : $closing->reopenMonthWithReason($year, $month, auth()->id(), $reason);

        return $this->successResponse(Trans::get('messages.period_reopened'), $this->periodData($period));
    }

    /**
     * Reopen history (5.2): who reopened which month, when, why, and the close it undid. Newest first.
     */
    #[QueryParameter('year', 'Calendar year of the month.', type: 'int')]
    #[QueryParameter('month', 'Month 1-12 (with year).', type: 'int')]
    public function reopenHistory(Request $request, $tenantId = null)
    {
        $this->initializeTenantIfNeeded($tenantId);

        $validated = $request->validate([
            'year' => 'nullable|integer|min:1900|max:9999',
            'month' => 'nullable|integer|min:1|max:12',
        ]);

        return $this->successResponse(
            Trans::get('closing_runs.responses.reopen_history'),
            app(ClosingService::class)->reopenHistory(isset($validated['year']) ? (int) $validated['year'] : null, isset($validated['month']) ? (int) $validated['month'] : null)
        );
    }

    protected function periodData($period): array
    {
        $status = $period->status();

        return [
            'year' => (int) $period->year,
            'month' => (int) $period->month,
            'status' => $status->value,
            'status_label' => $status->label(),
        ];
    }

    protected function currentFiscalYear(): int
    {
        $start = min(12, max(1, (int) config('accounting.fiscal.start_month', 1)));
        $now = now();

        return $now->month >= $start ? $now->year : $now->year - 1;
    }

    /** @return array{0: mixed, 1: int, 2: int} */
    protected function periodIds($tenantId, $year, $month): array
    {
        if ($month === null) {
            [$tenantId, $year, $month] = [null, $tenantId, $year];
        }

        if (! is_numeric($year) || (int) $year < 1900 || (int) $year > 9999 || ! is_numeric($month) || (int) $month < 1 || (int) $month > 12) {
            abort(422, Trans::get('messages.period_invalid'));
        }

        return [$tenantId, (int) $year, (int) $month];
    }
}
