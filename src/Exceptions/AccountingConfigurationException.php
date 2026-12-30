<?php

namespace ESolution\LaravelAccounting\Exceptions;

use ESolution\LaravelAccounting\Support\Trans;

class AccountingConfigurationException extends AccountingException
{
    public const STATUS = 500;

    public const ERROR_CODE = 'ACCOUNTING_MISCONFIGURED';

    public function __construct(?string $message = null)
    {
        parent::__construct($message ?? Trans::get('messages.configuration_invalid'));
    }
}
