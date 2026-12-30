<?php

namespace ESolution\LaravelAccounting\Models;

use ESolution\LaravelAccounting\Enums\BudgetStatus;
use ESolution\LaravelAccounting\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Budget header (Anggaran, acc_budgets): one fiscal year, optional entity / branch, name + version, status
 * draft -> approved -> locked. Lines (BudgetLine) are monthly amounts per account. Written by BudgetService.
 *
 * @property string $id
 * @property int $fiscal_year
 * @property string $name
 * @property int $version
 * @property string|null $entity_id
 * @property string|null $branch_id
 * @property BudgetStatus $status
 * @property string|null $notes
 * @property string|null $approved_by
 * @property Carbon|null $approved_at
 * @property Carbon|null $locked_at
 */
class Budget extends TransactionDataModel
{
    use Audited;

    protected string $baseTable = 'budgets';

    protected $fillable = ['fiscal_year', 'name', 'version', 'entity_id', 'branch_id', 'status', 'notes', 'approved_by', 'approved_at', 'locked_at'];

    protected $casts = [
        'fiscal_year' => 'integer',
        'version' => 'integer',
        'status' => BudgetStatus::class,
        'approved_at' => 'datetime',
        'locked_at' => 'datetime',
    ];

    /** @return HasMany<BudgetLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(BudgetLine::class, 'budget_id')->orderBy('account_id')->orderBy('period');
    }
}
