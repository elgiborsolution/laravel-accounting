<?php

namespace ESolution\LaravelAccounting\Support\Roles;

use ESolution\LaravelAccounting\Contracts\AccountRoleResolver;
use ESolution\LaravelAccounting\Models\AccountRole;

/** Default resolver: product -> counterparty -> branch -> entity override, then the default mapping. */
class DatabaseAccountRoleResolver implements AccountRoleResolver
{
    public function resolve(string $role, array $context = [], bool $overridesOnly = false): ?string
    {
        $candidates = [];
        foreach (self::SCOPES as $scope) {
            $id = $context[$scope.'_id'] ?? null;
            if ($id !== null && $id !== '') {
                $candidates[] = [$scope, (string) $id];
            }
        }
        if (! $overridesOnly) {
            $candidates[] = ['', ''];
        }
        if ($candidates === []) {
            return null;
        }

        $rows = AccountRole::query()
            ->where('role_key', $role)
            ->whereNotNull('account_id')
            ->where(function ($query) use ($candidates) {
                foreach ($candidates as [$type, $id]) {
                    $query->orWhere(fn ($q) => $q->where('scope_type', $type)->where('scope_id', $id));
                }
            })
            ->get(['scope_type', 'scope_id', 'account_id'])
            ->keyBy(fn (AccountRole $row) => $row->scope_type.'|'.$row->scope_id);

        foreach ($candidates as [$type, $id]) {
            if ($row = $rows->get($type.'|'.$id)) {
                return (string) $row->account_id;
            }
        }

        return null;
    }
}
