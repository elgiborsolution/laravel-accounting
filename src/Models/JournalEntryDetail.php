<?php

namespace ESolution\LaravelAccounting\Models;

use ESolution\LaravelAccounting\Exceptions\ImmutableJournalException;

class JournalEntryDetail extends TransactionDataModel
{
    protected string $baseTable = 'journal_entry_details';

    protected $fillable = [
        'journal_entry_id',
        'account_id',
        'debit',
        'credit',
        'description',
    ];

    protected $casts = [
        'debit' => 'decimal:2',
        'credit' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        $guard = function (self $detail) {
            $headerId = $detail->getOriginal('journal_entry_id') ?? $detail->journal_entry_id;
            $header = $headerId ? JournalEntry::query()->find($headerId) : null;

            if ($header?->wasPostedOriginally()) {
                throw new ImmutableJournalException;
            }
        };

        static::updating($guard);
        static::deleting($guard);
    }

    public function header()
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

}
