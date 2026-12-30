<?php

namespace ESolution\LaravelAccounting\Models\Subledger;

use ESolution\LaravelAccounting\Models\Concerns\Audited;
use ESolution\LaravelAccounting\Models\TransactionDataModel;

/**
 * Settlement of a debit open item by a credit open item (same account and counterparty). Never deleted: a release
 * (reversal or manual) sets released_on, so aging as of an earlier date stays reproducible.
 *
 * @property string $id
 * @property string $debit_item_id
 * @property string $credit_item_id
 * @property string $amount
 * @property \Illuminate\Support\Carbon $effective_date
 * @property string $method
 * @property \Illuminate\Support\Carbon|null $released_on
 */
class OpenItemAllocation extends TransactionDataModel
{
    use Audited;

    protected string $baseTable = 'open_item_allocations';

    protected $fillable = ['debit_item_id', 'credit_item_id', 'amount', 'effective_date', 'method', 'released_on', 'created_by', 'released_by'];

    protected $casts = [
        'effective_date' => 'date',
        'released_on' => 'date',
        'amount' => 'decimal:2',
    ];
}
