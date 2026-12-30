<?php

namespace ESolution\LaravelAccounting\Models\Subledger;

use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\Concerns\Audited;
use ESolution\LaravelAccounting\Models\TransactionDataModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Rekonsiliasi bank session: one bank/cash account x statement period. Closed sessions are frozen (matches locked,
 * report_snapshot kept).
 *
 * @property string $id
 * @property string $account_id
 * @property \Illuminate\Support\Carbon $period_start
 * @property \Illuminate\Support\Carbon $period_end
 * @property string|null $statement_opening_balance
 * @property string $statement_closing_balance
 * @property string $status
 * @property string|null $notes
 * @property array|null $report_snapshot
 * @property \Illuminate\Support\Carbon|null $closed_at
 */
class BankReconciliation extends TransactionDataModel
{
    use Audited;

    public const OPEN = 'open';

    public const CLOSED = 'closed';

    protected string $baseTable = 'bank_reconciliations';

    protected $fillable = [
        'account_id', 'period_start', 'period_end', 'statement_opening_balance', 'statement_closing_balance', 'status',
        'notes', 'report_snapshot', 'created_by', 'closed_at', 'closed_by',
    ];

    protected $casts = [
        'period_start' => 'date',
        'period_end' => 'date',
        'statement_opening_balance' => 'decimal:2',
        'statement_closing_balance' => 'decimal:2',
        'report_snapshot' => 'array',
        'closed_at' => 'datetime',
    ];

    public function account()
    {
        return $this->belongsTo(Account::class, 'account_id');
    }

    /** @return HasMany<BankStatementLine, $this> */
    public function statementLines(): HasMany
    {
        return $this->hasMany(BankStatementLine::class, 'reconciliation_id');
    }

    /** @return HasMany<BankMatch, $this> */
    public function matches(): HasMany
    {
        return $this->hasMany(BankMatch::class, 'reconciliation_id');
    }
}
