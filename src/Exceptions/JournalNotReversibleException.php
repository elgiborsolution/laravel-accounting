<?php

namespace ESolution\LaravelAccounting\Exceptions;

class JournalNotReversibleException extends AccountingException
{
    public const STATUS = 409;

    public const ERROR_CODE = 'JOURNAL_NOT_REVERSIBLE';

    public function __construct(string $message = 'This journal cannot be reversed.')
    {
        parent::__construct($message);
    }
}
