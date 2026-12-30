<?php

namespace ESolution\LaravelAccounting\Models\Subledger;

use ESolution\LaravelAccounting\Models\Concerns\Audited;
use ESolution\LaravelAccounting\Models\TransactionDataModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A match group: statement lines (match_id) and book lines (BankMatchLine) whose signed totals are equal
 * (1:1, 1:n, n:1, n:n).
 *
 * @property string $id
 * @property string $reconciliation_id
 * @property string $account_id
 * @property string $method
 * @property string $amount
 */
class BankMatch extends TransactionDataModel
{
    use Audited;

    protected string $baseTable = 'bank_matches';

    protected $fillable = ['reconciliation_id', 'account_id', 'method', 'amount', 'created_by'];

    protected $casts = ['amount' => 'decimal:2'];

    /** @return HasMany<BankMatchLine, $this> */
    public function bookLines(): HasMany
    {
        return $this->hasMany(BankMatchLine::class, 'match_id');
    }

    /** @return HasMany<BankStatementLine, $this> */
    public function statementLines(): HasMany
    {
        return $this->hasMany(BankStatementLine::class, 'match_id');
    }
}
