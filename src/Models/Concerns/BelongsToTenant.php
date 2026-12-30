<?php

namespace ESolution\LaravelAccounting\Models\Concerns;

use ESolution\LaravelAccounting\Support\AccountingTenancy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Column tenancy (accounting.tenancy.mode = column): every query is scoped to the current tenant and every
 * new row gets its key; without a resolved tenant both fail (TenantRequiredException). No-op in connection mode.
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope('accounting_tenant', function (Builder $query) {
            if (AccountingTenancy::columnMode()) {
                $query->where($query->getModel()->qualifyColumn(AccountingTenancy::COLUMN), AccountingTenancy::key());
            }
        });

        static::creating(function (Model $model) {
            if (AccountingTenancy::columnMode()) {
                // Always the resolved tenant: a row can never be written into another tenant.
                $model->setAttribute(AccountingTenancy::COLUMN, AccountingTenancy::key());
            }
        });

        static::updating(function (Model $model) {
            if ($model->isDirty(AccountingTenancy::COLUMN)) {
                $model->setAttribute(AccountingTenancy::COLUMN, $model->getOriginal(AccountingTenancy::COLUMN));
            }
        });
    }
}
