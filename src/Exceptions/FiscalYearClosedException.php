<?php

namespace ESolution\LaravelAccounting\Exceptions;

use ESolution\LaravelAccounting\Support\Trans;

class FiscalYearClosedException extends AccountingException
{
    public const STATUS = 409;

    public const ERROR_CODE = 'FISCAL_YEAR_CLOSED';

    public function __construct(?string $message = null)
    {
        parent::__construct($message ?? Trans::get('messages.year_closed'));
    }
}
