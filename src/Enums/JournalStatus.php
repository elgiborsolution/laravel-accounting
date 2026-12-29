<?php

namespace ESolution\LaravelAccounting\Enums;

use ESolution\LaravelAccounting\Support\Trans;

enum JournalStatus: string
{
    case DRAFT = 'draft';
    case POSTED = 'posted';
    /** A posted journal that has been reversed: still part of the ledger (its reversal offsets it). */
    case REVERSED = 'reversed';

    /** Statuses whose lines are in the ledger (balances, reports, closing). */
    public static function ledgerValues(): array
    {
        return [self::POSTED->value, self::REVERSED->value];
    }

    public function inLedger(): bool
    {
        return $this !== self::DRAFT;
    }

    public function label(): string
    {
        return Trans::get('enums.journal_status.'.$this->value);
    }
}
