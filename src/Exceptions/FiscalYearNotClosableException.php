<?php

namespace ESolution\LaravelAccounting\Exceptions;

use ESolution\LaravelAccounting\Support\Trans;

class FiscalYearNotClosableException extends AccountingException
{
    public const STATUS = 409;

    public const ERROR_CODE = 'FISCAL_YEAR_NOT_CLOSABLE';

    public function __construct(?string $message = null)
    {
        parent::__construct($message ?? Trans::get('messages.year_not_closable'));
    }
}
