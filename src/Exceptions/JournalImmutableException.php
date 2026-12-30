<?php

namespace ESolution\LaravelAccounting\Exceptions;

use ESolution\LaravelAccounting\Support\Trans;

class JournalImmutableException extends AccountingException
{
    public const STATUS = 409;

    public const ERROR_CODE = 'JOURNAL_IMMUTABLE';

    public function __construct(?string $message = null)
    {
        parent::__construct($message ?? Trans::get('messages.journal.immutable'));
    }
}
