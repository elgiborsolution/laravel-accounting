<?php

namespace ESolution\LaravelAccounting\Exceptions;

class FiscalYearClosedException extends AccountingException
{
    public const STATUS = 409;

    public const ERROR_CODE = 'FISCAL_YEAR_CLOSED';

    public function __construct(string $message = 'This fiscal year is closed. Reopen the year first.')
    {
        parent::__construct($message);
    }
}
