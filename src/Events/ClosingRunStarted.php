<?php

namespace ESolution\LaravelAccounting\Events;

use ESolution\LaravelAccounting\Models\ClosingRun;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** A closing run started (also after retryFailed()). Dispatched after commit. */
class ClosingRunStarted implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public ClosingRun $run) {}
}
