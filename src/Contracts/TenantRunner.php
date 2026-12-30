<?php

namespace ESolution\LaravelAccounting\Contracts;

use Closure;

/**
 * Runs a callback inside one tenant's ledger (5.2, docs/consolidated-reports.md). Defaults: connection tenancy =
 * Support\Consolidation\StanclTenantRunner (initializes the stancl/tenancy tenant), column tenancy =
 * Support\Consolidation\ColumnTenantRunner (TenantResolver::runAs). Bind your own to change how tenants are found:
 * $this->app->bind(TenantRunner::class, MyRunner::class).
 */
interface TenantRunner
{
    /**
     * Every tenant key the runner knows (used when the consolidation scope is '*'), in a stable order.
     *
     * @return list<string>
     */
    public function keys(): array;

    /**
     * Run $callback as tenant $key and restore the previous tenant context afterwards (also on failure).
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     *
     * @throws \ESolution\LaravelAccounting\Exceptions\TenantRequiredException when the tenant is unknown
     */
    public function run(string $key, Closure $callback): mixed;
}
