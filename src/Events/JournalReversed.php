<?php

namespace ESolution\LaravelAccounting\Events;

use ESolution\LaravelAccounting\Models\JournalEntry;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** $original is now status reversed and $reversal is its posted mirror. Dispatched after commit. */
class JournalReversed implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public JournalEntry $original, public JournalEntry $reversal, public ?string $tenantId = null) {}
}
