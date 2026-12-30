<?php

namespace ESolution\LaravelAccounting\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Which tenants a user may see in consolidated / summary reports (5.2). Must fail closed: no user or nothing
 * configured = no tenants. Default Support\Consolidation\ConfigConsolidationScope (accounting.consolidation.tenants
 * intersected with TenantResolver::allows()). Bind your own: $this->app->bind(ConsolidationScope::class, MyScope::class).
 */
interface ConsolidationScope
{
    /** @return list<string> tenant keys, in report column order */
    public function allowedTenants(?Authenticatable $user): array;
}
