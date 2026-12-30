<?php

namespace ESolution\LaravelAccounting\Models;

use LogicException;

/**
 * Append-only record of a month reopened through ClosingService::reopenMonth() (who, when, why, and the
 * close it undid). Per tenant; kept like the audit log (never purged by the package).
 *
 * @property string $id
 * @property int $year
 * @property int $month
 * @property string $previous_status
 * @property \Illuminate\Support\Carbon|null $closed_at
 * @property string|null $closed_by
 * @property \Illuminate\Support\Carbon $reopened_at
 * @property string|null $reopened_by
 * @property string|null $reason
 */
class PeriodReopenHistory extends TransactionDataModel
{
    protected string $baseTable = 'period_reopen_histories';

    protected $fillable = ['year', 'month', 'previous_status', 'closed_at', 'closed_by', 'reopened_at', 'reopened_by', 'reason'];

    protected $casts = [
        'year' => 'integer',
        'month' => 'integer',
        'closed_at' => 'datetime',
        'reopened_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Period reopen history is append-only.'));
        static::deleting(fn () => throw new LogicException('Period reopen history is append-only.'));
    }
}
