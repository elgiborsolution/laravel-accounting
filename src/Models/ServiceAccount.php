<?php

namespace ESolution\LaravelAccounting\Models;

use ESolution\LaravelAccounting\Models\Concerns\Audited;

/**
 * @property string $id
 * @property string $service_id
 * @property string $mapping_key
 * @property string|null $mapping_name
 * @property string $position
 * @property string|null $account_id
 * @property string|null $role_key
 * @property bool $is_dynamic
 * @property bool $is_required
 */
class ServiceAccount extends MasterDataModel
{
    use Audited;

    protected string $baseTable = 'service_accounts';

    protected $fillable = [
        'service_id',
        'mapping_key',
        'mapping_name',
        'position',
        'account_id',
        'role_key',
        'sequence_no',
        'is_dynamic',
        'is_required',
        'status',
        'is_active',
    ];

    protected $casts = [
        'is_dynamic' => 'boolean',
        'is_required' => 'boolean',
        'status' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function service()
    {
        return $this->belongsTo(Service::class, 'service_id');
    }

    public function account()
    {
        return $this->belongsTo(Account::class, 'account_id');
    }

    public function scopeActive($query)
    {
        return $query->where('status', true);
    }

    public function getIsActiveAttribute(): bool
    {
        return (bool) $this->attributes['status'];
    }

    public function setIsActiveAttribute(bool $value): void
    {
        $this->attributes['status'] = $value;
    }
}
