<?php

namespace ESolution\LaravelAccounting\Support\Consolidation;

use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\LaravelAccounting\Contracts\ConsolidationScope;
use ESolution\LaravelAccounting\Contracts\TenantRunner;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * accounting.consolidation.tenants: a list of tenant keys, or '*' = every key of the TenantRunner; empty (default)
 * = none. Each key must also pass TenantResolver::allows() (the elgibor.tenant-access Gate, else the user's own
 * tenant). No user = none. Fails closed.
 */
class ConfigConsolidationScope implements ConsolidationScope
{
    public function allowedTenants(?Authenticatable $user): array
    {
        $configured = config('accounting.consolidation.tenants', []);
        if ($user === null || $configured === [] || $configured === null || $configured === '') {
            return [];
        }

        $keys = $configured === '*' ? app(TenantRunner::class)->keys() : array_map('strval', (array) $configured);
        $resolver = app(TenantResolver::class);

        return array_values(array_filter(array_unique($keys), fn (string $key) => $key !== '' && $resolver->allows($user, $key)));
    }
}
