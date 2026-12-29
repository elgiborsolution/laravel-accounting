<?php

namespace ESolution\LaravelAccounting\Http\Controllers\Api;

use Dedoc\Scramble\Attributes\QueryParameter;
use ElgiborSolution\Support\Http\ApiResponse;
use ESolution\LaravelAccounting\Http\Controllers\BaseController;
use ESolution\LaravelAccounting\Models\AuditLog;
use Illuminate\Http\Request;

class AuditLogController extends BaseController
{
    /**
     * Change history of accounts, categories, services, mappings, report mappings and periods (newest first).
     */
    #[QueryParameter('auditable_type', 'Model class, e.g. ESolution\\LaravelAccounting\\Models\\Account.', type: 'string')]
    #[QueryParameter('auditable_id', 'Id of the changed row.', type: 'string')]
    #[QueryParameter('per_page', 'Rows per page (1 to `accounting.max_per_page`).', type: 'int', default: 15)]
    public function index(Request $request, $tenantId = null)
    {
        $this->initializeTenantIfNeeded($tenantId);

        $validated = $request->validate([
            'auditable_type' => 'nullable|string|max:191',
            'auditable_id' => 'nullable|string|max:64',
            'event' => 'nullable|in:created,updated,deleted',
        ]);
        $perPage = min(max((int) $request->query('per_page', 15), 1), max((int) config('accounting.max_per_page', 100), 1));

        $logs = AuditLog::query()
            ->when($validated['auditable_type'] ?? null, fn ($q, $type) => $q->where('auditable_type', $type))
            ->when($validated['auditable_id'] ?? null, fn ($q, $id) => $q->where('auditable_id', $id))
            ->when($validated['event'] ?? null, fn ($q, $event) => $q->where('event', $event))
            ->orderByDesc('created_at')
            ->paginate($perPage);

        return ApiResponse::enabled() ? ApiResponse::paginated($logs) : $logs;
    }
}
