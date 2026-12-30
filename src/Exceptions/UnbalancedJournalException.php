<?php

namespace ESolution\LaravelAccounting\Exceptions;

use ESolution\LaravelAccounting\Support\Trans;

class UnbalancedJournalException extends AccountingException
{
    public const STATUS = 422;

    public const ERROR_CODE = 'JOURNAL_UNBALANCED';

    public function __construct(?string $message = null)
    {
        parent::__construct($message ?? Trans::get('messages.journal.unbalanced_generic'));
    }
}
