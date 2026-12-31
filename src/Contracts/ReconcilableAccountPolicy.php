<?php

namespace ESolution\LaravelAccounting\Contracts;

/**
 * Which accounts can be bank-reconciled (sessions can only be created for these). Bind your own implementation to
 * change the rule; the default allows accounts mapped to accounting.bank_reconciliation.roles or tagged cash (5.3).
 */
interface ReconcilableAccountPolicy
{
    /** @return list<string> account ids */
    public function accountIds(): array;
}
