<?php

namespace ESolution\LaravelAccounting\Exceptions;

use ESolution\LaravelAccounting\Support\Trans;

class JournalNotReversibleException extends AccountingException
{
    public const STATUS = 409;

    public const ERROR_CODE = 'JOURNAL_NOT_REVERSIBLE';

    public function __construct(?string $message = null)
    {
        parent::__construct($message ?? Trans::get('messages.journal.not_reversible'));
    }
}
