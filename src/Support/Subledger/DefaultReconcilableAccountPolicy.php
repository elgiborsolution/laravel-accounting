<?php

namespace ESolution\LaravelAccounting\Support\Subledger;

use ESolution\LaravelAccounting\Contracts\ReconcilableAccountPolicy;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\AccountRole;

/** Accounts mapped (any scope) to accounting.bank_reconciliation.roles, or with cash_flow_tag = cash. */
class DefaultReconcilableAccountPolicy implements ReconcilableAccountPolicy
{
    public function accountIds(): array
    {
        $roles = (array) config('accounting.bank_reconciliation.roles', ['bank', 'kas', 'kas_kecil']);
        $mapped = AccountRole::query()->whereIn('role_key', $roles)->whereNotNull('account_id')->pluck('account_id')->map(fn ($id) => (string) $id);
        $tagged = Account::query()->where('cash_flow_tag', 'cash')->pluck('id')->map(fn ($id) => (string) $id);

        return $mapped->merge($tagged)->unique()->values()->all();
    }
}
