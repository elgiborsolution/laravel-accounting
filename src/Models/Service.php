<?php

namespace ESolution\LaravelAccounting\Models;

use ESolution\LaravelAccounting\Models\Concerns\Audited;

class Service extends MasterDataModel
{
    use Audited;

    protected string $baseTable = 'services';

    protected $fillable = [
        'service_code',
        'service_name',
        'module_name',
        'description',
        'is_active',
        'status',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function getStatusAttribute(): bool
    {
        return (bool) ($this->attributes['is_active'] ?? false);
    }

    public function setStatusAttribute($value): void
    {
        $this->attributes['is_active'] = (bool) $value;
    }

    public function accounts()
    {
        return $this->hasMany(ServiceAccount::class, 'service_id');
    }

    public function mappings()
    {
        return $this->accounts();
    }
}
