<?php

namespace ESolution\LaravelAccounting\Exceptions;

use ESolution\LaravelAccounting\Support\Trans;

class StructureLockedException extends AccountingException
{
    public const STATUS = 409;

    public const ERROR_CODE = 'ACCOUNTING_STRUCTURE_LOCKED';

    public function __construct(?string $message = null, array $replace = [])
    {
        parent::__construct($message ?? Trans::get('messages.structure_locked', $replace));
    }
}
