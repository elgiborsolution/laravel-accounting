<?php

namespace ESolution\LaravelAccounting\Models\Subledger;

use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Models\TransactionDataModel;

/**
 * AR/AP open item (5.1 G5b): one posted journal line on a subledger account (piutang_usaha / utang_usaha / config
 * accounting.subledger.roles). The journal line stays immutable; only due_date, document_ref and open_amount change.
 *
 * @property string $id
 * @property string $journal_entry_id
 * @property string $journal_entry_detail_id
 * @property string $account_id
 * @property string $role_key
 * @property string $kind
 * @property string|null $counterparty_type
 * @property string|null $counterparty_id
 * @property string|null $entity_id
 * @property string|null $branch_id
 * @property \Illuminate\Support\Carbon $trx_date
 * @property \Illuminate\Support\Carbon $due_date
 * @property string|null $document_ref
 * @property string $side
 * @property string $amount
 * @property string $open_amount
 * @property string|null $currency_code
 * @property string|null $amount_foreign
 */
class OpenItem extends TransactionDataModel
{
    public const RECEIVABLE = 'receivable';

    public const PAYABLE = 'payable';

    protected string $baseTable = 'open_items';

    protected $fillable = [
        'journal_entry_id', 'journal_entry_detail_id', 'account_id', 'role_key', 'kind', 'counterparty_type',
        'counterparty_id', 'entity_id', 'branch_id', 'trx_date', 'due_date', 'document_ref', 'side', 'amount', 'open_amount',
        'currency_code', 'amount_foreign',
    ];

    protected $casts = [
        'trx_date' => 'date',
        'due_date' => 'date',
        'amount' => 'decimal:2',
        'open_amount' => 'decimal:2',
        'amount_foreign' => 'decimal:2',
    ];

    /** A charge (invoice / bill) raises the balance: debit on a receivable, credit on a payable. */
    public function isCharge(): bool
    {
        return ($this->kind === self::PAYABLE) === ($this->side === 'K');
    }

    public function journal()
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }
}
