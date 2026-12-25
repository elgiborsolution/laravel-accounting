<?php

namespace ESolution\LaravelAccounting\Exceptions;

class JournalAlreadyReversedException extends AccountingException
{
    public const STATUS = 409;

    public const ERROR_CODE = 'JOURNAL_ALREADY_REVERSED';

    public function __construct(string $message = 'This journal has already been reversed.')
    {
        parent::__construct($message);
    }
}
