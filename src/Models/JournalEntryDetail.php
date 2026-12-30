<?php

namespace ESolution\LaravelAccounting\Models;

use ESolution\LaravelAccounting\Exceptions\InvalidJournalLineException;
use ESolution\LaravelAccounting\Exceptions\JournalImmutableException;
use ESolution\LaravelAccounting\Support\Money;
use ESolution\LaravelAccounting\Support\Trans;

/**
 * @property string $id
 * @property string $journal_entry_id
 * @property string $account_id
 * @property string|null $description
 * @property string|null $project_id
 * @property string|null $cost_center_id
 * @property string|null $counterparty_type
 * @property string|null $counterparty_id
 * @property string|null $currency_code
 */
class JournalEntryDetail extends TransactionDataModel
{
    protected string $baseTable = 'journal_entry_details';

    protected $fillable = [
        'journal_entry_id',
        'account_id',
        'debit',
        'credit',
        'description',
        'project_id',
        'cost_center_id',
        'counterparty_type',
        'counterparty_id',
        'currency_code',
        'exchange_rate',
        'debit_foreign',
        'credit_foreign',
    ];

    protected $casts = [
        'debit' => 'decimal:2',
        'credit' => 'decimal:2',
        'exchange_rate' => 'decimal:6',
        'debit_foreign' => 'decimal:2',
        'credit_foreign' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        // Query-builder mass updates/deletes bypass model events; MySQL/PostgreSQL triggers still refuse them.
        $guard = function (self $detail) {
            // Old parent (update/delete) and new parent (create, or moving a line on update).
            $headerIds = array_unique(array_filter([$detail->getOriginal('journal_entry_id'), $detail->journal_entry_id]));

            foreach ($headerIds as $headerId) {
                if (JournalEntry::query()->find($headerId)?->wasPostedOriginally()) {
                    throw new JournalImmutableException;
                }
            }
        };

        // Same rule as the database CHECK constraint (MySQL/PostgreSQL): no negatives, exactly one side > 0.
        // Checked after the immutability guard, so a posted line always reports JournalImmutableException.
        $sides = function (self $detail) {
            $debit = Money::of($detail->getAttributes()['debit'] ?? 0);
            $credit = Money::of($detail->getAttributes()['credit'] ?? 0);

            if (Money::cmp($debit, '0') < 0 || Money::cmp($credit, '0') < 0 || Money::isZero($debit) === Money::isZero($credit)) {
                throw new InvalidJournalLineException(Trans::get('messages.line_amount_sides'));
            }
        };

        static::creating(function (self $detail) use ($guard, $sides) {
            $guard($detail);
            $sides($detail);
        });
        static::updating(function (self $detail) use ($guard, $sides) {
            $guard($detail);
            $sides($detail);
        });
        static::deleting($guard);
    }

    public function header()
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function taxLines()
    {
        return $this->hasMany(JournalTaxLine::class, 'journal_entry_detail_id');
    }
}
