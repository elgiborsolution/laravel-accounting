<?php

namespace ESolution\LaravelAccounting\Events;

use ESolution\LaravelAccounting\Enums\PeriodStatus;
use ESolution\LaravelAccounting\Models\FiscalPeriod;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** A month was soft-closed ($status SOFT_CLOSED) or closed (CLOSED). Dispatched after commit. */
class PeriodClosed implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public FiscalPeriod $period, public PeriodStatus $status, public ?string $userId = null, public ?string $tenantId = null) {}
}
