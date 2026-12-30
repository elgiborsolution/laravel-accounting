<?php

namespace ESolution\LaravelAccounting\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One tenant of a closing run. skipped = the month was already closed (idempotent re-run) or the run was
 * cancelled before the tenant ran.
 *
 * @property string $id
 * @property string $closing_run_id
 * @property string $tenant_key
 * @property string $status
 * @property int $attempts
 * @property string|null $last_error
 * @property \Illuminate\Support\Carbon|null $started_at
 * @property \Illuminate\Support\Carbon|null $finished_at
 * @property-read ClosingRun $run
 */
class ClosingRunItem extends Model
{
    use HasUuid;

    public const PENDING = 'pending';

    public const RUNNING = 'running';

    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    public const SKIPPED = 'skipped';

    protected $fillable = ['closing_run_id', 'tenant_key', 'status', 'attempts', 'last_error', 'started_at', 'finished_at'];

    protected $casts = [
        'attempts' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function getConnectionName()
    {
        return ClosingRun::connectionName();
    }

    public function getTable()
    {
        return config('accounting.table_prefix', 'acc_').'closing_run_items';
    }

    /** @return BelongsTo<ClosingRun, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(ClosingRun::class, 'closing_run_id');
    }
}
