<?php

namespace ESolution\LaravelAccounting\Exceptions;

class TaxCodeNotFoundException extends AccountingException
{
    public const STATUS = 422;

    public const ERROR_CODE = 'TAX_CODE_NOT_EFFECTIVE';

    public function __construct(string $code, string $date)
    {
        parent::__construct(__('accounting::tax.errors.code_not_effective', ['code' => $code, 'date' => $date]));
    }
}
