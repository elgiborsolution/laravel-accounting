<?php

namespace ESolution\LaravelAccounting\Exceptions;

use ESolution\LaravelAccounting\Support\Trans;

class PeriodLockedException extends AccountingException
{
    public const STATUS = 409;

    public const ERROR_CODE = 'ACCOUNTING_PERIOD_LOCKED';

    public function __construct(?string $message = null)
    {
        parent::__construct($message ?? Trans::get('messages.period_locked'));
    }
}
