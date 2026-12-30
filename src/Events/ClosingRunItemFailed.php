<?php

namespace ESolution\LaravelAccounting\Events;

use ESolution\LaravelAccounting\Models\ClosingRunItem;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** Closing one tenant of a run failed ($error = the stored last_error). Dispatched after commit. */
class ClosingRunItemFailed implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public ClosingRunItem $item, public string $error) {}
}
