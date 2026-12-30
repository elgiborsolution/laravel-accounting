<?php

namespace ESolution\LaravelAccounting\Exceptions;

use ESolution\LaravelAccounting\Support\Trans;

/** Another closing run of the same period is pending or running, or the run is in the wrong state. */
class ClosingRunConflictException extends AccountingException
{
    public const STATUS = 409;

    public const ERROR_CODE = 'ACCOUNTING_CLOSING_RUN_CONFLICT';

    public function __construct(?string $message = null, array $replace = [])
    {
        parent::__construct($message ?? Trans::get('closing_runs.errors.active', $replace));
    }
}
