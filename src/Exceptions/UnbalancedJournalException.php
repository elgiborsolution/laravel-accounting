<?php

namespace ESolution\LaravelAccounting\Exceptions;

class UnbalancedJournalException extends AccountingException
{
    public const STATUS = 422;

    public const ERROR_CODE = 'JOURNAL_UNBALANCED';

    public function __construct(string $message = 'Journal is not balanced.')
    {
        parent::__construct($message);
    }
}
