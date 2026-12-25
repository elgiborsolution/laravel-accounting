<?php

namespace ESolution\LaravelAccounting\Exceptions;

class FiscalYearNotClosableException extends AccountingException
{
    public const STATUS = 409;

    public const ERROR_CODE = 'FISCAL_YEAR_NOT_CLOSABLE';

    public function __construct(string $message = 'This fiscal year cannot be closed or reopened in its current state.')
    {
        parent::__construct($message);
    }
}
