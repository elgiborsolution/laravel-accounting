<?php

namespace ESolution\LaravelAccounting\Events;

use ESolution\LaravelAccounting\Models\ClosingRun;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** A closing run finished: status completed (every item succeeded or skipped) or failed (some item failed). Dispatched after commit. */
class ClosingRunCompleted implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public ClosingRun $run) {}
}
