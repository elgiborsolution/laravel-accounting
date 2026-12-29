<?php

namespace ESolution\LaravelAccounting\Testing;

use ESolution\LaravelAccounting\Database\Seeders\AccountingSeeder;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Services\AccountRoleService;

/**
 * Installs a CoA template (accounts, roles, services, tax codes) into the test database for consumer tests that
 * post through the real services. Run the migrations first (RefreshDatabase loads the package migrations).
 *
 *   LedgerFactory::install(['industry' => 'jasa', 'entity' => 'cv']);
 *   $cash = LedgerFactory::account('kas');
 */
final class LedgerFactory
{
    /** @return array{template: string, created: array, updated: array, conflicts: list<array>} */
    public static function install(array $options = []): array
    {
        $seeder = (new AccountingSeeder)->withOptions($options);
        $seeder->run();

        return $seeder->report;
    }

    /** Account of a role (e.g. "kas", "piutang_usaha"), else of an account code. */
    public static function account(string $roleOrCode): Account
    {
        $id = app(AccountRoleService::class)->resolve($roleOrCode);

        return $id !== null ? Account::query()->findOrFail($id) : Account::query()->where('code', $roleOrCode)->firstOrFail();
    }
}
