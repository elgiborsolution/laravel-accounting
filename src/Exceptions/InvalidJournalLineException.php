<?php

namespace ESolution\LaravelAccounting\Exceptions;

class InvalidJournalLineException extends AccountingException
{
    public const STATUS = 422;

    public const ERROR_CODE = 'JOURNAL_INVALID_LINE';

    public function __construct(string $message = 'Journal line is invalid.')
    {
        parent::__construct($message);
    }
}
