<?php

namespace ESolution\LaravelAccounting\Console\Concerns;

/** `--tenant=` support for console commands (stancl/tenancy), as in accounting:close-year. */
trait RunsInTenant
{
    protected function initializeTenant(): bool
    {
        if (($tenantId = $this->option('tenant')) === null) {
            return true;
        }

        $model = config('tenancy.tenant_model');
        $tenant = function_exists('tenancy') && is_string($model) && class_exists($model) ? $model::query()->find($tenantId) : null;

        if (! $tenant) {
            $this->error("Tenant [{$tenantId}] not found.");

            return false;
        }

        tenancy()->initialize($tenant);

        return true;
    }
}
