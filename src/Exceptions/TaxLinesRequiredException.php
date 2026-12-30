<?php

namespace ESolution\LaravelAccounting\Exceptions;

use ESolution\LaravelAccounting\Support\Trans;

/** A draft update would drop the draft's tax lines: resend them (`details.*.tax_lines`, may be empty to remove). */
class TaxLinesRequiredException extends AccountingException
{
    public const STATUS = 409;

    public const ERROR_CODE = 'TAX_LINES_REQUIRED';

    public function __construct()
    {
        parent::__construct(Trans::get('tax.errors.tax_lines_required'));
    }
}
