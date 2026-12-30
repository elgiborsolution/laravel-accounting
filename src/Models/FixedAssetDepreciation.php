<?php

namespace ESolution\LaravelAccounting\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One posted depreciation / amortisation of an asset for a period (acc_fixed_asset_depreciations). The unique
 * (tenant, asset, period) key makes the monthly run idempotent; the row is deleted when its journal is reversed.
 *
 * @property string $id
 * @property string $fixed_asset_id
 * @property string $period
 * @property string $amount
 * @property string $expense_account_id
 * @property string $accumulated_account_id
 * @property string $journal_entry_id
 */
class FixedAssetDepreciation extends TransactionDataModel
{
    protected string $baseTable = 'fixed_asset_depreciations';

    protected $fillable = ['fixed_asset_id', 'period', 'amount', 'expense_account_id', 'accumulated_account_id', 'journal_entry_id'];

    protected $casts = ['amount' => 'decimal:2'];

    /** @return BelongsTo<FixedAsset, $this> */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(FixedAsset::class, 'fixed_asset_id');
    }
}
