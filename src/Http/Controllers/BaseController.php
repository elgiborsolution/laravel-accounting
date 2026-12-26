<?php

namespace ESolution\LaravelAccounting\Http\Controllers;

use ElgiborSolution\Support\Tenancy\DefaultTenantResolver;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\LaravelAccounting\Traits\ApiResponse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

abstract class BaseController extends Controller
{
    protected $cacheKey;

    use ApiResponse;

    /**
     * Initialize tenancy for the tenant the request names ({tenantId} route segment or X-Tenant header,
     * read by laravel-support's TenantResolver::named() on package routes only; both given and different = 403).
     * Nothing named = central, as before. The named identifier is looked up first (404 when unknown), then the
     * tenant model's key is authorized: user -> TenantResolver::allows() (Gate elgibor.tenant-access, else the
     * user's tenant attribute); no user -> it must equal the app-set trusted tenant attribute; else 403.
     * Fails closed: never continues on the default database for a named tenant.
     *
     * $tenantId is unused (kept for the controllers' signatures): the resolver reads the route and header.
     */
    protected function initializeTenantIfNeeded($tenantId = null): ?object
    {
        $request = request();
        $resolver = app(TenantResolver::class);
        $tenantIdentifier = $resolver->named($request);

        if ($tenantIdentifier === null) {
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

        $key = (string) $this->tenantKeyOf($tenant);
        $user = $request->user();
        $allowed = $user !== null
            ? $resolver->allows($user, $key)
            : $key === (string) $request->attributes->get(DefaultTenantResolver::TRUSTED_ATTRIBUTE);

        if (! $allowed) {
            throw new AuthorizationException('You do not have access to this tenant.');
        }

        if (! tenancy()->initialized || tenancy()->tenant?->getKey() !== $tenant->getKey()) {
            tenancy()->initialize($tenant);
        }

        return $tenant;
    }

    /** Tenant key used to scope cache tags (canonical key of the initialized tenancy tenant). */
    protected function tenantTag($tenantId = null): ?string
    {
        if (function_exists('tenancy') && tenancy()->initialized && tenancy()->tenant) {
            return (string) $this->tenantKeyOf(tenancy()->tenant);
        }

        return null;
    }

    protected function tenantKeyOf(object $tenant): mixed
    {
        return method_exists($tenant, 'getTenantKey') ? $tenant->getTenantKey() : $tenant->getKey();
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
