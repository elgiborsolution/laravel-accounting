<?php

namespace ESolution\LaravelAccounting\Models;

use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Exceptions\JournalImmutableException;

class JournalEntry extends TransactionDataModel
{
    protected string $baseTable = 'journal_entries';

    protected $fillable = [
        'journal_no',
        'trx_date',
        'service_id',
        'source_type',
        'source_id',
        'reference_no',
        'idempotency_key',
        'description',
        'status',
        'posted_by',
        'posted_at',
        'reversal_of_id',
        'reversal_reason',
        'reversed_at',
        'is_reversal',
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
        static::updating(function (self $journal) {
            if ($journal->wasPostedOriginally() && $journal->isDirty()) {
                throw new JournalImmutableException;
            }
        });

        static::deleting(function (self $journal) {
            if ($journal->wasPostedOriginally()) {
                throw new JournalImmutableException;
            }
        });
    }

    /** Status as stored in the database (raw, not the cast enum). */
    public function wasPostedOriginally(): bool
    {
        return $this->exists && $this->getRawOriginal('status') === JournalStatus::POSTED->value;
    }

    public function details()
    {
        return $this->hasMany(JournalEntryDetail::class, 'journal_entry_id');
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
