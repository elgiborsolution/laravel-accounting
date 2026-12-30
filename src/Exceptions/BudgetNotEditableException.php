<?php

namespace ESolution\LaravelAccounting\Exceptions;

use ESolution\LaravelAccounting\Support\Trans;

/** The budget is not in the state the action needs (only drafts are edited or deleted; draft -> approved -> locked). */
class BudgetNotEditableException extends AccountingException
{
    public const STATUS = 409;

    public const ERROR_CODE = 'BUDGET_STATUS_INVALID';

    public function __construct(string $status, string $action)
    {
        parent::__construct(Trans::get('budgets.errors.status', ['status' => Trans::get('budgets.status.'.$status), 'action' => Trans::get('budgets.actions.'.$action)]));
    }
}
