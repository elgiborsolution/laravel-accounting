<?php

namespace ESolution\LaravelAccounting\Models;

use ESolution\LaravelAccounting\Database\Factories\AccountFactory;
use ESolution\LaravelAccounting\Enums\AccountType;
use ESolution\LaravelAccounting\Support\Coa\AccountAttributes;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * @property string $id
 * @property string|null $category_id
 * @property string|null $parent_id
 * @property string $code
 * @property string $name
 * @property int|null $level
 * @property bool $is_postable
 * @property bool $status
 * @property string|null $account_type
 * @property string|null $normal_balance
 * @property bool|null $is_contra null until first save (then false/true)
 * @property string|null $current_class
 * @property string|null $cash_flow_activity
 * @property string|null $cash_flow_tag
 * @property string|null $expense_function
 * @property string|null $expense_nature
 * @property bool|null $oci_recycle
 * @property string|null $fiscal_treatment
 * @property string|null $fiscal_line
 * @property string|null $psak118_category
 * @property mixed $sak_tiers json list of tiers (validated on save)
 * @property string|null $template_key
 */
class Account extends MasterDataModel
{
    use HasFactory;

    protected string $baseTable = 'accounts';

    protected static function newFactory()
    {
        return AccountFactory::new();
    }

    protected static function booted(): void
    {
        // Explicit classification (5.0): defaults from parent/category, combination validated (422 on conflict).
        static::saving(fn (Account $account) => AccountAttributes::apply($account));
    }

    protected $fillable = [
        'category_id',
        'parent_id',
        'code',
        'name',
        'is_postable',
        'status',
        'account_type',
        'normal_balance',
        'is_contra',
        'current_class',
        'cash_flow_activity',
        'cash_flow_tag',
        'expense_function',
        'expense_nature',
        'oci_recycle',
        'fiscal_treatment',
        'fiscal_line',
        'psak118_category',
        'sak_tiers',
        'template_key',
    ];

    protected $casts = [
        'is_postable' => 'boolean',
        'status' => 'boolean',
        'is_contra' => 'boolean',
        'oci_recycle' => 'boolean',
        'sak_tiers' => 'array',
    ];

    public function category()
    {
        return $this->belongsTo(AccountCategory::class, 'category_id');
    }

    public function parent()
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children()
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('code');
    }

    public function mappings()
    {
        return $this->hasMany(ServiceAccount::class, 'account_id');
    }

    public function type(): ?AccountType
    {
        return AccountType::tryFrom((string) $this->account_type);
    }
}
