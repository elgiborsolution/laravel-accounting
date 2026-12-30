<?php

namespace ESolution\LaravelAccounting\Http\Controllers\Api;

use Dedoc\Scramble\Attributes\QueryParameter;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\LaravelAccounting\Http\Controllers\BaseController;
use ESolution\LaravelAccounting\Models\ClosingRun;
use ESolution\LaravelAccounting\Models\ClosingRunItem;
use ESolution\LaravelAccounting\Services\ClosingRunService;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

/**
 * Closing runs (5.2): close a month in many tenants. Central routes (no {tenantId} variant); every tenant of a
 * run must pass the tenant-access check (TenantResolver::allows, Gate elgibor.tenant-access) or the request is 403.
 */
class ClosingRunController extends BaseController
{
    public function __construct(protected ClosingRunService $runs) {}

    /** Closing runs, newest first: only runs whose every tenant the user may access. */
    #[QueryParameter('period', 'Filter by month, YYYY-MM.', type: 'string')]
    public function index(Request $request)
    {
        $data = $request->validate([
            'period' => ['nullable', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'per_page' => 'nullable|integer|min:1|max:'.max(1, (int) config('accounting.max_per_page', 100)),
        ]);

        // Fail closed: a run with any tenant the user may not access is hidden (keys and errors are per tenant).
        $denied = ClosingRunItem::query()->distinct()->pluck('tenant_key')
            ->reject(fn ($key) => $this->allowed($request, (string) $key))->values()->all();

        $runs = ClosingRun::query()
            ->when($denied !== [], fn ($q) => $q->whereDoesntHave('items', fn ($items) => $items->whereIn('tenant_key', $denied)))
            ->when(isset($data['period']), fn ($q) => $q->where('period', $data['period']))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 15));

        return $this->successResponse(Trans::get('closing_runs.responses.listed'), $runs);
    }

    /**
     * Create and start a closing run (one queued job per tenant). `tenants` absent = every tenant. `close_year`: also
     * close the fiscal year (period must be its last month). 409 ACCOUNTING_CLOSING_RUN_CONFLICT when a run of the
     * period is pending or running.
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'period' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'tenants' => 'nullable|array|min:1|max:10000',
            'tenants.*' => 'required|string|max:64|distinct',
            'close_year' => 'nullable|boolean',
            'cutoff_date' => 'nullable|date_format:Y-m-d',
        ]);

        $keys = $this->runs->tenantKeys($data['tenants'] ?? null);
        $this->authorizeTenants($request, $keys);

        $run = $this->runs->create($data['period'], $keys, [
            'close_year' => (bool) ($data['close_year'] ?? false),
            'cutoff_date' => $data['cutoff_date'] ?? null,
            'requested_by' => auth()->id(),
        ]);

        return $this->successResponse(Trans::get('closing_runs.responses.created'), $this->runData($this->runs->start($run)), 201);
    }

    /** A closing run with its per-tenant items and counts (403 unless the user may access every tenant of it). */
    public function show(Request $request, string $id)
    {
        $run = ClosingRun::query()->findOrFail($id);
        $this->authorizeTenants($request, $run->items()->pluck('tenant_key')->all());

        return $this->successResponse(Trans::get('closing_runs.responses.shown'), $this->runData($run));
    }

    /** Retry the failed tenants of a run (optionally only `tenants`). 409 when nothing failed or another run of the period is active. */
    public function retry(Request $request, string $id)
    {
        $data = $request->validate([
            'tenants' => 'nullable|array|min:1',
            'tenants.*' => 'required|string|max:64',
        ]);
        $run = ClosingRun::query()->findOrFail($id);
        $this->authorizeTenants($request, $run->items()->pluck('tenant_key')->all());

        return $this->successResponse(Trans::get('closing_runs.responses.retried'), $this->runData($this->runs->retryFailed($run, $data['tenants'] ?? null)));
    }

    /** Cancel a pending or running run: tenants not started yet are skipped. */
    public function cancel(Request $request, string $id)
    {
        $run = ClosingRun::query()->findOrFail($id);
        $this->authorizeTenants($request, $run->items()->pluck('tenant_key')->all());

        return $this->successResponse(Trans::get('closing_runs.responses.cancelled'), $this->runData($this->runs->cancel($run)));
    }

    /** @param list<string> $keys */
    protected function authorizeTenants(Request $request, array $keys): void
    {
        foreach ($keys as $key) {
            if (! $this->allowed($request, (string) $key)) {
                throw new AuthorizationException(Trans::get('messages.tenant_access_denied'));
            }
        }
    }

    protected function allowed(Request $request, string $key): bool
    {
        $user = $request->user();

        return $user !== null && app(TenantResolver::class)->allows($user, $key);
    }

    protected function runData(ClosingRun $run): array
    {
        return $run->toArray() + [
            'status_label' => Trans::get('closing_runs.status.'.$run->status),
            'counts' => $this->runs->counts($run),
            'items' => $run->items()->get()->map(fn ($item) => $item->toArray() + ['status_label' => Trans::get('closing_runs.item_status.'.$item->status)])->all(),
        ];
    }
}
