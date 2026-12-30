<?php

namespace ESolution\LaravelAccounting\Models;

/**
 * Budget line (acc_budget_lines): amount for one account x fiscal month (period 1..12) x optional project /
 * cost centre, in the account's normal-balance direction (revenue and expense budgets are both positive).
 *
 * @property string $id
 * @property string $budget_id
 * @property string $account_id
 * @property int $period
 * @property string|null $project_id
 * @property string|null $cost_center_id
 * @property string $amount
 */
class BudgetLine extends TransactionDataModel
{
    protected string $baseTable = 'budget_lines';

    protected $fillable = ['budget_id', 'account_id', 'period', 'project_id', 'cost_center_id', 'amount'];

    protected $casts = [
        'period' => 'integer',
        'amount' => 'decimal:2',
    ];
}
