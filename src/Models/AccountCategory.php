<?php

namespace ESolution\LaravelAccounting\Models;

use ESolution\LaravelAccounting\Repositories\AccountCategoryRepository;
use Illuminate\Support\Collection;

/**
 * @property string $id
 * @property string|null $parent_id
 * @property string $category_code
 * @property string $category_name
 * @property string $type
 * @property array<string, mixed>|null $account_defaults
 */
class AccountCategory extends MasterDataModel
{
    protected string $baseTable = 'account_categories';

    protected $fillable = [
        'parent_id',
        'type',
        'category_code',
        'category_name',
        'report_type',
        'sequence_no',
        'status',
        'account_defaults',
    ];

    protected $casts = [
        'status' => 'boolean',
        // Defaults for accounts created in this category (account_type, current_class, cash_flow_tag, ...).
        'account_defaults' => 'array',
    ];

    public function setTypeAttribute($value)
    {
        $this->attributes['type'] = strtolower((string) $value);
    }

    public function getTypeAttribute($value)
    {
        return $value ? strtoupper($value) : $value;
    }

    public function parent()
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children()
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('sequence_no')->orderBy('category_name');
    }

    public function accounts()
    {
        return $this->hasMany(Account::class, 'category_id')->orderBy('code');
    }

    public function descendantCategories(): Collection
    {
        return app(AccountCategoryRepository::class)->getDescendants($this);
    }

    public function lineage(): Collection
    {
        return app(AccountCategoryRepository::class)->buildLineage($this);
    }
}
