# Extension Guide

This guide explains the extension points that are actually present in the package source.

## Add New Services

1. Add a new enum case in `AccountingServiceCode`.
2. Add the service definition to `ServiceCatalog`.
3. Add the service and its mapping lines (by role key) to `database/seeders/data/coa/services.php` and its names
   to `lang/{id,en}/services.php`.
4. Re-run `php artisan accounting:coa:seed` (insert-missing). See [coa.md](coa.md).

## Add New Journal Templates

1. Add the lines to `database/seeders/data/coa/services.php`; each line references an account role.
2. Ensure the role (`database/seeders/data/coa/roles.php` or `accounting.roles.extra`) maps to a postable account
   in every template.
3. Re-run the seeder.

## Add New Mappings

The package does not currently have a separate repository or action layer for mappings.

The supported extension mechanism is the seeder and registry pair:

- `database/seeders/data/coa/services.php` + `CoaInstaller` (`accounting:coa:seed`)
- `AccountRoleService::assign()` / `PUT account-roles/{role}` to point a role (or a scoped override) at another account

If shared master database mode is enabled, those seeders should target the configured master connection for `acc_services`, `acc_service_accounts`, `acc_accounts`, and `acc_account_categories`.

## Override Package Behavior

The package uses Laravel container bindings. You can replace these in your application service provider:

- `AccountingService`
- `JournalService`
- `CoaService`
- `MappingService`
- `ClosingService`
- `ReportService`
- `ServiceCatalog`
- `Contracts\AccountRoleResolver` (account role resolution)
- `Contracts\ReconcilableAccountPolicy` (which accounts can be bank-reconciled, 5.3; see docs/bank-reconciliation.md)

## Register Custom Account Resolvers

Bind your own `Contracts\AccountRoleResolver` (`resolve(string $role, array $context, bool $overridesOnly)`)
to change how roles resolve to accounts (default: product, counterparty, branch, entity override, then default).
`journalByMapping()` passes `entity_id`, `branch_id`, `counterparty_id`, `product_id` from the payload/items.

## Register Custom Posting Rules

### Planned Feature

There is no posting-rule engine, event dispatcher, or listener pipeline in the source tree.

Today, posting rules are enforced directly inside `JournalService`.

If you need custom rules, override the service binding and implement your own subclass or wrapper.

## Add Custom API Behavior

The package exposes routes through `routes/api.php`. If you need additional endpoints:

- add application routes alongside the package routes
- or extend the controller classes in your application layer

## Recommended Extension Order

```text
Add enum case
  ↓
Add service catalog entry
  ↓
Add mapping template
  ↓
Add default account code
  ↓
Seed and verify
```

