<?php

namespace ESolution\LaravelAccounting\Exceptions;

class AccountingConfigurationException extends AccountingException
{
    public const STATUS = 500;

    public const ERROR_CODE = 'ACCOUNTING_MISCONFIGURED';

    public function __construct(string $message = 'Accounting is not configured correctly.')
    {
        parent::__construct($message);
    }
}
