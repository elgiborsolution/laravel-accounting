<?php

namespace ESolution\LaravelAccounting\Events;

use ESolution\LaravelAccounting\Models\FiscalYearClosing;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** A fiscal year was closed (closing journal id in $closing->journal_entry_id, null when P&L was zero). After commit. */
class YearClosed implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public FiscalYearClosing $closing, public ?string $tenantId = null) {}
}
