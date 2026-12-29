<?php

namespace ESolution\LaravelAccounting\Exceptions;

use ESolution\LaravelAccounting\Support\Trans;

class InvalidHierarchyException extends AccountingException
{
    public const STATUS = 422;

    public const ERROR_CODE = 'ACCOUNTING_INVALID_HIERARCHY';

    public function __construct(?string $message = null, array $replace = [])
    {
        parent::__construct($message ?? Trans::get('messages.invalid_hierarchy', $replace));
    }
}
