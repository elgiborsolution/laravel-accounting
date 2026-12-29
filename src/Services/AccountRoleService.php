<?php

namespace ESolution\LaravelAccounting\Services;

use ESolution\LaravelAccounting\Contracts\AccountRoleResolver;
use ESolution\LaravelAccounting\Exceptions\AccountingConfigurationException;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\AccountRole;
use ESolution\LaravelAccounting\Models\ServiceAccount;
use ESolution\LaravelAccounting\Support\Coa\CoaTemplate;
use ESolution\LaravelAccounting\Enums\AccountType;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Account roles ("Pemetaan Akun", gap I3): stable role keys -> accounts, overridable per entity, branch,
 * counterparty or product. Facade: Accounting::roles().
 */
class AccountRoleService
{
    public function __construct(protected AccountRoleResolver $resolver) {}

    /** @return array<string, array{type: string, required: bool}> package roles + accounting.roles.extra */
    public function catalog(): array
    {
        $roles = [];
        foreach (CoaTemplate::data('roles') as $role => $definition) {
            $roles[$role] = ['type' => $definition['type'], 'required' => (bool) ($definition['required'] ?? false)];
        }
        foreach ((array) config('accounting.roles.extra', []) as $role => $definition) {
            $roles[$role] = ['type' => (string) ($definition['type'] ?? 'asset'), 'required' => (bool) ($definition['required'] ?? false)];
        }

        return $roles;
    }

    public function label(string $role, ?string $locale = null): string
    {
        $key = 'accounting::roles.'.$role;
        $label = __($key, [], $locale ?? (string) config('accounting.default_language', 'id'));

        return $label === $key ? (string) (config("accounting.roles.extra.{$role}.label") ?? $role) : (string) $label;
    }

    /** Account id for a role (most specific override in $context first), or null when unmapped. */
    public function resolve(string $role, array $context = []): ?string
    {
        return $this->resolver->resolve($role, $context);
    }

    public function resolveOrFail(string $role, array $context = []): string
    {
        return $this->resolve($role, $context)
            ?? throw new AccountingConfigurationException(__('accounting::messages.roles.unmapped', ['role' => $role]));
    }

    /**
     * Account of a service mapping line: a scoped role override for the context (only while the line is on the
     * role default or empty), else the line's own account_id, else the role's default mapping.
     */
    public function accountForMapping(ServiceAccount $mapping, array $context = []): ?string
    {
        // An app's explicit line account (not the role default) is never overridden by a scoped role mapping.
        if ($mapping->role_key && ($mapping->account_id === null || (string) $mapping->account_id === $this->resolver->resolve($mapping->role_key))) {
            $override = $this->resolver->resolve($mapping->role_key, $context, true);
            if ($override !== null) {
                return $override;
            }
        }

        if ($mapping->account_id) {
            return (string) $mapping->account_id;
        }

        return $mapping->role_key ? $this->resolver->resolve($mapping->role_key) : null;
    }

    /**
     * Map a role (default scope '' or one override). $accountId null removes the mapping. Changing the default
     * also moves service lines of that role that still point at the previous default account.
     */
    public function assign(string $role, ?string $accountId, string $scopeType = '', string|int|null $scopeId = ''): ?AccountRole
    {
        $catalog = $this->catalog();
        if (! isset($catalog[$role])) {
            throw ValidationException::withMessages(['role' => [__('accounting::messages.roles.unknown', ['role' => $role])]]);
        }
        if ($scopeType !== '' && ! in_array($scopeType, AccountRoleResolver::SCOPES, true)) {
            throw ValidationException::withMessages(['scope_type' => [__('accounting::messages.roles.scope_invalid')]]);
        }
        $scopeId = $scopeType === '' ? '' : (string) $scopeId;

        if ($accountId === null && $scopeType === '' && $catalog[$role]['required']) {
            throw ValidationException::withMessages(['account_id' => [__('accounting::messages.roles.required_unmap', ['role' => $role])]]);
        }

        if ($accountId !== null) {
            $account = Account::query()->find($accountId);
            $element = AccountType::tryFrom((string) $account?->account_type)?->element();
            if (! $account || ! $account->status || ! $account->is_postable || $element !== $catalog[$role]['type']) {
                throw ValidationException::withMessages(['account_id' => [__('accounting::messages.roles.account_invalid', ['role' => $role, 'type' => $catalog[$role]['type']])]]);
            }
        }

        return DB::connection((new AccountRole)->getConnectionName())->transaction(function () use ($role, $accountId, $scopeType, $scopeId) {
            $row = AccountRole::query()->where('role_key', $role)->where('scope_type', $scopeType)->where('scope_id', $scopeId)->lockForUpdate()->first();
            $previous = $row?->account_id;

            if ($accountId === null) {
                $row?->delete();
            } else {
                $row ??= new AccountRole(['role_key' => $role, 'scope_type' => $scopeType, 'scope_id' => $scopeId]);
                $row->account_id = $accountId;
                $row->save();
            }

            if ($scopeType === '' && $accountId !== null && (string) $previous !== $accountId) {
                ServiceAccount::query()->where('role_key', $role)
                    ->where(fn ($q) => $previous === null ? $q->whereNull('account_id') : $q->where('account_id', $previous)->orWhereNull('account_id'))
                    ->get()->each(fn (ServiceAccount $line) => $line->update(['account_id' => $accountId]));
            }

            return $accountId === null ? null : $row;
        });
    }

    /** @return list<array{role: string, label: string, type: string, required: bool, account_id: ?string, overrides: list<array>}> */
    public function mappings(?string $locale = null): array
    {
        $rows = AccountRole::query()->orderBy('role_key')->get()->groupBy('role_key');
        $result = [];

        foreach ($this->catalog() as $role => $definition) {
            $mapped = $rows->get($role, collect());
            $result[] = [
                'role' => $role,
                'label' => $this->label($role, $locale),
                'type' => $definition['type'],
                'required' => $definition['required'],
                'account_id' => $mapped->firstWhere('scope_type', '')?->account_id,
                'overrides' => $mapped->where('scope_type', '!=', '')->map(fn (AccountRole $row) => [
                    'scope_type' => $row->scope_type, 'scope_id' => $row->scope_id, 'account_id' => $row->account_id,
                ])->values()->all(),
            ];
        }

        return $result;
    }

    /** @return list<string> required role keys */
    public function requiredRoles(): array
    {
        return array_keys(array_filter($this->catalog(), fn (array $definition) => $definition['required']));
    }

    /** Required roles with no default mapping to an active, postable account (input for a doctor check). */
    public function missingRequired(): array
    {
        $missing = [];
        foreach ($this->requiredRoles() as $role) {
            $accountId = $this->resolver->resolve($role);
            $account = $accountId ? Account::query()->find($accountId) : null;
            if (! $account || ! $account->status || ! $account->is_postable) {
                $missing[] = $role;
            }
        }

        return $missing;
    }
}
