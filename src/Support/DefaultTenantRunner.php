<?php

namespace ESolution\LaravelAccounting\Support;

use Closure;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\LaravelAccounting\Contracts\TenantRunner;
use ESolution\LaravelAccounting\Exceptions\TenantRequiredException;

/**
 * Column tenancy: TenantResolver::runAs($key). Connection tenancy: initializes the stancl/tenancy tenant
 * (config tenancy.tenant_model) and restores the previously initialized tenant (or ends tenancy) afterwards.
 */
class DefaultTenantRunner implements TenantRunner
{
    public function run(string $tenantKey, Closure $callback): mixed
    {
        if ($tenantKey === '') {
            throw new TenantRequiredException;
        }

        if (AccountingTenancy::columnMode()) {
            return app(TenantResolver::class)->runAs($tenantKey, $callback);
        }

        $model = config('tenancy.tenant_model');
        $tenant = function_exists('tenancy') && is_string($model) && class_exists($model) ? $model::query()->find($tenantKey) : null;

        if (! $tenant) {
            throw new TenantRequiredException(Trans::get('closing_runs.errors.tenant_not_found', ['tenant' => $tenantKey]));
        }

        $previous = tenancy()->initialized ? tenancy()->tenant : null;
        tenancy()->initialize($tenant);

        try {
            return $callback();
        } finally {
            $previous !== null ? tenancy()->initialize($previous) : tenancy()->end();
        }
    }
}
