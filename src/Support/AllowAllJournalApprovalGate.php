<?php

namespace ESolution\LaravelAccounting\Support;

use ESolution\LaravelAccounting\Contracts\JournalApprovalGate;
use ESolution\LaravelAccounting\Models\JournalEntry;

/** Default: no approval step. */
final class AllowAllJournalApprovalGate implements JournalApprovalGate
{
    public function allows(JournalEntry $journal): bool
    {
        return true;
    }
}
