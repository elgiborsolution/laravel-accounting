<?php

namespace ESolution\LaravelAccounting\Exceptions;

use ESolution\LaravelAccounting\Support\Trans;

/** A concurrent request created the same budget version (year x entity x branch x name x version): retry. */
class BudgetConflictException extends AccountingException
{
    public const STATUS = 409;

    public const ERROR_CODE = 'BUDGET_VERSION_CONFLICT';

    public function __construct()
    {
        parent::__construct(Trans::get('budgets.errors.conflict'));
    }
}
