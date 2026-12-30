<?php

namespace ESolution\LaravelAccounting\Models;

use ESolution\LaravelAccounting\Enums\FiscalGroup;
use ESolution\LaravelAccounting\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Fixed asset category (acc_fixed_asset_categories): defaults for new assets (commercial method and life, fiscal
 * group and method) and optional accounts; a null account falls back to the account role. Audited.
 *
 * @property string $id
 * @property string $code
 * @property string $name
 * @property string $method
 * @property int|null $useful_life_months
 * @property string|null $declining_rate
 * @property FiscalGroup $fiscal_group
 * @property string $fiscal_method
 * @property string|null $asset_account_id
 * @property string|null $accumulated_account_id
 * @property string|null $expense_account_id
 * @property bool $is_active
 */
class FixedAssetCategory extends TransactionDataModel
{
    use Audited;

    public const METHODS = ['straight_line', 'declining_balance', 'none'];

    public const FISCAL_METHODS = ['straight_line', 'declining_balance'];

    protected string $baseTable = 'fixed_asset_categories';

    protected $fillable = [
        'code', 'name', 'method', 'useful_life_months', 'declining_rate', 'fiscal_group', 'fiscal_method',
        'asset_account_id', 'accumulated_account_id', 'expense_account_id', 'is_active',
    ];

    protected $casts = [
        'useful_life_months' => 'integer',
        'declining_rate' => 'decimal:4',
        'fiscal_group' => FiscalGroup::class,
        'is_active' => 'boolean',
    ];

    /** @return HasMany<FixedAsset, $this> */
    public function assets(): HasMany
    {
        return $this->hasMany(FixedAsset::class, 'category_id');
    }
}
