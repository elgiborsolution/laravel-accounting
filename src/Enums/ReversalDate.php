<?php

namespace ESolution\LaravelAccounting\Enums;

use ESolution\LaravelAccounting\Support\Trans;

/** Date of a reversal journal (JournalService::reverse() also accepts a Y-m-d date). */
enum ReversalDate: string
{
    case ORIGINAL = 'original';
    case TODAY = 'today';
    /** First day of the first open period after the original journal's month. */
    case NEXT_OPEN_PERIOD = 'next_open_period';

    public function label(): string
    {
        return Trans::get('enums.reversal_date.'.$this->value);
    }
}
