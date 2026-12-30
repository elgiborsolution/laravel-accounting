<?php

namespace ESolution\LaravelAccounting\Exceptions;

use ESolution\LaravelAccounting\Support\Trans;

/** Subledger / bank reconciliation state conflict (closed session, line already matched or allocated). */
class SubledgerStateException extends AccountingException
{
    public const STATUS = 409;

    public const ERROR_CODE = 'ACCOUNTING_SUBLEDGER_STATE';

    public function __construct(?string $message = null, array $replace = [])
    {
        parent::__construct($message ?? Trans::get('subledger.errors.state', $replace));
    }
}
