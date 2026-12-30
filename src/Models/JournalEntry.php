<?php

namespace ESolution\LaravelAccounting\Models;

use ESolution\LaravelAccounting\Support\Trans;

use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Events\JournalPosted;
use ESolution\LaravelAccounting\Exceptions\JournalImmutableException;
use ESolution\LaravelAccounting\Services\DailyBalanceService;
use ESolution\LaravelAccounting\Support\AccountingTenancy;

/**
 * @property string $id
 * @property string $journal_no
 * @property \Illuminate\Support\Carbon $trx_date
 * @property string|null $service_id
 * @property string|null $source_type
 * @property string|null $source_id
 * @property string|null $reference_no
 * @property string|null $idempotency_key
 * @property string|null $idempotency_hash
 * @property string|null $description
 * @property \ESolution\LaravelAccounting\Enums\JournalStatus $status
 * @property string|null $posted_by
 * @property \Illuminate\Support\Carbon|null $posted_at
 * @property string|null $reversal_of_id
 * @property string|null $reversal_reason
 * @property \Illuminate\Support\Carbon|null $reversed_at
 * @property bool $is_reversal
 * @property string|null $entity_id
 * @property string|null $branch_id
 */
class JournalEntry extends TransactionDataModel
{
    protected string $baseTable = 'journal_entries';

    /** The only change allowed on a posted journal: marking it reversed. */
    protected const REVERSAL_MARK_FIELDS = ['status', 'reversed_at', 'updated_at'];

    // tenant_id: see AccountingModel; idempotency_hash: internal.
    protected $hidden = ['tenant_id', 'idempotency_hash'];

    protected $fillable = [
        'journal_no',
        'trx_date',
        'service_id',
        'source_type',
        'source_id',
        'reference_no',
        'idempotency_key',
        'idempotency_hash',
        'description',
        'status',
        'posted_by',
        'posted_at',
        'reversal_of_id',
        'reversal_reason',
        'reversed_at',
        'is_reversal',
        'entity_id',
        'branch_id',
    ];

    protected $casts = [
        'trx_date' => 'date',
        'status' => JournalStatus::class,
        'posted_at' => 'datetime',
        'reversed_at' => 'datetime',
        'is_reversal' => 'boolean',
    ];

    protected static function booted(): void
    {
        // Lifecycle: created as draft, then draft -> posted -> reversed only (the triggers enforce the same).
        static::creating(function (self $journal) {
            if (($journal->getAttributes()['status'] ?? JournalStatus::DRAFT->value) !== JournalStatus::DRAFT->value) {
                throw new JournalImmutableException(Trans::get('messages.journal_status_transition'));
            }
        });

        static::updating(function (self $journal) {
            if (! $journal->wasPostedOriginally()) {
                if ($journal->isDirty('status') && $journal->status !== JournalStatus::POSTED) {
                    throw new JournalImmutableException(Trans::get('messages.journal_status_transition'));
                }

                return;
            }

            $markReversed = $journal->getRawOriginal('status') === JournalStatus::POSTED->value
                && $journal->status === JournalStatus::REVERSED
                && array_diff(array_keys($journal->getDirty()), self::REVERSAL_MARK_FIELDS) === [];

            if (! $markReversed) {
                throw new JournalImmutableException;
            }
        });

        static::deleting(function (self $journal) {
            if ($journal->wasPostedOriginally()) {
                throw new JournalImmutableException;
            }
        });

        // Every path that posts a journal (service, closing, app code) keeps the daily balances in step.
        static::updated(function (self $journal) {
            if ($journal->getRawOriginal('status') === JournalStatus::DRAFT->value && $journal->status === JournalStatus::POSTED) {
                app(DailyBalanceService::class)->applyJournal($journal);
                event(new JournalPosted($journal, AccountingTenancy::current()));
            }
        });
    }

    /** Status as stored in the database (raw, not the cast enum) is posted or reversed: the journal is in the ledger. */
    public function wasPostedOriginally(): bool
    {
        return $this->exists && in_array($this->getRawOriginal('status'), JournalStatus::ledgerValues(), true);
    }

    public function details()
    {
        return $this->hasMany(JournalEntryDetail::class, 'journal_entry_id');
    }

    /** Tax lines (acc_journal_tax_lines) of every line of this journal. */
    public function taxLines()
    {
        return $this->hasMany(JournalTaxLine::class, 'journal_entry_id');
    }

    public function reversalOf()
    {
        return $this->belongsTo(self::class, 'reversal_of_id');
    }

    public function reversals()
    {
        return $this->hasMany(self::class, 'reversal_of_id');
    }

    public function getTypeAttribute(): string
    {
        return $this->is_reversal ? 'reversal' : 'journal';
    }
}
