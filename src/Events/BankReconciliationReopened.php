<?php

namespace ESolution\LaravelAccounting\Events;

use ESolution\LaravelAccounting\Models\Subledger\BankReconciliation;
use ESolution\LaravelAccounting\Models\Subledger\BankReconciliationReopenHistory;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** A closed bank reconciliation is open again ($history holds the frozen report). Dispatched after commit (5.3). */
class BankReconciliationReopened implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public BankReconciliation $reconciliation, public BankReconciliationReopenHistory $history, public ?string $userId = null, public ?string $tenantId = null) {}
}
