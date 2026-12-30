<?php

namespace ESolution\LaravelAccounting\Contracts;

use Closure;

/**
 * Runs a callback inside one tenant's context and restores the previous context afterwards (also on error).
 * Default: Support\DefaultTenantRunner (column tenancy: TenantResolver::runAs(); connection tenancy: the
 * stancl/tenancy tenant). Bind your own for another tenancy package:
 * $this->app->bind(TenantRunner::class, MyRunner::class).
 */
interface TenantRunner
{
    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function run(string $tenantKey, Closure $callback): mixed;
}
