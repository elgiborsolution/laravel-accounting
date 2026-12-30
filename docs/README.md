# Laravel Accounting Package Documentation

This documentation is the main technical reference for the package. It now uses the normalized category-tree accounting design as the documentation baseline, with `acc_account_categories` owning the hierarchy and `acc_accounts` limited to leaf posting accounts.

## Start Here

- [Chart of accounts, roles, statements](./coa.md)
- [Tax](./tax.md)
- [AR/AP subledger: open items, aging, Kartu Piutang/Utang](./subledger.md) (5.1)
- [Bank reconciliation](./bank-reconciliation.md) (5.1)
- [Fixed assets (aset tetap)](./fixed-assets.md)
- [Budgets (Anggaran)](./budgets.md), [Foreign exchange (kurs, selisih kurs)](./fx.md) (5.1)
- [Coretax XML export](./coretax.md) (5.1)
- [XLSX / PDF exports](./exports.md) (5.1)
- [Closing runs across tenants, reopen history, JournalGuard](./closing-runs.md) (5.2)
- [Combined cross-tenant reports (laporan gabungan, KPI per tenant)](./consolidated-reports.md) (5.2)
- [Adoption: moving an existing app onto the package](./adoption.md)
- [Technical Design](./technical-design.md)
- [Package Architecture](./architecture.md)
- [Public API Reference](./reference.md)
- [OpenAPI spec](./openapi.json) (generated: `composer openapi`)
- [Available Services](./services.md)
- [Journal Engine](./journal-engine.md)
- [Account Mapping Engine](./mapping-engine.md)
- [Extension Guide](./extension-guide.md)

## What Exists In Source

- Facade: `Accounting`
- Service classes: `AccountingService`, `JournalService`, `CoaService`, `MappingService`, `ClosingService`, `ReportService`
- Support registries: `ServiceCatalog`; CoA templates `Support\Coa\CoaTemplate` / `CoaInstaller`; roles `AccountRoleService` (see [coa.md](coa.md))
- Models: `AccountCategory`, `Account`, `Service`, `ServiceAccount`, `JournalEntry`, `JournalEntryDetail`, `FiscalPeriod`, `MonthlyBalance`, `ReportMapping`
- Enums: `AccountingServiceCode`, `JournalStatus`, `NormalBalance`, `ReportType`
- Traits: `ApiResponse`, `HasUuid`
- Exceptions: `AccountingException` and subclasses (e.g. `PeriodLockedException`)
- Controllers: account category, account, service, journal, report
- Seeders: default COA, default services, default service-account mappings

## Documentation Baseline

- Account hierarchy exists only in `acc_account_categories`.
- Root category types are `ASSET`, `LIABILITY`, `EQUITY`, `REVENUE`, and `EXPENSE`.
- `category_name` is fully custom.
- `acc_accounts` contains posting accounts only and always requires `category_id`.
- General Ledger, Trial Balance, Profit Loss, Balance Sheet, and Cash Flow are documented as category-tree driven reports.

## Not Implemented In Source

The package does not include repositories as public API, action classes, DTO classes or global helper functions.
Contracts (`AccountRoleResolver`, `JournalApprovalGate`, `LegacyJournalSource`) and events (`Events\*`) exist since 5.0.
