<?php

namespace ESolution\LaravelAccounting\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Orchestrated month close across tenants (5.2, docs/closing-runs.md). Central: not tenant-scoped.
 *
 * @property string $id
 * @property string $period
 * @property string $scope
 * @property \Illuminate\Support\Carbon $cutoff_date
 * @property string $status
 * @property string|null $active_key
 * @property int $tenant_count
 * @property string|null $requested_by
 * @property \Illuminate\Support\Carbon|null $started_at
 * @property \Illuminate\Support\Carbon|null $finished_at
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class ClosingRun extends Model
{
    use HasUuid;

    public const PENDING = 'pending';

    public const RUNNING = 'running';

    /** Every item succeeded or was skipped. */
    public const COMPLETED = 'completed';

    /** Finished with at least one failed item (retry with ClosingRunService::retryFailed()). */
    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    public const SCOPE_MONTH = 'month';

    /** Month close, then year close when the month ends the fiscal year. */
    public const SCOPE_MONTH_AND_YEAR = 'month_and_year';

    protected $fillable = ['period', 'scope', 'cutoff_date', 'status', 'active_key', 'tenant_count', 'requested_by', 'started_at', 'finished_at'];

    protected $hidden = ['active_key'];

    protected $casts = [
        'cutoff_date' => 'date:Y-m-d',
        'tenant_count' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    /** accounting.closing_runs.connection, else tenancy.database.central_connection, else the default connection. */
    public static function connectionName(): ?string
    {
        foreach (['accounting.closing_runs.connection', 'tenancy.database.central_connection'] as $key) {
            $value = config($key);
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    public function getConnectionName()
    {
        return static::connectionName();
    }

    public function getTable()
    {
        return config('accounting.table_prefix', 'acc_').'closing_runs';
    }

    /** @return HasMany<ClosingRunItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(ClosingRunItem::class, 'closing_run_id')->orderBy('tenant_key');
    }

    public function isActive(): bool
    {
        return in_array($this->status, [self::PENDING, self::RUNNING], true);
    }

    public function closesYear(): bool
    {
        return $this->scope === self::SCOPE_MONTH_AND_YEAR;
    }
}
