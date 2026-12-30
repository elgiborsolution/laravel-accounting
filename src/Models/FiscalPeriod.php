<?php

namespace ESolution\LaravelAccounting\Models;

use ESolution\LaravelAccounting\Enums\PeriodStatus;
use ESolution\LaravelAccounting\Models\Concerns\Audited;

/**
 * @property string $id
 * @property int $year
 * @property int $month
 * @property \Illuminate\Support\Carbon|null $start_date
 * @property \Illuminate\Support\Carbon|null $end_date
 * @property bool $is_closed
 * @property \Illuminate\Support\Carbon|null $closed_at
 * @property string|null $closed_by
 * @property \Illuminate\Support\Carbon|null $soft_closed_at
 * @property string|null $soft_closed_by
 */
class FiscalPeriod extends TransactionDataModel
{
    use Audited;

    protected string $baseTable = 'fiscal_periods';

    protected $fillable = [
        'year',
        'month',
        'start_date',
        'end_date',
        'is_closed',
        'closed_at',
        'closed_by',
        'soft_closed_at',
        'soft_closed_by',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'is_closed' => 'boolean',
        'closed_at' => 'datetime',
        'soft_closed_at' => 'datetime',
    ];

    protected $appends = ['period_status'];

    public function status(): PeriodStatus
    {
        return match (true) {
            (bool) $this->is_closed => PeriodStatus::CLOSED,
            $this->soft_closed_at !== null => PeriodStatus::SOFT_CLOSED,
            default => PeriodStatus::OPEN,
        };
    }

    public function getPeriodStatusAttribute(): string
    {
        return $this->status()->value;
    }
}
