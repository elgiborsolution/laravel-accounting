<?php

namespace ESolution\LaravelAccounting\Repositories;

use ESolution\LaravelAccounting\Models\ServiceAccount;
use Illuminate\Support\Collection;

class ServiceAccountRepository
{
    public function findById(string $id): ?ServiceAccount
    {
        return ServiceAccount::query()->find($id);
    }

    public function findByKey(string $key): ?ServiceAccount
    {
        return ServiceAccount::query()
            ->where('mapping_key', $key)
            ->active()
            ->first();
    }

    /** Account ids of the active mappings with these keys. */
    public function accountIdsForKeys(array $keys): array
    {
        return ServiceAccount::query()
            ->whereIn('mapping_key', $keys)
            ->active()
            ->whereNotNull('account_id')
            ->pluck('account_id')
            ->map(fn ($id) => (string) $id)
            ->unique()
            ->values()
            ->all();
    }

    public function forServiceId(string $serviceId): Collection
    {
        return ServiceAccount::query()
            ->where('service_id', $serviceId)
            ->active()
            ->orderBy('sequence_no')
            ->get();
    }
}
