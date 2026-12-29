<?php

namespace ESolution\LaravelAccounting\Enums;

use ESolution\LaravelAccounting\Support\Trans;

enum PeriodStatus: string
{
    case OPEN = 'open';
    /** Closed for regular postings; users with periods.post_soft_closed may still post (adjusting entries). */
    case SOFT_CLOSED = 'soft_closed';
    /** Tutup buku: balances snapshotted, every posting refused. */
    case CLOSED = 'closed';

    public function label(): string
    {
        return Trans::get('enums.period_status.'.$this->value);
    }
}
