<?php

namespace ESolution\LaravelAccounting\Exceptions;

/** An opening balance with different lines is already posted for this entity/branch/date (use replace). */
class OpeningBalanceConflictException extends AccountingException
{
    public const STATUS = 409;

    public const ERROR_CODE = 'ACCOUNTING_OPENING_BALANCE_CONFLICT';
}
