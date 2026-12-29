<?php

namespace ESolution\LaravelAccounting\Exceptions;

use ESolution\LaravelAccounting\Support\Trans;

class TenantRequiredException extends AccountingException
{
    public const STATUS = 403;

    public const ERROR_CODE = 'ACCOUNTING_TENANT_REQUIRED';

    public function __construct(?string $message = null, array $replace = [])
    {
        parent::__construct($message ?? Trans::get('messages.tenant_required', $replace));
    }
}
