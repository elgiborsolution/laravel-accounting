<?php

namespace ESolution\LaravelAccounting\Models;

use ESolution\LaravelAccounting\Database\Factories\AccountFactory;
use ESolution\LaravelAccounting\Enums\AccountType;
use ESolution\LaravelAccounting\Support\Coa\AccountAttributes;
use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Exceptions\StructureLockedException;
use ESolution\LaravelAccounting\Models\Concerns\Audited;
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
    use Audited;
    use HasFactory;

    protected string $baseTable = 'accounts';

    /** Fields that restate history once the account has ledger lines (5.0 classification included). */
    public const STRUCTURAL_FIELDS = [
        'category_id', 'parent_id', 'account_type', 'normal_balance', 'is_contra',
        'current_class', 'cash_flow_activity', 'cash_flow_tag',
    ];

    /** Set only inside withoutStructureLock() (accounting:coa:migrate's validated, audited reclassification). */
    protected static bool $structureUnlocked = false;

    /** Structural fields the caller set in the current save (not filled by AccountAttributes defaults). */
    protected array $givenStructural = [];

    protected static function newFactory()
    {
        return AccountFactory::new();
    }

    protected static function booted(): void
    {
        // Explicit classification (5.0): defaults from parent/category, combination validated (422 on conflict).
        static::saving(function (Account $account) {
            // Before apply(): which structural values did the caller set (vs. filled from defaults)?
            $account->givenStructural = array_keys(array_filter(
                array_intersect_key($account->getDirty(), array_flip(self::STRUCTURAL_FIELDS)),
                fn ($value) => $value !== null
            ));
            AccountAttributes::apply($account);
        });

        static::updating(function (self $account) {
            if (static::$structureUnlocked) {
                return;
            }

            // An empty value (4.x account) may only be filled with its category default; anything else restates history.
            $category = $account->category_id ? AccountCategory::query()->find($account->category_id) : null;
            $defaults = $category ? AccountAttributes::categoryDefaults($category) : [];
            $changed = array_values(array_filter(
                array_intersect(self::STRUCTURAL_FIELDS, array_keys($account->getDirty())),
                fn ($field) => $account->getRawOriginal($field) !== null
                    || (in_array($field, $account->givenStructural, true) && (string) $account->getAttribute($field) !== (string) ($defaults[$field] ?? ''))
            ));

            if ($changed !== [] && self::anyHasLedgerLines([(string) $account->getKey()])) {
                throw new StructureLockedException(null, ['code' => $account->getOriginal('code'), 'fields' => implode(', ', $changed)]);
            }
        });
    }

    /**
     * Run $callback with the structural lock off. Only for explicit, validated reclassification
     * (accounting:coa:migrate); changes are still validated by AccountAttributes and written to the audit log.
     */
    public static function withoutStructureLock(callable $callback): mixed
    {
        $previous = static::$structureUnlocked;
        static::$structureUnlocked = true;

        try {
            return $callback();
        } finally {
            static::$structureUnlocked = $previous;
        }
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
        // 5.1: PSAK 221 monetary item (FX revaluation); null = derived from cash_flow_tag (FxRevaluationService::isMonetary()).
        'is_monetary',
    ];

    protected $casts = [
        'is_postable' => 'boolean',
        'status' => 'boolean',
        'is_contra' => 'boolean',
        'oci_recycle' => 'boolean',
        'sak_tiers' => 'array',
        'is_monetary' => 'boolean',
    ];

    /**
     * Does any of these accounts have posted (or reversed) journal lines?
     * shortcut: checks the transaction connection only; with a shared master DB other tenant databases are not searched.
     */
    public static function anyHasLedgerLines(array $accountIds): bool
    {
        if ($accountIds === []) {
            return false;
        }

        $lines = (new JournalEntryDetail)->getTable();
        $headers = (new JournalEntry)->getTable();

        return JournalEntryDetail::query()
            ->join($headers, $headers.'.id', '=', $lines.'.journal_entry_id')
            ->whereIn($lines.'.account_id', $accountIds)
            ->whereIn($headers.'.status', JournalStatus::ledgerValues())
            ->exists();
    }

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
