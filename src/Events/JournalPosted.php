<?php

namespace ESolution\LaravelAccounting\Events;

use ESolution\LaravelAccounting\Models\JournalEntry;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** A journal became posted (manual, mapped, reversal or closing). Dispatched after the transaction commits. */
class JournalPosted implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public JournalEntry $journal, public ?string $tenantId = null) {}
}
