<?php

namespace ESolution\LaravelAccounting\Models\Subledger;

use ESolution\LaravelAccounting\Models\TransactionDataModel;

/**
 * One imported bank statement (mutasi rekening) line; amount signed (money in > 0, money out < 0).
 *
 * @property string $id
 * @property string $reconciliation_id
 * @property string $account_id
 * @property \Illuminate\Support\Carbon $line_date
 * @property string|null $description
 * @property string|null $reference
 * @property string $amount
 * @property string|null $balance
 * @property string $line_hash
 * @property string|null $original_hash 5.4: import hash of a corrected line (dedupe tombstone)
 * @property string|null $match_id
 * @property string|null $journal_entry_id
 */
class BankStatementLine extends TransactionDataModel
{
    protected string $baseTable = 'bank_statement_lines';

    protected $hidden = ['tenant_id', 'line_hash', 'original_hash'];

    protected $fillable = ['reconciliation_id', 'account_id', 'line_date', 'description', 'reference', 'amount', 'balance', 'line_hash', 'match_id', 'journal_entry_id'];

    protected $casts = [
        'line_date' => 'date',
        'amount' => 'decimal:2',
        'balance' => 'decimal:2',
    ];
}
