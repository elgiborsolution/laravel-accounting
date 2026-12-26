# elgibor-solution/laravel-accounting

Double-entry accounting engine for Laravel: chart of accounts, service-mapped and manual journals,
reversals, month/year closing and financial reports, with a guarded JSON API.

## Install

```bash
composer require elgibor-solution/laravel-accounting     # needs PHP ^8.3, ext-bcmath, Laravel ^12|^13, laravel-support ^1.1
php artisan accounting:install                           # publishes accounting-config, prints next steps (--force overwrites)
php artisan vendor:publish --tag=accounting-migrations   # optional: copies to database/migrations/accounting
php artisan migrate
php artisan db:seed --class="ESolution\LaravelAccounting\Database\Seeders\AccountingSeeder"
```

- Migrations are **auto-loaded** (`loadMigrationsFrom`, console only); publishing them is optional.
- `AccountingSeeder` seeds categories, the default COA, the ERP service catalog and service-account
  mappings (language from `ACCOUNTING_DEFAULT_LANGUAGE`, `id` or `en`).
- Env keys: `ACCOUNTING_DEFAULT_LANGUAGE`, `ACCOUNTING_MAX_PER_PAGE`, `ACCOUNTING_USE_SHARED_DATABASE`,
  `ACCOUNTING_MASTER_CONNECTION`, `ACCOUNTING_RETAINED_EARNINGS_ACCOUNT`, `ACCOUNTING_ROUTES_ENABLED`,
  `ACCOUNTING_ROUTES_AUTHORIZE`. None is required. Shared (laravel-support): `ELGIBOR_RESPONSE_ENVELOPE`,
  `ELGIBOR_TENANT_USER_ATTRIBUTE`.
- Multi-tenant apps define the `elgibor.tenant-access` Gate (receives the tenant key string) or rely on the
  user's tenant attribute if they send `{tenantId}` / `X-Tenant` (see Invariants).

## Public API

Facade `ESolution\LaravelAccounting\Facades\Accounting` -> `Services\AccountingService` (container alias
`laravel-accounting`): `journal()`, `coa()`, `mapping()`, `closing()`, `report()`,
`service(string|AccountingServiceCode $code): ?Service`, `catalog(): ServiceCatalog`.

| Class | Purpose / key methods |
|---|---|
| `Services\JournalService` | `journalByMapping(array $data)` (keys `service_code`, `items[] {mapping_key, amount, account_id?, description?}`, `trx_date?`, `source_type?`, `source_id?`, `reference_no?`, `description?`, `idempotency_key?`); `journalManual(array $data)` (`details[] {account_id|account_code, type D/K, amount}`, >= 2 lines); `reverse($journalId, string $reason)`; `post($id)`; `nextJournalNo($date)` |
| `Services\ClosingService` | `closeMonth($year, $month, $userId = null)`, `reopenMonth($year, $month, $userId = null)`, `closeThroughCurrentMonth($userId = null)`, `closeYear(int $fiscalYear, $userId = null): FiscalYearClosing`, `reopenYear(int $fiscalYear, $userId = null): ?JournalEntry`, `fiscalYearRange(int $fiscalYear): array` |
| `Services\ReportService` | `generalLedger($accountId, $startDate, $endDate)`, `trialBalance($year, $month)`, `profitLoss($year, $month, $startDate = null, $endDate = null)`, `balanceSheet($year, $month)`, `cashFlow($year, $month, $startDate = null, $endDate = null)` |
| `Services\AccountBalanceService` | `getBalances(array $accountIds, ?int $year = null, ?int $month = null): Collection` / `getExactBalances(` same `)` (decimal strings) |
| `Services\CoaService`, `MappingService`, `FiscalPeriodService` | `CoaService`: `createAccount(array $data)`, `getTree()`, `activateAccount($id)`, `deactivateAccount($id)`; `MappingService`: `findByKey(string $key)`, `getByService($serviceId)`; `FiscalPeriodService`: `ensureForDate($date)`, `ensureThroughCurrentMonth(?Carbon $fromDate = null)`, `ensureForJournalDate($date)` |
| `Support\Money` | bcmath helpers: `of`, `round`, `add`, `sub`, `cmp`, `isZero`, `sum`, `applyMovement` |
| `Enums\AccountingServiceCode` | Seeded service codes (`SALES_CASH`, `PURCHASE_CREDIT`, `STOCK_TRANSFER`, ...) |
| `Exceptions\AccountingException` | Base of `PeriodLockedException`, `JournalAlreadyReversedException`, `JournalNotReversibleException`, `DuplicateJournalException`, `JournalImmutableException`, `UnbalancedJournalException`, `InvalidJournalLineException`, `FiscalYearClosedException`, `FiscalYearNotClosableException`, `AccountingConfigurationException` |

Models (`Models\`): `Account`, `AccountCategory`, `Service`, `ServiceAccount`, `JournalEntry`,
`JournalEntryDetail`, `FiscalPeriod`, `MonthlyBalance`, `FiscalYearClosing`, `ReportMapping`.

Commands: `php artisan accounting:close-year {year} [--reopen] [--user=] [--tenant=]`, `php artisan accounting:install [--force]`.

Routes (registered with laravel-support `PackageRoutes::api('accounting')`; prefix `accounting.routes.prefix`, default
`api/accounting`; middleware `accounting.routes.middleware` (`api, auth:api`) + `accounting.api.exceptions`; each route is
also registered under `{tenantId}/`). Ability = value of `accounting.permissions.<key>`. Full spec with request/response schemas: `docs/openapi.json`.

| Method | Path | Ability | Purpose |
|---|---|---|---|
| GET | `categories`, `categories/{id}` | `Accounting.Categories.View` | List / show categories |
| POST | `categories` | `Accounting.Categories.Create` | Create |
| PUT/PATCH | `categories/{id}`, PATCH `categories/{id}/toggle-status` | `Accounting.Categories.Edit` | Update / toggle |
| DELETE | `categories/{id}` | `Accounting.Categories.Delete` | Delete |
| same 6 routes | `accounts...` | `Accounting.Accounts.View/Create/Edit/Delete` | Accounts (delete deactivates accounts with ledger history) |
| same 6 routes | `services...` | `Accounting.Services.View/Create/Edit/Delete` | Accounting services + mappings |
| GET | `journals`, `journals/{id}` | `Accounting.Journals.View` | List (`per_page` capped) / show |
| POST | `journals` | `Accounting.Journals.Create` | Manual journal, posted immediately |
| POST | `journals/{id}/reverse` | `Accounting.Journals.Reverse` | Reverse a posted journal |
| GET | `reports/{general-ledger,trial-balance,profit-loss,balance-sheet,cash-flow}` | `Accounting.Reports.View` | Reports |
| POST | `periods/{year}/close-year` | `Accounting.Periods.CloseYear` | Year-end close |
| POST | `periods/{year}/reopen-year` | `Accounting.Periods.ReopenYear` | Reverse year-end close |

## Config (`config/accounting.php`)

- `table_prefix`: prefix of all tables (`acc_`).
- `default_language`: seed data language (`id`, `en`).
- `max_per_page`: cap for `per_page` on `GET journals`.
- `master_data`: `use_shared_database` + `connection` for master tables (accounts, categories, services).
- `journal`: `auto_post` for `journalByMapping`, `number_format` (`JV/{YEAR}/{MONTH}/{SEQ}`).
- `fiscal`: `start_month`.
- `closing`: `retained_earnings_account` (equity account code used by year-end close).
- `cash_flow`: category/account classification for the indirect cash-flow report.
- `routes`: `enabled`, `prefix` (required while enabled), `middleware`, `authorize` (adds the `can:` middleware).
- `permissions`: route ability names, nested `resource => [action => ability]`.
- `money`: `scale` for bcmath math (2, matches `decimal(18,2)` columns).
- `removed_env`: names of removed env vars still set (read by `LegacyConfig`; do not edit).
- Removed in 4.0: `route`, `tenancy` (customized values throw `LegacyConfigException`, see UPGRADE.md). Tenancy and the
  envelope switch live in `config/elgibor.php` (laravel-support).

## Permissions

`Accounting.Categories.{View,Create,Edit,Delete}`, `Accounting.Accounts.{View,Create,Edit,Delete}`,
`Accounting.Services.{View,Create,Edit,Delete}`, `Accounting.Journals.{View,Create,Reverse}`,
`Accounting.Reports.View`, `Accounting.Periods.{CloseYear,ReopenYear}`. Renamable in
`accounting.permissions`; a missing/empty name denies the route (fail closed).

## Events

None. The package dispatches no events and has no webhooks or callbacks.

## Testing in apps

No fake yet. Test against the real package: Orchestra Testbench (or the app's test DB) with the package
migrations on SQLite, seed `AccountingSeeder` (or create rows with `Account::factory()`), call
`JournalService` / the API, assert on `JournalEntry` / `JournalEntryDetail`. Use the `array` cache store or
any store; caching is skipped on stores without tags. To bypass abilities in API tests, set
`accounting.routes.authorize` false or define Gates. Tenant routes need stancl/tenancy (or a `tenancy()` stand-in,
see `tests/Support/FakeTenancy`) and the `elgibor.tenant-access` Gate.

## Invariants (do not break)

- Money is bcmath on numeric strings via `Support\Money`, never float. Inputs are normalised with
  `Money::of()` and rounded half away from zero to `money.scale` (2). API/report JSON returns amounts as
  decimal strings (`"1234.50"`) since 3.0. `getBalances()` returns strings.
- Every journal balances (debit = credit) or is rejected (`UnbalancedJournalException` / validation error).
  Mapped amounts must be >= 0 (zero lines are skipped); manual lines > 0; accounts active and postable.
- Posted journals and their lines are immutable (model guards on update/delete; no lines added to a posted
  journal). Corrections only by `reverse()`, once per journal. Query-builder mass writes bypass the guards:
  never write ledger tables that way.
- Journal numbers come from the locked `acc_journal_sequences` counter. Posting/closing lock the fiscal
  period row; closed periods reject postings (`PeriodLockedException`).
- `journalByMapping()` is idempotent only when the caller passes `idempotency_key` (string, max 191; unique
  index on `acc_journal_entries.idempotency_key`): the same key returns the first journal (even if reversed
  since) and writes nothing, also after the period closed. Concurrent duplicates resolve to the winner only
  outside a caller transaction; inside one they may throw `DuplicateJournalException` (409, retry later).
  The column is only written when a key is given (keyless calls work before the migration). Without a key it does not dedupe (it does not check
  `source_type`/`source_id`); laravel-inventory checks `acc_journal_entries` by `source_type`+`source_id`
  under a lock before posting. Use a stable key per external event (e.g. `bca:<transaction id>`).
- Inventory bridge contract (used by `elgibor-solution/laravel-inventory`'s `LaravelAccountingJournalGateway`):
  `JournalService::journalByMapping($payload)` returning a model with `id`; `JournalService::reverse($id,
  $reason)`; direct reads of `<table_prefix>journal_entries` columns `id`, `source_type`, `source_id`
  (string(64)), `is_reversal`, `reversal_of_id`; `services.service_code`; and `service_accounts` fields
  (`service_id`, `mapping_key`, `is_dynamic`, `account_id`). Dynamic mapping keys take the payload `account_id`, others use the mapped
  account. Renaming these signatures, columns or semantics breaks inventory.
- No approval-flow integration in this package.
- Permissions are three PascalCase segments `Module.Resource.Action`.
- Tenancy: never read `X-Tenant` / `{tenantId}` for authorization yourself; use laravel-support's `TenantResolver`
  (`named()` on package routes only, then lookup, then `allows()` on the model's `getTenantKey()`; no user = must
  equal the trusted attribute). Unknown = 404, denied = 403; never fall back to the default database. Jobs and
  commands name their tenant with `runAs()` / `--tenant`.
- Responses: both envelope modes are supported and tested; off = byte-identical legacy (golden fixtures in
  `tests/Fixtures/legacy/responses.json`, re-record only on purpose). The legacy `AccountingExceptionResponder` and
  `Traits\ApiResponse` stay for off mode; with the envelope on they step aside on package routes.
- Released migrations are immutable: schema changes go in a new migration with rerun-safe guards (check
  before drop/create; no `Schema::hasForeignKey`, it is missing on older Laravel 12).

## Working on this repo

- `composer install`, `composer test` (PHPUnit + Testbench, SQLite, real migrations), `composer validate --strict`, `composer audit`,
  `composer analyse` (PHPStan level 5 + `phpstan-baseline.neon`; fix new findings instead of baselining),
  `vendor/bin/esol-lint readme README.md`, `vendor/bin/esol-lint money src`.
- Tests: `tests/Feature`, helpers in `tests/Support` (`FakeTenancy`, `SeedsLedger`).
- `composer openapi` regenerates `docs/openapi.json` (dedoc/scramble via Testbench, `tools/openapi.php`); `composer openapi:check` fails if it is stale (CI, PHP 8.4/Laravel 13 cell). Rerun after changing routes, controllers, validation rules or models.
- CI (`.github/workflows/ci.yml`): PHP 8.3/8.4 x Laravel 12/13; OpenAPI, PHPStan, README and money lint in the 8.4/13 cell.
- Breaking changes need an `UPGRADE.md` section.
- CHANGELOG.md (Keep a Changelog) entry per change; SemVer, tags without prefix (`3.1.0`). Breaking change -> major.
