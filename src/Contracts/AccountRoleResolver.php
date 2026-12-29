<?php

namespace ESolution\LaravelAccounting\Contracts;

/**
 * Resolves an account role key to an account id. Bind your own implementation to override how roles resolve
 * (e.g. read Financia-style settings); the default reads acc_account_roles.
 */
interface AccountRoleResolver
{
    /** Scopes from most to least specific; the default mapping ('') is tried last. */
    public const SCOPES = ['product', 'counterparty', 'branch', 'entity'];

    /**
     * @param  array{product_id?: string|int|null, counterparty_id?: string|int|null, branch_id?: string|int|null, entity_id?: string|int|null}  $context
     * @param  bool  $overridesOnly  true: only a scoped override, never the default mapping
     * @return string|null account id, null when unmapped
     */
    public function resolve(string $role, array $context = [], bool $overridesOnly = false): ?string;
}
