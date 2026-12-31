<?php

namespace ESolution\LaravelAccounting\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Append-only change history of master data, periods and settings (acc_audit_logs). Kept at least 10 years
 * (UU KUP art. 28(11)); the package never purges it.
 */
/**
 * @property int $id
 * @property string $auditable_type
 * @property string $auditable_id
 * @property string $event
 * @property string|null $user_id
 * @property array<string, mixed>|null $before
 * @property array<string, mixed>|null $after
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class AuditLog extends TransactionDataModel
{
    protected string $baseTable = 'audit_logs';

    public const UPDATED_AT = null;

    protected $fillable = [
        'auditable_type',
        'auditable_id',
        'event',
        'user_id',
        'before',
        'after',
    ];

    protected $casts = [
        'before' => 'array',
        'after' => 'array',
        'created_at' => 'datetime',
    ];

    /** Auto-increment: append order is the audit order. */
    public function getIncrementing()
    {
        return true;
    }

    public function getKeyType()
    {
        return 'int';
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Audit logs are append-only.'));
        static::deleting(fn () => throw new LogicException('Audit logs are append-only.'));
    }

    public static function record(Model $model, string $event, ?array $before, ?array $after): self
    {
        $log = new self([
            'auditable_type' => $model->getMorphClass(),
            'auditable_id' => (string) $model->getKey(),
            'event' => $event,
            'user_id' => \ESolution\LaravelAccounting\Support\ActingUser::key(),
            'before' => $before,
            'after' => $after,
        ]);

        // Same connection as the audited row: master data may live on the shared master connection.
        $log->setConnection($model->getConnectionName());
        $log->save();

        return $log;
    }
}
