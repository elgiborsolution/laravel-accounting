<?php

namespace ESolution\LaravelAccounting\Support;

use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\LaravelAccounting\Exceptions\TenantRequiredException;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * accounting.tenancy.mode: "connection" (database per tenant, tenant_id = '') or "column"
 * (shared database, tenant_id = TenantResolver::current(), required).
 */
final class AccountingTenancy
{
    public const COLUMN = 'tenant_id';

    public static function columnMode(): bool
    {
        return config('accounting.tenancy.mode', 'connection') === 'column';
    }

    /** Tenant key stored in tenant_id: '' in connection mode; the current tenant in column mode (fails closed). */
    public static function key(): string
    {
        if (! self::columnMode()) {
            return '';
        }

        $tenant = app(TenantResolver::class)->current();

        if ($tenant === null || $tenant === '') {
            throw new TenantRequiredException;
        }

        return $tenant;
    }

    /** Tenant used for cache tags and events: column key, else the initialized stancl tenant. */
    public static function current(): ?string
    {
        if (self::columnMode()) {
            return self::key();
        }

        if (function_exists('tenancy') && tenancy()->initialized && tenancy()->tenant) {
            $tenant = tenancy()->tenant;

            return (string) (method_exists($tenant, 'getTenantKey') ? $tenant->getTenantKey() : $tenant->getKey());
        }

        return null;
    }

    /**
     * Scope a query-builder query to the current tenant (column mode only).
     *
     * @template T of Builder
     *
     * @param  T  $query
     * @return T
     */
    public static function scope(Builder $query, ?string $table = null): Builder
    {
        if (self::columnMode()) {
            $query->where(($table !== null ? $table.'.' : '').self::COLUMN, self::key());
        }

        return $query;
    }
}
