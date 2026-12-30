<?php

namespace ESolution\LaravelAccounting\Models;

use ESolution\LaravelAccounting\Enums\FiscalGroup;
use ESolution\LaravelAccounting\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Fixed asset (acc_fixed_assets): Aset Tetap or Aset Takberwujud (fiscal group takberwujud_*). Audited.
 * Financial fields are locked once a depreciation is posted or the asset is disposed.
 *
 * @property string $id
 * @property string $category_id
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property string|null $entity_id
 * @property string|null $branch_id
 * @property Carbon $acquisition_date
 * @property string $cost
 * @property string $residual_value
 * @property string $method
 * @property int|null $useful_life_months
 * @property string|null $declining_rate
 * @property FiscalGroup $fiscal_group
 * @property string $fiscal_method
 * @property int|null $fiscal_useful_life_months
 * @property string|null $opening_period
 * @property string $status
 * @property Carbon|null $disposed_at
 * @property string|null $disposal_type
 * @property string|null $disposal_proceeds
 * @property string|null $disposal_journal_id
 * @property string|null $asset_account_id
 * @property string|null $accumulated_account_id
 * @property-read FixedAssetCategory $category
 * @property-read \Illuminate\Database\Eloquent\Collection<int, FixedAssetDepreciation> $depreciations
 */
class FixedAsset extends TransactionDataModel
{
    use Audited;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_DISPOSED = 'disposed';

    public const DISPOSAL_TYPES = ['sale', 'write_off'];

    /** Fields fixed once the asset has a posted depreciation or is disposed (the schedule depends on them). */
    public const LOCKED_FIELDS = [
        'category_id', 'entity_id', 'branch_id', 'acquisition_date', 'cost', 'residual_value', 'method', 'useful_life_months',
        'declining_rate', 'fiscal_group', 'fiscal_method', 'fiscal_useful_life_months', 'opening_period',
    ];

    protected string $baseTable = 'fixed_assets';

    protected $fillable = [
        'category_id', 'code', 'name', 'description', 'entity_id', 'branch_id', 'acquisition_date', 'cost', 'residual_value',
        'method', 'useful_life_months', 'declining_rate', 'fiscal_group', 'fiscal_method', 'fiscal_useful_life_months', 'opening_period',
    ];

    protected $casts = [
        'acquisition_date' => 'date:Y-m-d',
        'disposed_at' => 'date:Y-m-d',
        'cost' => 'decimal:2',
        'residual_value' => 'decimal:2',
        'disposal_proceeds' => 'decimal:2',
        'declining_rate' => 'decimal:4',
        'useful_life_months' => 'integer',
        'fiscal_useful_life_months' => 'integer',
        'fiscal_group' => FiscalGroup::class,
    ];

    /** @return BelongsTo<FixedAssetCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(FixedAssetCategory::class, 'category_id');
    }

    /** @return HasMany<FixedAssetDepreciation, $this> */
    public function depreciations(): HasMany
    {
        return $this->hasMany(FixedAssetDepreciation::class, 'fixed_asset_id');
    }
}
