<?php

namespace ESolution\LaravelAccounting\Http\Controllers;

use ESolution\LaravelAccounting\Traits\ApiResponse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;

abstract class BaseController extends Controller
{
    protected $cacheKey;

    use ApiResponse;

    /**
     * Initialize tenancy for the tenant named by the route or X-Tenant header.
     *
     * Fails closed: when a tenant identifier is supplied but cannot be resolved,
     * or the authenticated user is not allowed to access it, the request is
     * aborted instead of silently continuing on the default database.
     */
    protected function initializeTenantIfNeeded($tenantId = null): ?object
    {
        $tenantIdentifier = $this->resolveTenantIdentifier($tenantId);

        if (! $tenantIdentifier) {
            return null;
        }

        $tenantModel = config('tenancy.tenant_model');

        if (! function_exists('tenancy') || ! is_string($tenantModel) || ! class_exists($tenantModel)) {
            abort(404, 'Tenant not found.');
        }

        try {
            $tenant = $this->findTenantModel($tenantModel, $tenantIdentifier);
        } catch (\Throwable $e) {
            report($e);
            $tenant = null;
        }

        if (! $tenant) {
            abort(404, 'Tenant not found.');
        }

        $this->authorizeTenantAccess($tenant);

        if (! tenancy()->initialized || tenancy()->tenant?->getKey() !== $tenant->getKey()) {
            tenancy()->initialize($tenant);
        }

        return $tenant;
    }

    /**
     * The authenticated user must be allowed to access the tenant through the
     * configured Gate (default "accounting-tenant-access"). If the gate is not
     * defined the request is denied unless accounting.tenancy.require_gate is false.
     */
    protected function authorizeTenantAccess(object $tenant): void
    {
        $gate = (string) config('accounting.tenancy.gate', 'accounting-tenant-access');

        if ($gate !== '' && Gate::has($gate)) {
            if (Gate::denies($gate, [$tenant])) {
                abort(403, 'You do not have access to this tenant.');
            }

            return;
        }

        if (config('accounting.tenancy.require_gate', true)) {
            abort(403, 'Tenant access is not configured. Define the "'.$gate.'" gate.');
        }
    }

    /** Tenant key used to scope cache tags; prefers the initialized tenancy tenant. */
    protected function tenantTag($tenantId = null): ?string
    {
        if (function_exists('tenancy') && tenancy()->initialized && tenancy()->tenant) {
            return (string) tenancy()->tenant->getKey();
        }

        return $tenantId !== null && $tenantId !== '' ? (string) $tenantId : null;
    }

    protected function resolveTenantIdentifier($tenantId = null): ?string
    {
        if ($tenantId !== null && $tenantId !== '') {
            return (string) $tenantId;
        }

        $request = request();
        if (! $request instanceof Request) {
            return null;
        }

        $headerTenant = $request->header('X-Tenant');
        if ($headerTenant !== null && $headerTenant !== '') {
            return (string) $headerTenant;
        }

        $routeTenant = $request->route('tenantId');
        if ($routeTenant !== null && $routeTenant !== '') {
            return (string) $routeTenant;
        }

        return null;
    }

    protected function findTenantModel(string $tenantModel, string $tenantIdentifier): ?Model
    {
        $instance = new $tenantModel;

        if ($tenantIdentifier !== '') {
            $tenant = $tenantModel::query()->find($tenantIdentifier);
            if ($tenant) {
                return $tenant;
            }
        }

        if (method_exists($instance, 'getRouteKeyName')) {
            $routeKey = $instance->getRouteKeyName();
            $tenant = $tenantModel::query()->where($routeKey, $tenantIdentifier)->first();
            if ($tenant) {
                return $tenant;
            }
        }

        return null;
    }

    protected function getCacheTags($tenantId = null): array
    {
        $tags = [$this->cacheKey];
        $tenantId = $this->tenantTag($tenantId);

        if ($tenantId) {
            $tags[] = $this->cacheKey.'_tenant_'.$tenantId;
        }

        return $tags;
    }
}
