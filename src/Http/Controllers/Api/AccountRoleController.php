<?php

namespace ESolution\LaravelAccounting\Http\Controllers\Api;

use Dedoc\Scramble\Attributes\Response;
use ESolution\LaravelAccounting\Contracts\AccountRoleResolver;
use ESolution\LaravelAccounting\Http\Controllers\BaseController;
use ESolution\LaravelAccounting\Services\AccountRoleService;
use Illuminate\Http\Request;

/** Account roles (Pemetaan Akun): role key -> account, with entity/branch/counterparty/product overrides. */
class AccountRoleController extends BaseController
{
    public function __construct(protected AccountRoleService $roles) {}

    /**
     * Every role with its default account, overrides, and the required roles still unmapped.
     */
    #[Response(200, type: 'array{status: int, message: string, data: array{roles: list<array{role: string, label: string, type: string, required: bool, account_id: string|null, overrides: list<array<string, mixed>>}>, missing_required: list<string>}}')]
    public function index(Request $request)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));

        return $this->successResponse('Account roles retrieved successfully', [
            'roles' => $this->roles->mappings(),
            'missing_required' => $this->roles->missingRequired(),
        ]);
    }

    /**
     * Map a role (default or scoped override) to an account; account_id null removes the mapping.
     * Changing the default also moves service mapping lines that still point at the previous default.
     */
    #[Response(200, type: 'array{status: int, message: string, data: array{role: string, scope_type: string, scope_id: string, account_id: string|null}}')]
    public function update(Request $request, string $role)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));

        $data = $request->validate([
            'account_id' => 'present|nullable|uuid',
            'scope_type' => 'nullable|in:'.implode(',', AccountRoleResolver::SCOPES),
            'scope_id' => 'required_with:scope_type|nullable|string|max:64',
        ]);
        $scopeType = (string) ($data['scope_type'] ?? '');
        $row = $this->roles->assign($role, $data['account_id'], $scopeType, $data['scope_id'] ?? '');

        return $this->successResponse('Account role updated successfully', [
            'role' => $role,
            'scope_type' => $scopeType,
            'scope_id' => $scopeType === '' ? '' : (string) $data['scope_id'],
            'account_id' => $row?->account_id,
        ]);
    }
}
