<?php

namespace ESolution\LaravelAccounting\Support\Consolidation;

use Closure;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\LaravelAccounting\Contracts\TenantRunner;
use ESolution\LaravelAccounting\Exceptions\TenantRequiredException;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Support\AccountingTenancy;
use ESolution\LaravelAccounting\Support\Trans;

/**
 * Column tenancy: TenantResolver::runAs($key). keys(): accounting.consolidation.tenant_keys when set, else every
 * tenant_id that has a chart of accounts. A key without a chart of accounts is refused (reported as failed).
 */
class ColumnTenantRunner implements TenantRunner
{
    public function keys(): array
    {
        $configured = config('accounting.consolidation.tenant_keys');
        if (is_array($configured) && $configured !== []) {
            return array_values(array_unique(array_map('strval', $configured)));
        }

        return Account::query()->withoutGlobalScopes()->where(AccountingTenancy::COLUMN, '!=', '')
            ->distinct()->orderBy(AccountingTenancy::COLUMN)->pluck(AccountingTenancy::COLUMN)->map(fn ($id) => (string) $id)->values()->all();
    }

    public function run(string $key, Closure $callback): mixed
    {
        if (! Account::query()->withoutGlobalScopes()->where(AccountingTenancy::COLUMN, $key)->exists()) {
            throw new TenantRequiredException(Trans::get('consolidation.tenant_not_found', ['tenant' => $key]));
        }

        return app(TenantResolver::class)->runAs($key, $callback);
    }
}
