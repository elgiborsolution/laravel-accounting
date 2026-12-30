<?php

namespace ESolution\LaravelAccounting\Models;

use ESolution\LaravelAccounting\Exceptions\InvalidHierarchyException;
use ESolution\LaravelAccounting\Exceptions\StructureLockedException;
use ESolution\LaravelAccounting\Models\Concerns\Audited;
use ESolution\LaravelAccounting\Repositories\AccountCategoryRepository;
use ESolution\LaravelAccounting\Support\Trans;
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
    use Audited;

    protected string $baseTable = 'account_categories';

    /** Fields that restate history once an account under the category (or a descendant) has ledger lines. */
    public const STRUCTURAL_FIELDS = ['type', 'parent_id'];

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

    protected static function booted(): void
    {
        static::saving(function (self $category) {
            if ($category->exists && ! $category->isDirty(['type', 'parent_id'])) {
                return;
            }

            $category->assertValidHierarchy();
        });

        static::updating(function (self $category) {
            $changed = array_values(array_intersect(self::STRUCTURAL_FIELDS, array_keys($category->getDirty())));
            if ($changed === []) {
                return;
            }

            $categoryIds = $category->descendantCategories()->pluck('id')->push($category->getKey())->map(fn ($id) => (string) $id)->all();
            $accountIds = Account::query()->whereIn('category_id', $categoryIds)->pluck('id')->map(fn ($id) => (string) $id)->all();

            if (Account::anyHasLedgerLines($accountIds)) {
                throw new StructureLockedException(Trans::get('messages.category_structure_locked', [
                    'code' => $category->getOriginal('category_code'),
                    'fields' => implode(', ', $changed),
                ]));
            }
        });
    }

    /** Parent must not be itself or a descendant, and parent, self and children share one type. */
    protected function assertValidHierarchy(): void
    {
        $type = $this->attributes['type'] ?? null;

        if ($this->parent_id !== null) {
            $parent = self::query()->find($this->parent_id);
            $seen = [];

            for ($node = $parent; $node !== null; $node = $node->parent_id ? self::query()->find($node->parent_id) : null) {
                if (($this->exists && (string) $node->getKey() === (string) $this->getKey()) || isset($seen[$node->getKey()])) {
                    throw new InvalidHierarchyException(Trans::get('messages.category_parent_cycle'));
                }
                $seen[$node->getKey()] = true;
            }

            if ($parent && $type !== null && $parent->getRawOriginal('type') !== $type) {
                throw new InvalidHierarchyException(Trans::get('messages.category_type_mismatch', ['type' => strtoupper((string) $parent->getRawOriginal('type'))]));
            }
        }

        if ($this->exists && $this->isDirty('type')
            && self::query()->where('parent_id', $this->getKey())->where('type', '!=', $type)->exists()) {
            throw new InvalidHierarchyException(Trans::get('messages.category_type_mismatch', ['type' => strtoupper((string) $type)]));
        }
    }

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
