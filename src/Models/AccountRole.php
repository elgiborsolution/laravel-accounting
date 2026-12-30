<?php

namespace ESolution\LaravelAccounting\Models;

use ESolution\LaravelAccounting\Models\Concerns\Audited;

/**
 * Role key -> account ("Pemetaan Akun"). scope_type '' is the default mapping; 'entity' | 'branch' |
 * 'counterparty' | 'product' rows override it for one scope_id.
 *
 * @property string $id
 * @property string $role_key
 * @property string $scope_type
 * @property string $scope_id
 * @property string|null $account_id
 */
class AccountRole extends MasterDataModel
{
    use Audited;

    protected string $baseTable = 'account_roles';

    protected $fillable = ['role_key', 'scope_type', 'scope_id', 'account_id'];

    protected $attributes = ['scope_type' => '', 'scope_id' => ''];

    public function account()
    {
        return $this->belongsTo(Account::class, 'account_id');
    }
}
