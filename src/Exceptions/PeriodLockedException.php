<?php

namespace ESolution\LaravelAccounting\Exceptions;

class PeriodLockedException extends AccountingException
{
    public const STATUS = 409;

    public const ERROR_CODE = 'ACCOUNTING_PERIOD_LOCKED';

    public function __construct(string $message = 'Accounting period is closed and locked for modifications.')
    {
        parent::__construct($message);
    }
}
