<?php

namespace ESolution\LaravelAccounting\Models;

use ESolution\LaravelAccounting\Exceptions\JournalImmutableException;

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
        // Note: query-builder mass updates/deletes (JournalEntryDetail::query()->update(...)) bypass model events.
        $guard = function (self $detail) {
            // Old parent (update/delete) and new parent (create, or moving a line on update).
            $headerIds = array_unique(array_filter([$detail->getOriginal('journal_entry_id'), $detail->journal_entry_id]));

            foreach ($headerIds as $headerId) {
                if (JournalEntry::query()->find($headerId)?->wasPostedOriginally()) {
                    throw new JournalImmutableException;
                }
            }
        };

        static::creating($guard);
        static::updating($guard);
        static::deleting($guard);
    }

    public function header()
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

}
