<?php

namespace ESolution\LaravelAccounting\Models;

use ESolution\LaravelAccounting\Models\Concerns\BelongsToTenant;
use ESolution\LaravelAccounting\Support\AccountingTenancy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;

abstract class AccountingModel extends Model
{
    use BelongsToTenant;
    use HasUuid;

    protected string $baseTable = '';

    /** tenant_id is internal ('' in connection mode); the tenant is never taken from or shown to clients. */
    protected $hidden = ['tenant_id'];

    public function getTable()
    {
        if ($this->table !== null) {
            return $this->table;
        }

        return config('accounting.table_prefix', 'acc_').$this->baseTable;
    }

    public static function validationTable(): string
    {
        // @phpstan-ignore-next-line
        $model = new static;
        $connection = $model->getConnectionName();
        $table = $model->getTable();

        return $connection ? $connection.'.'.$table : $table;
    }

    /** `exists` validation rule on this model's table, limited to the current tenant in column mode. */
    public static function existsRule(string $column = 'id'): Exists
    {
        $rule = Rule::exists(static::validationTable(), $column);

        return AccountingTenancy::columnMode() ? $rule->where(AccountingTenancy::COLUMN, AccountingTenancy::key()) : $rule;
    }

    /** `unique` validation rule on this model's table, per tenant in column mode. */
    public static function uniqueRule(string $column): Unique
    {
        $rule = Rule::unique(static::validationTable(), $column);

        return AccountingTenancy::columnMode() ? $rule->where(AccountingTenancy::COLUMN, AccountingTenancy::key()) : $rule;
    }
}
