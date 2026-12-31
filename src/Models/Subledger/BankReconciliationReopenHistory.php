<?php

namespace ESolution\LaravelAccounting\Models\Subledger;

use ESolution\LaravelAccounting\Models\TransactionDataModel;
use LogicException;

/**
 * Append-only record of a closed bank reconciliation reopened through BankReconciliationService::reopen(): who, when,
 * why, the close it undid and the report it had frozen. Per tenant; never purged by the package (5.3).
 *
 * @property string $id
 * @property string $reconciliation_id
 * @property string $account_id
 * @property \Illuminate\Support\Carbon $period_start
 * @property \Illuminate\Support\Carbon $period_end
 * @property \Illuminate\Support\Carbon|null $closed_at
 * @property string|null $closed_by
 * @property \Illuminate\Support\Carbon $reopened_at
 * @property string|null $reopened_by
 * @property string $reason
 * @property array|null $report_snapshot
 */
class BankReconciliationReopenHistory extends TransactionDataModel
{
    protected string $baseTable = 'bank_reconciliation_reopen_histories';

    protected $fillable = ['reconciliation_id', 'account_id', 'period_start', 'period_end', 'closed_at', 'closed_by', 'reopened_at', 'reopened_by', 'reason', 'report_snapshot'];

    protected $casts = [
        'period_start' => 'date',
        'period_end' => 'date',
        'closed_at' => 'datetime',
        'reopened_at' => 'datetime',
        'report_snapshot' => 'array',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Bank reconciliation reopen history is append-only.'));
        static::deleting(fn () => throw new LogicException('Bank reconciliation reopen history is append-only.'));
    }
}
