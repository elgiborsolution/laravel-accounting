<?php

namespace ESolution\LaravelAccounting\Console\Concerns;

use Closure;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\LaravelAccounting\Support\AccountingTenancy;

/**
 * --tenant=: column tenancy runs the callback with TenantResolver::runAs($tenant); connection tenancy
 * initializes the stancl/tenancy tenant (its database). Returns null when the tenant is unknown.
 */
trait RunsForTenant
{
    protected function forTenant(?string $tenantId, Closure $callback): mixed
    {
        if ($tenantId === null || $tenantId === '') {
            return $callback();
        }

        if (AccountingTenancy::columnMode()) {
            return app(TenantResolver::class)->runAs($tenantId, $callback);
        }

        $model = config('tenancy.tenant_model');
        $tenant = function_exists('tenancy') && is_string($model) && class_exists($model) ? $model::query()->find($tenantId) : null;

        if (! $tenant) {
            $this->error("Tenant [{$tenantId}] not found.");

            return self::FAILURE;
        }

        tenancy()->initialize($tenant);

        return $callback();
    }
}
