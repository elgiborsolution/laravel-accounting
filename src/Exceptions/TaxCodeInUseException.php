<?php

namespace ESolution\LaravelAccounting\Exceptions;

class TaxCodeInUseException extends AccountingException
{
    public const STATUS = 409;

    public const ERROR_CODE = 'TAX_CODE_IN_USE';

    public function __construct(string $code)
    {
        parent::__construct(__('accounting::tax.errors.code_in_use', ['code' => $code]));
    }
}
