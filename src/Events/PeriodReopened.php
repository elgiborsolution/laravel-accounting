<?php

namespace ESolution\LaravelAccounting\Events;

use ESolution\LaravelAccounting\Enums\PeriodStatus;
use ESolution\LaravelAccounting\Models\FiscalPeriod;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** A soft-closed or closed month ($previousStatus) is open again. Dispatched after commit. */
class PeriodReopened implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public FiscalPeriod $period, public PeriodStatus $previousStatus, public ?string $userId = null, public ?string $tenantId = null) {}
}
