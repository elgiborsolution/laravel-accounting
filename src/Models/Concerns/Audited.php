<?php

namespace ESolution\LaravelAccounting\Models\Concerns;

use ESolution\LaravelAccounting\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;

/**
 * Writes acc_audit_logs (who, when, before, after) for every Eloquent create/update/delete of the model,
 * on the model's own connection and inside the caller's transaction. Query-builder mass writes bypass it.
 */
trait Audited
{
    public static function bootAudited(): void
    {
        static::created(fn (Model $model) => AuditLog::record($model, 'created', null, self::auditValues($model->getAttributes())));

        static::updated(function (Model $model) {
            $after = self::auditValues($model->getChanges());
            if ($after === []) {
                return;
            }

            $before = array_intersect_key($model->getRawOriginal(), $after);
            AuditLog::record($model, 'updated', $before, $after);
        });

        static::deleted(fn (Model $model) => AuditLog::record($model, 'deleted', self::auditValues($model->getRawOriginal()), null));
    }

    private static function auditValues(array $values): array
    {
        unset($values['created_at'], $values['updated_at']);

        return $values;
    }
}
