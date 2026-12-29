<?php

namespace ESolution\LaravelAccounting\Http\Controllers\Api;

use Dedoc\Scramble\Attributes\QueryParameter;
use Dedoc\Scramble\Attributes\Response;
use ElgiborSolution\Support\Http\ApiResponse;
use ESolution\LaravelAccounting\Http\Controllers\BaseController;
use ESolution\LaravelAccounting\Models\AuditLog;
use ESolution\LaravelAccounting\Support\AccountingConnectionResolver;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;

class AuditLogController extends BaseController
{
    /**
     * Change history of accounts, categories, services, mappings, report mappings and periods (newest first).
     */
    #[QueryParameter('auditable_type', 'Model class, e.g. ESolution\\LaravelAccounting\\Models\\Account.', type: 'string')]
    #[QueryParameter('auditable_id', 'Id of the changed row.', type: 'string')]
    #[QueryParameter('per_page', 'Rows per page (1 to `accounting.max_per_page`).', type: 'int', default: 15)]
    #[Response(200, 'Laravel paginator (not wrapped in status/message/data).', type: 'LengthAwarePaginator<int, AuditLog>')]
    public function index(Request $request, $tenantId = null)
    {
        $this->initializeTenantIfNeeded($tenantId);

        $validated = $request->validate([
            'auditable_type' => 'nullable|string|max:191',
            'auditable_id' => 'nullable|string|max:64',
            'event' => 'nullable|in:created,updated,deleted',
        ]);
        $perPage = min(max((int) $request->query('per_page', 15), 1), max((int) config('accounting.max_per_page', 100), 1));

        $page = max(1, (int) $request->query('page', 1));
        $resolver = app(AccountingConnectionResolver::class);
        // Master data logs live next to the master data (shared master database), journals' on the tenant connection.
        $connections = array_values(array_unique([$resolver->resolveTransactionDataConnection(), $resolver->resolveMasterDataConnection() ?? $resolver->resolveTransactionDataConnection()]));

        $total = 0;
        $rows = collect();
        foreach ($connections as $connection) {
            $query = AuditLog::on($connection)
                ->when($validated['auditable_type'] ?? null, fn ($q, $type) => $q->where('auditable_type', $type))
                ->when($validated['auditable_id'] ?? null, fn ($q, $id) => $q->where('auditable_id', $id))
                ->when($validated['event'] ?? null, fn ($q, $event) => $q->where('event', $event));
            $total += (clone $query)->count();
            // The first page * per_page rows of each source are enough to cut the merged page.
            $rows = $rows->concat($query->orderByDesc('created_at')->orderByDesc('id')->limit($page * $perPage)->get());
        }

        $logs = new LengthAwarePaginator(
            $rows->sortByDesc(fn (AuditLog $log) => [$log->created_at?->getTimestamp(), $log->id])->slice(($page - 1) * $perPage, $perPage)->values(),
            $total,
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()]
        );

        return ApiResponse::enabled() ? ApiResponse::paginated($logs) : $logs;
    }
}
