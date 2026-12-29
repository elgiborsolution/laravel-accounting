<?php

namespace ESolution\LaravelAccounting\Events;

use ESolution\LaravelAccounting\Models\JournalEntry;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** A closed fiscal year was reopened; $reversal reverses its closing journal (null if there was none). After commit. */
class YearReopened implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public int $fiscalYear, public ?JournalEntry $reversal, public ?string $tenantId = null) {}
}
