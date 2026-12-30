<?php

namespace ESolution\LaravelAccounting\Http\Controllers;

use ElgiborSolution\Support\Exceptions\LegacyConfigException;
use ESolution\LaravelAccounting\Support\Trans;
use ElgiborSolution\Support\Tenancy\DefaultTenantResolver;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\LaravelAccounting\Support\AccountingTenancy;
use ESolution\LaravelAccounting\Traits\ApiResponse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;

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
     * $tenantId (the controller's {tenantId} argument) is only used to detect a tenant the resolver cannot see:
     * a route not registered by the package (an app's own route without PackageRoutes::marker('accounting')) or
     * a changed elgibor.tenancy.route_parameter. Such requests throw LegacyConfigException instead of running
     * against the central database.
     */
    protected function initializeTenantIfNeeded($tenantId = null): ?object
    {
        $request = request();
        $resolver = app(TenantResolver::class);

        // Column tenancy: one shared database; the resolver checks access to a named tenant (403) and the
        // models scope every query to TenantResolver::current() (TenantRequiredException when none).
        if (AccountingTenancy::columnMode()) {
            $resolver->current($request);

            return null;
        }

        $tenantIdentifier = $resolver->named($request);

        if ($tenantIdentifier === null) {
            $unseen = $tenantId ?? $request->route('tenantId');
            if (is_scalar($unseen) && trim((string) $unseen) !== '') {
                throw new LegacyConfigException('elgibor-solution/laravel-accounting: this route names a tenant ({tenantId}) that TenantResolver does not read. '
                    .'Mark your own accounting routes with PackageRoutes::marker(\'accounting\') and keep elgibor.tenancy.route_parameter = tenantId (see UPGRADE.md).');
            }

            return null;
        }

        // 3.x apps defined accounting-tenant-access; skipping it silently could widen access (UPGRADE.md).
        if (Gate::has('accounting-tenant-access') && ! Gate::has('elgibor.tenant-access')) {
            throw new LegacyConfigException('elgibor-solution/laravel-accounting: the accounting-tenant-access Gate is no longer consulted. '
                .'Define elgibor.tenant-access (receives the tenant key string) instead (see UPGRADE.md).');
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
            throw new AuthorizationException(Trans::get('messages.tenant_access_denied'));
        }

        if (! tenancy()->initialized || tenancy()->tenant?->getKey() !== $tenant->getKey()) {
            tenancy()->initialize($tenant);
        }

        return $tenant;
    }

    /** Tenant key used to scope cache tags (canonical key of the initialized tenancy tenant). */
    protected function tenantTag($tenantId = null): ?string
    {
        return AccountingTenancy::current();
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
