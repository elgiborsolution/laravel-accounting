<?php

namespace ESolution\LaravelAccounting\Models\Subledger;

use ESolution\LaravelAccounting\Models\TransactionDataModel;

/**
 * Book side of a bank match: one posted bank/cash journal line (reconciled at most once, unique per tenant).
 *
 * @property string $id
 * @property string $match_id
 * @property string $reconciliation_id
 * @property string $journal_entry_detail_id
 * @property string $amount
 */
class BankMatchLine extends TransactionDataModel
{
    protected string $baseTable = 'bank_match_lines';

    protected $fillable = ['match_id', 'reconciliation_id', 'journal_entry_detail_id', 'amount'];

    protected $casts = ['amount' => 'decimal:2'];
}
