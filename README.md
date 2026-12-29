# Laravel Accounting Package

`elgibor-solution/laravel-accounting` is a Laravel 11/12 accounting package that provides category-tree based chart-of-accounts management, journal entry storage, service-to-account mappings, monthly closing, and financial reporting.

For the full technical reference, start with [`docs/README.md`](./docs/README.md). It documents the normalized chart-of-accounts design, architecture, public APIs, services, journal engine, mapping engine, and extension points.

## Overview

The package is built around a small set of accounting entities:

- Account categories as a reporting tree
- Posting accounts
- Business services and account mappings
- Journal entries and journal entry details
- Fiscal periods
- Monthly balances

The package also ships with API controllers, reusable services, seeders, a factory, and package migrations. Tables are prefixed by default with `acc_`.

## Features

- Chart of accounts with hierarchical account categories and leaf posting accounts
- Account category management with status toggling
- Business service definitions with debit/credit mappings
- Journal storage with validation and auto-posting
- Journal number generation using a configurable format
- Fiscal period locking to prevent posting into closed periods
- Monthly closing and reopening
- Indonesian standard chart-of-accounts templates (industry x entity x SAK tier) with explicit account classification and account roles
- SAK statements: Laporan Posisi Keuangan, Laporan Laba Rugi dan PKL, Laporan Perubahan Ekuitas, Laporan Arus Kas (indirect and direct), Neraca Saldo, Buku Besar, Jurnal Umum; comparative column, JSON and CSV
- Indonesian tax (5.0): date-effective tax codes (PPN, PPnBM, PPh 21/22/23/4(2)/15/26/25, PPh Badan), tax lines on journals with faktur/bupot data, calculator, posting templates, PPN/PPh masa reports, fiscal reconciliation and tax calendar
- 4.x reports (general ledger, trial balance, profit & loss, balance sheet, cash flow), deprecated
- Tenant-aware routes when a `{tenantId}` segment is used
- Two tenancy modes: database per tenant (`connection`) or one shared database with `tenant_id` on every row (`column`)
- Journal dimensions (entity, branch, project, cost centre, counterparty) and multi-currency lines; reports filter by them
- Daily balance table maintained on posting, so balances and reports do not rescan journal lines
- Draft / post / edit draft / delete draft lifecycle, approval hook, reversal date options, idempotent posting (code and HTTP)
- Soft and hard month close (tutup buku) over the API, a command and PHP; domain events after commit
- Database guards on MySQL/PostgreSQL (CHECK constraint + immutability triggers), structural locks and an audit log

## Technical Design Summary

This documentation uses a normalized accounting design:

- `acc_account_categories` owns the hierarchy through `parent_id`.
- Root category `type` values are `ASSET`, `LIABILITY`, `EQUITY`, `REVENUE`, and `EXPENSE`.
- `category_name` is fully custom.
- `acc_accounts` contains posting accounts only.
- `acc_accounts.parent_id` and `acc_accounts.level` are removed from the design.
- Every account must have `category_id`.
- Financial reports aggregate posting balances through the category tree, not through account hierarchy.

Example category tree:

```text
ASSET
`-- Current Asset
    |-- Cash & Cash Equivalent
    |-- Account Receivable
    |-- Inventory
    `-- Prepaid Expense

ASSET
`-- Fixed Asset
    |-- Land
    |-- Building
    |-- Vehicle
    `-- Equipment

REVENUE
`-- Sales Revenue

EXPENSE
`-- Operating Expense
    |-- Salary Expense
    |-- Electricity Expense
    `-- Water Expense
```

Relationship diagram:

```text
acc_account_categories (Tree)
        |
        |-- parent_id -> acc_account_categories.id
        |
        `-- 1 : N
             |
             v
        acc_accounts
             |
             v
   acc_journal_entry_details
             |
             v
      acc_monthly_balances
             |
             v
      Financial Reports
```

### What is not in this package

The current codebase does not include invoice, AR/AP, or payment controllers/routes. Those concepts may exist in a larger application, but they are not implemented here. Tax is covered as accounting data (codes, tax lines, posting templates, reports; see [Tax](#tax-50)); faktur and bupot numbers are issued by DJP Coretax and only stored, and the Coretax XML export is not included yet.

## Installation

Requires PHP ^8.3, Laravel 12 or 13 and `elgibor-solution/laravel-support` ^1.1 (installed as a dependency).

1. Require the package in your Laravel application.

```bash
composer require elgibor-solution/laravel-accounting
```

2. Publish the configuration file (`accounting:install` publishes `accounting-config`, lists the permissions and prints
   the next steps; it never migrates; rerun safely, `--force` overwrites).

```bash
php artisan accounting:install
# or: php artisan vendor:publish --tag=accounting-config
```

3. Publish the package migrations if you want them in your application database folder.

```bash
php artisan vendor:publish --tag=accounting-migrations
```

4. Run migrations.

```bash
php artisan migrate --path database/migrations/accounting
```

5. Seed the Indonesian standard chart of accounts template, account roles and ERP accounting services.

```bash
php artisan accounting:coa:seed --industry=dagang --entity=pt --tier=sak_ep
# or: php artisan db:seed --class="ESolution\LaravelAccounting\Database\Seeders\AccountingSeeder" (uses config accounting.coa)
```

The service provider also loads the package migrations automatically when Laravel is running in console.

`AccountingSeeder` installs the template from `config('accounting.coa')` (see [docs/coa.md](docs/coa.md)). It only inserts what is missing and refuses to mix with a 4.x chart; upgrade those with `accounting:coa:migrate`.

## Configuration

The package configuration lives in [`config/accounting.php`](./config/accounting.php).

### Available options

```php
return [
    'table_prefix' => 'acc_',
    'max_per_page' => (int) env('ACCOUNTING_MAX_PER_PAGE', 100), // cap for ?per_page on GET journals
    'master_data' => [
        'use_shared_database' => env('ACCOUNTING_USE_SHARED_DATABASE', false),
        'connection' => env('ACCOUNTING_MASTER_CONNECTION'),
    ],
    'journal' => [
        'auto_post' => true,
        'number_format' => 'JV/{YEAR}/{MONTH}/{SEQ}',
    ],
    'fiscal' => [
        'start_month' => 1,
    ],
    'routes' => [
        'enabled' => env('ACCOUNTING_ROUTES_ENABLED', true),
        'prefix' => 'api/accounting',
        'middleware' => ['api', 'auth:api'],
        'authorize' => env('ACCOUNTING_ROUTES_AUTHORIZE', true),
    ],
    'permissions' => [
        'accounts' => ['view' => 'Accounting.Accounts.View', /* create, edit, delete */],
        // categories, services, journals (view, create, reverse), reports (view)
    ],
    'money' => [
        'scale' => 2,
    ],
    'coa' => [ // default template for AccountingSeeder / accounting:coa:seed
        'industry' => env('ACCOUNTING_COA_INDUSTRY', 'dagang'), // dagang | jasa | manufaktur
        'entity' => env('ACCOUNTING_COA_ENTITY', 'pt'),         // pt | cv | ud | koperasi
        'tier' => env('ACCOUNTING_COA_TIER', 'sak_ep'),         // sak_indonesia | sak_ep | sak_emkm
    ],
    'roles' => ['extra' => []], // app-defined account roles
    'closing' => [
        'retained_earnings_account' => env('ACCOUNTING_RETAINED_EARNINGS_ACCOUNT'), // pure 4.x charts only (null = 3101)
        'use_income_summary' => env('ACCOUNTING_CLOSING_USE_INCOME_SUMMARY', false),
    ],
    'statements' => ['max_per_page' => 500],
    'tax' => [
        'rounding' => env('ACCOUNTING_TAX_ROUNDING', 'half_up'),                 // half_up | half_down | down | up
        'ppn_umum_kode_transaksi' => env('ACCOUNTING_TAX_PPN_KODE', '04'),     // 04 or 01 for 12% x 11/12 sales
    ],
];
```

- `table_prefix` controls every package table name.
- `master_data.use_shared_database` enables a shared master database for `acc_account_categories`, `acc_accounts`, `acc_services`, and `acc_service_accounts`.
- `master_data.connection` points to the master database connection name used when shared master mode is enabled.
- `journal.auto_post` determines whether a created journal is immediately posted.
- `journal.number_format` is used by `JournalService::generateJournalNo()` to build the journal number.
- `fiscal.start_month` is present for fiscal-year configuration.
- `routes.enabled` set to `false` to skip the package routes and register your own; wrap them in `PackageRoutes::marker('accounting')` (laravel-support) so `{tenantId}` / `X-Tenant` are read (an unmarked route naming `{tenantId}` fails with `LegacyConfigException`).
- `routes.prefix` (required while routes are enabled) and `routes.middleware` control package API routing. The default middleware is `['api', 'auth:api']`; `accounting.api.exceptions` is always appended.
- `routes.authorize` adds a `can:<permission>` middleware to every route (see [Permissions](#permissions)). A permission missing from the config fails closed (`can:accounting-unconfigured-permission`, denied).
- `permissions` maps each route to a `Module.Resource.Action` ability; rename to fit your app.
- Tenancy is configured once for all Elgibor packages in `config/elgibor.php` (laravel-support): `elgibor.tenancy.gate` (default Gate `elgibor.tenant-access`) and `elgibor.tenancy.user_attribute` (`ELGIBOR_TENANT_USER_ATTRIBUTE`, default `tenant_id`). See [Security](#security).
- `money.scale` is the number of decimals used for bcmath money math; keep it equal to the `decimal(18,2)` columns.
- `coa.*` selects the chart-of-accounts template (see [Chart of accounts](#chart-of-accounts-roles-and-statements-50)); `roles.extra` adds app roles (`['my_role' => ['type' => 'asset', 'label' => '...']]`).
- `closing.retained_earnings_account` is only used on a pure 4.x chart (no template accounts; null = the 4.x seed code `3101`); a 5.0 chart with an unmapped `saldo_laba` role refuses to close; `closing.use_income_summary` routes the year-end close through the `ikhtisar_laba_rugi` role.
- `statements.max_per_page` caps `per_page` on the Buku Besar and Jurnal Umum statements.
- `tax.rounding` is the whole-rupiah rounding of tax amounts; `tax.ppn_umum_kode_transaksi` is the faktur kode transaksi for `PPN_UMUM` sales with DPP Nilai Lain 11/12 (see [docs/tax.md](docs/tax.md)).
- The 4.x `cash_flow` config block is removed: the cash flow statement reads each account's `cash_flow_tag`.
- `journal.number_format` must contain `{SEQ}`; `{YEAR}` and `{MONTH}` are optional. One counter is kept per resolved prefix in `acc_journal_sequences`.

In shared master mode the chart of accounts, categories and service mappings live in one database: edits (create, rename, deactivate, delete) affect **all tenants**. Grant the `Edit`/`Delete` permissions accordingly.

Shared master mode does not change the public API. When it is disabled, the package keeps using the active application or tenant connection exactly as before.

### Response envelope (optional)

`ELGIBOR_RESPONSE_ENVELOPE` (`config('elgibor.responses.envelope')`, laravel-support) switches every Elgibor package in
the app at once. Default `false`: responses are byte-identical to 3.x (see [API Reference](#api-reference)). With
`true`, every package route answers `{status, message, data, errors}` (+ `meta` for the journal list, `code` for domain
errors) and its errors are rendered as the envelope:

```json
{"status": 200, "message": "Accounts retrieved successfully", "data": [], "errors": null}
{"status": 200, "message": "OK", "data": [{"id": "..."}], "errors": null, "meta": {"current_page": 1, "per_page": 15, "total": 42, "last_page": 3}}
{"status": 409, "message": "This journal has already been reversed.", "data": null, "errors": null, "code": "JOURNAL_ALREADY_REVERSED"}
{"status": 404, "message": "Not found.", "data": null, "errors": null}
{"status": 500, "message": "Server error.", "data": null, "errors": null}
```

Report payloads (`data`) are unchanged in both modes.

## Permissions

Every route requires an authenticated user (`auth:api`) and the ability below
(checked with `can:` middleware). Names come from `config('accounting.permissions')`.
With [elgibor-solution/laravel-authentication](https://github.com/elgiborsolution) v2 these
resolve through role permissions automatically; otherwise define Gates.

| Permission | Allows |
|---|---|
| `Accounting.Categories.View` | `GET categories`, `GET categories/{id}` |
| `Accounting.Categories.Create` | `POST categories` |
| `Accounting.Categories.Edit` | `PUT/PATCH categories/{id}`, `PATCH categories/{id}/toggle-status` |
| `Accounting.Categories.Delete` | `DELETE categories/{id}` |
| `Accounting.Accounts.View` | `GET accounts`, `GET accounts/{id}` |
| `Accounting.Accounts.Create` | `POST accounts` |
| `Accounting.Accounts.Edit` | `PUT/PATCH accounts/{id}`, `PATCH accounts/{id}/toggle-status` |
| `Accounting.Accounts.Delete` | `DELETE accounts/{id}` (accounts with ledger history are deactivated instead) |
| `Accounting.Services.View` | `GET services`, `GET services/{id}` |
| `Accounting.Services.Create` | `POST services` |
| `Accounting.Services.Edit` | `PUT/PATCH services/{id}`, `PATCH services/{id}/toggle-status` |
| `Accounting.Services.Delete` | `DELETE services/{id}` |
| `Accounting.Journals.View` | `GET journals`, `GET journals/{id}` |
| `Accounting.Journals.Create` | `POST journals` (manual journal; posted unless `post: false`), `POST journals/mapped` |
| `Accounting.Journals.Edit` | `PUT/PATCH journals/{id}` (drafts only) |
| `Accounting.Journals.Delete` | `DELETE journals/{id}` (drafts only) |
| `Accounting.Journals.Post` | `POST journals/{id}/post` |
| `Accounting.Journals.Reverse` | `POST journals/{id}/reverse` |
| `Accounting.Periods.View` | `GET periods` |
| `Accounting.Periods.Close` | `POST periods/{year}/{month}/close` |
| `Accounting.Periods.Reopen` | `POST periods/{year}/{month}/reopen` |
| `Accounting.Periods.PostSoftClosed` | not a route: post into a soft-closed month (adjusting entries) |
| `Accounting.AuditLogs.View` | `GET audit-logs` |
| `Accounting.Reports.View` | `GET reports/*`, `GET statements/*` |
| `Accounting.Reports.Export` | `format=csv` on `GET statements/*` (in addition to `Reports.View`) |
| `Accounting.Roles.View` | `GET account-roles` |
| `Accounting.Roles.Edit` | `PUT account-roles/{role}` |
| `Accounting.Periods.CloseYear` | `POST periods/{year}/close-year` |
| `Accounting.Periods.ReopenYear` | `POST periods/{year}/reopen-year` |
| `Accounting.TaxCodes.View` | `GET tax-codes`, `GET tax-codes/{id}` |
| `Accounting.TaxCodes.Create` | `POST tax-codes` (new code or new version) |
| `Accounting.TaxCodes.Edit` | `PUT/PATCH tax-codes/{id}` (only codes without tax lines) |
| `Accounting.TaxReports.View` | `GET tax/reports/*` |
| `Accounting.TaxReports.Export` | `format=csv` on `GET tax/reports/*` (in addition to `TaxReports.View`) |

Create them with:

```bash
php artisan authentication:sync-permissions \
  Accounting.Categories.View Accounting.Categories.Create Accounting.Categories.Edit Accounting.Categories.Delete \
  Accounting.Accounts.View Accounting.Accounts.Create Accounting.Accounts.Edit Accounting.Accounts.Delete \
  Accounting.Services.View Accounting.Services.Create Accounting.Services.Edit Accounting.Services.Delete \
  Accounting.Journals.View Accounting.Journals.Create Accounting.Journals.Edit Accounting.Journals.Delete \
  Accounting.Journals.Post Accounting.Journals.Reverse \
  Accounting.Periods.View Accounting.Periods.Close Accounting.Periods.Reopen Accounting.Periods.PostSoftClosed \
  Accounting.AuditLogs.View Accounting.Reports.View Accounting.Reports.Export Accounting.Roles.View Accounting.Roles.Edit \
  Accounting.Periods.CloseYear Accounting.Periods.ReopenYear
  Accounting.Journals.View Accounting.Journals.Create Accounting.Journals.Reverse \
  Accounting.Reports.View Accounting.Reports.Export Accounting.Roles.View Accounting.Roles.Edit \
  Accounting.Periods.CloseYear Accounting.Periods.ReopenYear \
  Accounting.TaxCodes.View Accounting.TaxCodes.Create Accounting.TaxCodes.Edit \
  Accounting.TaxReports.View Accounting.TaxReports.Export
```

Apps without laravel-authentication define Gates, e.g. `Gate::define('Accounting.Journals.Reverse', fn ($user) => $user->isAccountant());`.


## Usage

### Resolve the high-level service

[`src/Services/AccountingService.php`](./src/Services/AccountingService.php) is a convenience wrapper that exposes the package services:

```php
use ESolution\LaravelAccounting\Facades\Accounting;
use ESolution\LaravelAccounting\Services\AccountingService;

$accounting = app(AccountingService::class);

$journalService = $accounting->journal();
$coaService = $accounting->coa();
$mappingService = $accounting->mapping();
$closingService = $accounting->closing();
$reportService = $accounting->report();

$salesCashService = Accounting::service('SALES_CASH');
$catalog = Accounting::catalog();
```

### Use enum-backed service codes

The package now ships with an enum for standard accounting service codes so package logic can avoid hardcoded strings.

```php
use ESolution\LaravelAccounting\Enums\AccountingServiceCode;
use ESolution\LaravelAccounting\Facades\Accounting;

$service = Accounting::service(AccountingServiceCode::SALES_CASH);
$salesServices = Accounting::catalog()->sales();
```

### Create a manual journal

[`JournalService::journalManual()`](./src/Services/JournalService.php) accepts balanced debit/credit lines, validates account state and fiscal period, and creates a posted journal entry with details.

```php
use ESolution\LaravelAccounting\Services\JournalService;

$journal = app(JournalService::class)->journalManual([
    'trx_date' => '2026-01-15',
    'reference_no' => 'JU-20260115-0001',
    'description' => 'Office expense payment',
    'details' => [
        [
            'account_id' => 'uuid-account-1',
            'type' => 'D',
            'amount' => 150000,
            'description' => 'Office supplies',
        ],
        [
            'account_id' => 'uuid-account-2',
            'type' => 'K',
            'amount' => 150000,
            'description' => 'Cash payment',
        ],
    ],
]);
```

### Create a journal from a mapped service

[`JournalService::journalByMapping()`](./src/Services/JournalService.php) resolves the service and its mappings through repositories, validates `service_code`, checks mapping keys, and can auto-post when enabled in configuration. The method does not rely on cross-connection eager loading or `whereHas()` against master tables.

Pass an optional `idempotency_key` (string or integer, max 191 characters; anything else throws `InvalidJournalLineException`) when the call can be retried, for example from a bank webhook: a second call with the same key returns the journal created by the first one and writes nothing, even if the period has closed since. The retry returns the original journal **even if it was reversed since**, and the retry payload is not compared with the original. Without a key (or with an empty string) nothing is deduplicated. Unique violations on other indexes (e.g. `journal_no`) are rethrown as-is.

Concurrency: a unique index on `idempotency_key` rejects the second insert. Outside a caller transaction the losing call returns the winner's journal. Inside your own `DB::transaction` (MySQL REPEATABLE READ, PostgreSQL REPEATABLE READ/SERIALIZABLE) the winner may be invisible to your snapshot: the call then throws `DuplicateJournalException` (409, code `JOURNAL_DUPLICATE_IDEMPOTENCY_KEY`, `$e->idempotencyKey`); retry after your transaction ends. Keyless calls also work before the migration has run.

```php
use ESolution\LaravelAccounting\Enums\AccountingServiceCode;
use ESolution\LaravelAccounting\Services\JournalService;

$journal = app(JournalService::class)->journalByMapping([
    'service_code' => AccountingServiceCode::SALES_CREDIT,
    'trx_date' => '2026-01-15',
    'reference_no' => 'INV-0001',
    'idempotency_key' => 'invoice:INV-0001', // optional: a retry with the same key returns this journal
    'description' => 'Sales invoice INV-0001',
    'items' => [
        [
            'mapping_key' => 'cash_debit',
            'amount' => 1000000,
        ],
        [
            'mapping_key' => 'revenue_credit',
            'amount' => 1000000,
        ],
    ],
]);
```

### Read the chart of accounts tree

[`CoaService::getTree()`](./src/Services/CoaService.php) is documented as returning the category tree, with posting accounts grouped under their assigned categories. Report hierarchy lives in categories, not in accounts.

```php
use ESolution\LaravelAccounting\Services\CoaService;

$tree = app(CoaService::class)->getTree();
```

### Close a month

[`ClosingService::closeMonth()`](./src/Services/ClosingService.php) validates the fiscal period, checks journal balance, builds monthly balances, and marks the period as closed.

```php
use ESolution\LaravelAccounting\Services\ClosingService;

app(ClosingService::class)->closeMonth(2026, 1, auth()->id());
```

### Close through current month

[`ClosingService::closeThroughCurrentMonth()`](./src/Services/ClosingService.php) closes every open fiscal period up to the current month and returns the closed periods.

```php
use ESolution\LaravelAccounting\Services\ClosingService;

$closedPeriods = app(ClosingService::class)->closeThroughCurrentMonth(auth()->id());
```

Closing computes opening balances from the previous snapshot plus posted lines, so earlier months need not be closed first. Reopening a month deletes the monthly snapshots of that month and later months; balances are then computed from posted lines until it is closed again.

### Close a fiscal year

```php
app(ClosingService::class)->closeYear(2025, auth()->id());   // or: php artisan accounting:close-year 2025
app(ClosingService::class)->reopenYear(2025);                 // or: php artisan accounting:close-year 2025 --reopen
// multi-tenant: php artisan accounting:close-year 2025 --tenant=<tenant-id>
```

API: `POST /api/accounting/periods/{year}/close-year` (`Accounting.Periods.CloseYear`) and
`POST /api/accounting/periods/{year}/reopen-year` (`Accounting.Periods.ReopenYear`). `{year}` is the calendar year the
fiscal year starts in (`fiscal.start_month`).

- Requires all 12 months of the fiscal year closed and every earlier fiscal year with revenue/expense postings closed
  (409 `FISCAL_YEAR_NOT_CLOSABLE`). Later months may already be closed; their snapshots are adjusted. Concurrent closes
  of the same year return 409 `FISCAL_YEAR_CLOSED`.
- Posts one `YEAR_END_CLOSING` journal dated on the fiscal year's last day that zeroes every revenue/expense balance
  into the account mapped to the `saldo_laba` role (must be an active, postable EQUITY account, else
  500 `ACCOUNTING_MISCONFIGURED`). Only a pure 4.x chart without template accounts falls back to
  `closing.retained_earnings_account` (default: the 4.x seed code `3101`). The closed month's (and later months') snapshots are updated with it.
- Closing twice returns 409 `FISCAL_YEAR_CLOSED`; months of a closed year cannot be reopened until the year is reopened.
- `reopenYear` posts a reversal of the closing journal (same date) and keeps the months closed.
- P&L and cash flow ignore `YEAR_END_CLOSING` journals, so period performance is unchanged by the close.

If a fiscal period does not exist yet, the package now creates it automatically from the earliest journal date through the current month before closing.

### Generate statements

[`StatementService`](./src/Services/StatementService.php) builds the SAK statements with official captions and a
comparative column (details in [docs/coa.md](docs/coa.md#statements)):

```php
use ESolution\LaravelAccounting\Services\StatementService;

$statements = app(StatementService::class);

$statements->financialPosition('2026-12-31');                    // Laporan Posisi Keuangan (vs 2025-12-31)
$statements->profitOrLoss('2026-01-01', '2026-12-31');           // Laporan Laba Rugi dan Penghasilan Komprehensif Lain
$statements->changesInEquity('2026-01-01', '2026-12-31');        // Laporan Perubahan Ekuitas
$statements->cashFlow('2026-01-01', '2026-12-31', 'direct');     // Laporan Arus Kas (indirect by default)
$statements->trialBalance('2026-01-01', '2026-12-31');           // Neraca Saldo
$statements->generalLedger($accountId, '2026-01-01', '2026-12-31', page: 1, perPage: 100); // Buku Besar
$statements->generalJournal('2026-01-01', '2026-01-31');         // Jurnal Umum
$statements->statementSet('sak_emkm');                           // statements required for a tier
```

### Generate reports (4.x, deprecated)

The 4.x `reports/*` endpoints keep their response shape in 5.x and are deprecated in favour of `statements/*`.
[`ReportService`](./src/Services/ReportService.php) provides report methods that are also exposed through the API. General Ledger stays account-based for detail lookup, while Trial Balance, Profit Loss, Balance Sheet, and Cash Flow are documented as category-tree driven reports.

```php
use ESolution\LaravelAccounting\Services\ReportService;

$reportService = app(ReportService::class);

$generalLedger = $reportService->generalLedger($accountId, '2026-01-01', '2026-01-31');
$trialBalance = $reportService->trialBalance(2026, 1);
$profitLoss = $reportService->profitLoss(2026, 1);
$balanceSheet = $reportService->balanceSheet(2026, 1);
$profitLossRange = $reportService->profitLoss(null, null, '2026-01-01', '2026-03-31');
$cashFlow = $reportService->cashFlow(2026, 1); // or cashFlow(null, null, '2026-01-01', '2026-03-31')
```

### Tenancy modes

`accounting.tenancy.mode` (`ACCOUNTING_TENANCY_MODE`):

- `connection` (default, as in 4.x): one database per tenant (stancl/tenancy or `master_data`); `tenant_id` stays `''`.
- `column`: one shared database. Every table has `tenant_id`, filled from laravel-support's
  `TenantResolver::current()` on create (a caller-supplied `tenant_id` is ignored), every query is scoped to it by a
  global scope, and every unique key (account code, category code, journal number, idempotency key, ...) is per tenant.
  With no tenant resolved, reads and writes throw `TenantRequiredException` (403 `ACCOUNTING_TENANT_REQUIRED`); there
  is no "all tenants" fallback. Queue jobs wrap work in `TenantResolver::runAs($tenant, fn () => ...)`; commands take
  `--tenant=`.

### Dimensions and currency

Journal headers carry `entity_id` (legal entity / PT) and `branch_id`; lines carry `project_id`, `cost_center_id`,
`counterparty_type` + `counterparty_id`, `currency_code` (default `currency.base`, IDR), `exchange_rate`
(decimal 18,6) and `debit_foreign` / `credit_foreign`. All are optional strings (your own ids) and returned on reads.

```php
app(JournalService::class)->journalManual([
    'trx_date' => '2026-07-10',
    'branch_id' => 'JKT',
    'details' => [
        ['account_id' => $bank, 'type' => 'D', 'currency_code' => 'USD', 'exchange_rate' => '15500', 'amount_foreign' => '100'],
        ['account_id' => $sales, 'type' => 'K', 'amount' => '1550000', 'project_id' => 'PRJ-7'],
    ],
]);
```

- Debit/credit are always in the book currency. A foreign line needs `exchange_rate` and `amount_foreign`; the book
  amount is `round(amount_foreign x rate, 2)` (or must equal it when `amount` is also sent). Book-currency lines must
  use rate 1 and no foreign amount.
- `accounting.dimensions.<name> = false` ignores that input. Labels live in `lang/{id,en}/dimensions.php`
  (`php artisan vendor:publish --tag=accounting-lang` to rename them).
- Reports (`trial-balance`, `profit-loss`, `balance-sheet`, `cash-flow`, `general-ledger`) and `ReportService::filtered([...])`
  accept `entity_id`, `branch_id`, `project_id`, `cost_center_id`. `GET journals` filters by `entity_id` / `branch_id`.
- Reversals copy every dimension and swap the foreign amounts.

### Daily balances

`acc_daily_balances` keeps posted debit/credit per account, date and the dimensions in `daily_balances.dimensions`
(default entity, branch). It is updated in the posting transaction (posts and reversals), and balances/reports read it
instead of scanning journal lines. A filter on a dimension that is not tracked falls back to journal lines.
The migration backfills existing journals. After changing the tracked list, or to repair, run
`php artisan accounting:rebuild-balances [--from=Y-m-d] [--to=Y-m-d] [--tenant=]`.

### Journal lifecycle

- `POST journals` with `"post": false` saves a draft (it gets its journal number when created). Drafts can be
  replaced with `PUT journals/{id}`, deleted with `DELETE journals/{id}` and posted with `POST journals/{id}/post`
  (`JournalService::updateDraft()`, `deleteDraft()`, `post()`). Posted journals are immutable (409
  `ACCOUNTING_JOURNAL_NOT_DRAFT`); posting an already posted journal returns it unchanged.
- `POST journals/mapped` is `journalByMapping()` over HTTP (`service_code`, `items[]`).
- Idempotency: `idempotency_key` in the body (or an `Idempotency-Key` header) on `POST journals` and
  `POST journals/mapped`, or in the `journalManual()` / `journalByMapping()` input. A repeat returns the first journal
  (HTTP 200 instead of 201) and writes nothing. The same key with a different payload is 409
  `IDEMPOTENCY_KEY_REUSED`.
- `source_type` `YEAR_END_CLOSING`, `MANUAL_JOURNAL` and `OPENING_BALANCE` are reserved for the package (422).
  Year-end closing journals are undone only by reopen-year.
- Approval hook: bind `ESolution\LaravelAccounting\Contracts\JournalApprovalGate` (`allows(JournalEntry): bool`).
  `false` keeps new journals as drafts and makes `post` answer 409 `ACCOUNTING_JOURNAL_APPROVAL_PENDING`. Default:
  always allowed.
- Reversal: `POST journals/{id}/reverse` with `reason` and optional `date`: `today` (default), `original`,
  `next_open_period` or a `Y-m-d` date. The original journal gets status `reversed` (it and its reversal both stay in
  the ledger and net to zero).

### Month close (tutup buku) over the API

- `GET periods?fiscal_year=2026` lists the 12 months with `status` `open`, `soft_closed` or `closed`.
- `POST periods/{year}/{month}/close` hard-closes (snapshots balances, no posting). `{"mode": "soft"}` soft-closes:
  only users with `Accounting.Periods.PostSoftClosed` can still post adjusting entries. A soft-closed month can be
  hard-closed.
- `POST periods/{year}/{month}/reopen` reopens a soft- or hard-closed month. Invalid state transitions are 409
  `ACCOUNTING_PERIOD_STATE`.
- Command: `php artisan accounting:close-month 2026 3 [--soft] [--reopen] [--tenant=]`.

### Events

Dispatched after the database transaction commits (never on rollback), each with `tenantId`:
`JournalPosted`, `JournalReversed`, `PeriodClosed`, `PeriodReopened`, `YearClosed`, `YearReopened`
(namespace `ESolution\LaravelAccounting\Events`). The package cache is also flushed after commit.

### Integrity and audit log

- On MySQL and PostgreSQL the migrations add a CHECK constraint (line amounts >= 0, exactly one side > 0) and triggers
  that refuse UPDATE/DELETE of posted journals and their lines (marking a journal `reversed` is the only allowed change).
  MySQL with binary logging needs the TRIGGER privilege plus SUPER or `log_bin_trust_function_creators=1`; set
  `integrity.database_guards = false` if you cannot grant it. SQLite relies on the model guards.
- An account's `category_id` / `parent_id`, and a category's `type` / `parent_id`, cannot change once posted journals
  use them (409 `ACCOUNTING_STRUCTURE_LOCKED`). Category parents cannot form a cycle and must have the same type (422).
- Changes to accounts, categories, services, mappings, report mappings, fiscal periods and year closings are written
  to `acc_audit_logs` (before/after, user). `GET audit-logs?auditable_type=&auditable_id=&event=`.

### Seeding (4.x flat seeders)

The deprecated 4.x seeders (`AccountCategorySeeder`, `AccountSeeder`, `ServiceSeeder`, `ServiceAccountSeeder`, ...) now
insert missing rows only and never overwrite renamed accounts or edited mappings; set `accounting.seeding.sync = true`
for a run to reset them to the package defaults. `STOCK_TRANSFER` has default mappings. The 5.0 template seeder is
`accounting:coa:seed` (below), which also takes `--tenant=` in column mode.

## Chart of accounts, roles and statements (5.0)

Full reference: [docs/coa.md](docs/coa.md) (attributes, all template accounts, roles, service lines, statements,
4.x to 5.0 mapping).

- **Templates.** `AccountingSeeder` / `php artisan accounting:coa:seed` install the Indonesian standard chart for
  `--industry=dagang|jasa|manufaktur`, `--entity=pt|cv|ud|koperasi`, `--tier=sak_indonesia|sak_ep|sak_emkm`, in
  Indonesian (default) or English. Insert-missing only; `--sync` resets template rows; a 4.x chart is refused
  unless `--allow-legacy`.
- **Explicit classification.** Every account stores `account_type`, `normal_balance`, `current_class`,
  `cash_flow_tag`, `expense_function`, fiscal attributes and its parent header; the model validates them on save.
  Nothing is derived from the code's first digit.
- **Account roles.** Services and apps resolve stable role keys (`kas`, `bank`, `piutang_usaha`, `ppn_keluaran`,
  `saldo_laba`, ...) with overrides per entity, branch, counterparty or product (`AccountRoleService`,
  `GET/PUT account-roles`). `journalByMapping()` resolves mapping lines through roles; existing calls are unchanged.
- **Services.** The default catalog lives in [`ServiceCatalog`](./src/Support/ServiceCatalog.php) and
  `database/seeders/data/coa/services.php` (lines reference roles). Added `PURCHASE_CASH_VAT`,
  `PURCHASE_CREDIT_VAT`; `STOCK_TRANSFER` has inventory lines; `MONTH_END_CLOSING` is deprecated and no longer
  seeded (month closing posts no journal).
- **Statements.** `statements/*` endpoints (see [Generate statements](#generate-statements)), JSON or CSV.
- **4.x charts.** The upgrade migration classifies existing accounts from their categories;
  `php artisan accounting:coa:migrate --map=database/seeders/data/coa/legacy-4x-map.csv` refines the
  classification and maps roles without renumbering.

The 4.x flat seeders (`AccountCategorySeeder`, `AccountSeeder`, `ServiceSeeder`, `ServiceAccountSeeder`,
`ReportMappingSeeder`) remain available and are deprecated.

## Tax (5.0)

Full reference (Indonesian + English): [docs/tax.md](docs/tax.md).

- **Tax codes.** `acc_tax_codes` holds date-effective codes (rate, DPP fraction, Coretax object code, faktur kode
  transaksi, document type, GL roles), seeded by `AccountingSeeder` (insert-missing). A code that has tax lines is
  never edited: `POST tax-codes` with the same `code` and a later `effective_from` creates a new version.
- **Tax lines.** `journalByMapping()` accepts `items[].tax_lines[]`; each is validated (NPWP, NIK, NITKU, faktur
  number, masa, credit window) and stored in `acc_journal_tax_lines` in the same transaction as the journal.
- **Calculator.** `Accounting::tax()`: `ppn()`, `withholding()`, `pph21Monthly()`, `pph21Daily()`, `pph21Annual()`,
  `corporateIncomeTax()`, `pph25Installment()`, `deferredTax()`; whole-rupiah rounding (`accounting.tax.rounding`).
- **Posting templates.** `Accounting::taxPosting()`: sales/purchase with PPN and returns, PPN netting per masa,
  withholding on vendor and customer payments, payroll PPh 21, PPh 25, current and deferred income tax,
  `attachDocument()` for numbers issued after posting.
- **Reports.** `Accounting::taxReports()` and `tax/reports/{ppn-masa,pph-masa,bupot,fiscal-reconciliation,calendar}`,
  JSON or CSV with Indonesian headers.

```php
Accounting::tax()->ppn('1000000', 'PPN_UMUM', '2026-03-10')['ppn'];   // "110000.00"
Accounting::taxPosting()->salesWithPpn(['trx_date' => '2026-03-10', 'price' => 1000000, 'counterparty' => ['name' => 'PT Pembeli']]);
Accounting::taxReports()->ppnSummary('2026-03');
```

## API Reference

With the envelope off (default), endpoints return the package response format from [`ApiResponse`](./src/Traits/ApiResponse.php) (with it on, see [Response envelope](#response-envelope-optional)):

```json
{
  "status": 200,
  "message": "Accounts retrieved successfully",
  "data": []
}
```

Validation failures use the same wrapper:

```json
{
  "status": 422,
  "message": "Validation Error",
  "errors": {
    "category_id": ["The category id field is required."]
  },
  "data": null
}
```

### Security

- Routes are authenticated and authorized by default. Relax via `routes.middleware` / `routes.authorize` only if your app guards the prefix itself.
- **Tenants.** A tenant named by the `{tenantId}` route segment or the `X-Tenant` header (read through
  laravel-support's `TenantResolver`, only on the package routes; route and header naming different tenants = 403) is
  first looked up with stancl/tenancy (`tenancy()` + `tenancy.tenant_model`; unknown = 404), then its tenant key is
  authorized: an authenticated user must pass the `elgibor.tenant-access` Gate (receives the key **string**) or, when
  no such Gate is defined, have `ELGIBOR_TENANT_USER_ATTRIBUTE` (default `tenant_id`) equal to it; a request without a
  user must carry the same key in the request attribute `elgibor.trusted_tenant`, which only your own service-auth
  middleware may set. Otherwise 403. The request never falls back to the default database; nothing named = central.

  ```php
  Gate::define('elgibor.tenant-access', fn ($user, string $tenantId) => $user->tenants()->whereKey($tenantId)->exists());
  ```
- **Ledger integrity.** Posted journals and their lines cannot be updated or deleted, and lines cannot be added to or moved into a posted journal (Eloquent model guards); corrections are made by reversal.
  The guards run on model events only: query-builder mass `update()`/`delete()` (e.g. `JournalEntry::query()->update(...)`, `DB::table(...)`) bypasses them, so do not write to the ledger tables that way.
  Journal lines reference accounts with `ON DELETE RESTRICT`. With a shared master database there is no cross-database FK,
  so only the current tenant's ledger is checked before an account is deleted.
- Money is computed with bcmath (`ext-bcmath` is required), never float, and returned in JSON as exact decimal strings (e.g. `"1234.50"`).

### Base route

Machine-readable spec: [`docs/openapi.json`](docs/openapi.json) (OpenAPI 3.1, generated by `composer openapi`; each operation lists its required permission in `x-permission`). Paths use the default prefix `api/accounting`; routes are absent at runtime when `accounting.routes.enabled` is false. Tenant-aware variants are listed separately; the `X-Tenant` header alternative is not in the spec.

The package registers routes under the configured prefix:

- `GET|POST /api/accounting/...`
- Tenant-aware variants: `/{tenantId}/...` under the same prefix

The current route set is:

- `GET /api/accounting/categories`
- `POST /api/accounting/categories`
- `GET /api/accounting/categories/{id}`
- `PUT /api/accounting/categories/{id}`
- `DELETE /api/accounting/categories/{id}`
- `PATCH /api/accounting/categories/{id}/toggle-status`
- `GET /api/accounting/accounts`
- `POST /api/accounting/accounts`
- `GET /api/accounting/accounts/{id}`
- `PUT /api/accounting/accounts/{id}`
- `DELETE /api/accounting/accounts/{id}`
- `PATCH /api/accounting/accounts/{id}/toggle-status`
- `GET /api/accounting/services`
- `POST /api/accounting/services`
- `GET /api/accounting/services/{id}`
- `PUT /api/accounting/services/{id}`
- `DELETE /api/accounting/services/{id}`
- `PATCH /api/accounting/services/{id}/toggle-status`
- `POST /api/accounting/journals`
- `GET /api/accounting/journals`
- `GET /api/accounting/journals/{id}`
- `POST /api/accounting/journals/{id}/reverse`
- `GET /api/accounting/reports/general-ledger`
- `GET /api/accounting/reports/trial-balance`
- `GET /api/accounting/reports/profit-loss`
- `GET /api/accounting/reports/balance-sheet`
- `GET /api/accounting/reports/cash-flow`
- `GET /api/accounting/statements`
- `GET /api/accounting/statements/financial-position`
- `GET /api/accounting/statements/profit-or-loss`
- `GET /api/accounting/statements/changes-in-equity`
- `GET /api/accounting/statements/cash-flow`
- `GET /api/accounting/statements/trial-balance`
- `GET /api/accounting/statements/general-ledger`
- `GET /api/accounting/statements/general-journal`
- `GET /api/accounting/account-roles`
- `PUT /api/accounting/account-roles/{role}`
- `POST /api/accounting/periods/{year}/close-year`
- `POST /api/accounting/periods/{year}/reopen-year`
- `GET /api/accounting/tax-codes`, `POST /api/accounting/tax-codes`
- `GET /api/accounting/tax-codes/{id}`, `PUT/PATCH /api/accounting/tax-codes/{id}`
- `GET /api/accounting/tax/reports/{ppn-masa,pph-masa,bupot,fiscal-reconciliation,calendar}`

### Accounts API

#### Create account

`POST /api/accounting/accounts`

Request body:

```json
{
  "category_id": 12,
  "code": "1002",
  "name": "Bank BCA",
  "is_postable": true,
  "is_active": true
}
```

Sample response:

```json
{
  "status": 201,
  "message": "Account created successfully",
  "data": {
    "id": 125,
    "category_id": 12,
    "code": "1002",
    "name": "Bank BCA",
    "is_postable": true,
    "is_active": true
  }
}
```

#### List accounts

`GET /api/accounting/accounts?search=1001`

The documented design assumes each returned account includes its related category because every posting account must belong to exactly one category.

### Services API

#### Create service with mappings

`POST /api/accounting/services`

Request body:

```json
{
  "service_code": "TEST_SERVICE",
  "service_name": "Test Service",
  "module_name": "TEST",
  "mappings": [
    {
      "mapping_key": "test_d",
      "mapping_name": "Test Debit",
      "position": "D",
      "account_id": 125
    },
    {
      "mapping_key": "test_k",
      "mapping_name": "Test Credit",
      "position": "K",
      "is_dynamic": true
    }
  ]
}
```

Sample response:

```json
{
  "status": 201,
  "message": "Service created successfully",
  "data": {
    "id": "a11d8b76-1d6a-4d4c-b2cb-7e4f8d8f67c2",
    "service_code": "TEST_SERVICE",
    "service_name": "Test Service",
    "module_name": "TEST",
    "mappings": []
  }
}
```

### Journal API

#### List journals

`GET /api/accounting/journals`

Query parameters supported by the controller:

- `page`
- `per_page`
- `search`
- `start_date`
- `end_date`
- `status`

#### Get journal detail

`GET /api/accounting/journals/{id}`

The controller returns the journal header with loaded `details.account` and `service` relations.

### Reports API

#### General ledger

`GET /api/accounting/reports/general-ledger?account_id={account_id}&start_date=2026-01-01&end_date=2026-01-31`

Request validation requires:

- `account_id` as a numeric account identifier
- `start_date` as a date
- `end_date` as a date that is on or after `start_date`

Sample response shape:

```json
{
  "status": 200,
  "message": "General Ledger retrieved successfully",
  "data": {
    "account": {
      "id": 101,
      "code": "1000",
      "name": "Kas",
      "category_path": ["ASSET", "Current Asset", "Cash & Cash Equivalent"]
    },
    "opening_balance": "0.00",
    "details": []
  }
}
```

#### Trial balance

`GET /api/accounting/reports/trial-balance?year=2026&month=1`

The report is structured by `acc_account_categories` and rolls balances from posting accounts into the category tree.

Example shape:

```json
{
  "data": [
    {
      "type": "ASSET",
      "category_name": "Current Asset",
      "balance": "175000000.00",
      "children": [
        {
          "category_name": "Cash & Cash Equivalent",
          "balance": "150000000.00",
          "accounts": [
            {"code": "1000", "name": "Kas", "balance": "10000000.00"},
            {"code": "1010", "name": "Bank BCA", "balance": "90000000.00"},
            {"code": "1011", "name": "Bank Mandiri", "balance": "50000000.00"}
          ]
        }
      ]
    }
  ]
}
```

#### Profit & loss

`GET /api/accounting/reports/profit-loss?year=2026&month=1` (that month) or
`GET /api/accounting/reports/profit-loss?start_date=2026-01-01&end_date=2026-03-31` (any range).

Figures are the posted movement of revenue and expense accounts inside the period (not cumulative). Open months are included.

Example shape:

```json
{
  "data": {
    "revenue": [
      {
        "category_name": "Sales Revenue",
        "balance": "250000000.00",
        "accounts": [
          {"code": "4001", "name": "Penjualan Retail", "balance": "180000000.00"},
          {"code": "4002", "name": "Penjualan Online", "balance": "70000000.00"}
        ]
      }
    ],
    "expense": [
      {
        "category_name": "Operating Expense",
        "balance": "95000000.00",
        "children": [
          {"category_name": "Salary Expense", "balance": "60000000.00"},
          {"category_name": "Electricity Expense", "balance": "20000000.00"},
          {"category_name": "Water Expense", "balance": "15000000.00"}
        ]
      }
    ],
    "net_income": "155000000.00"
  }
}
```

#### Balance sheet

`GET /api/accounting/reports/balance-sheet?year=2026&month=1`

Balances as of the end of the month, including open months. Profit and loss that has not been closed into equity by a
year-end close is reported as `retained_earnings` (unclosed years before the current fiscal year, see `fiscal.start_month`)
and `current_year_earnings`; both are included in `total_equity`, so `total_assets` equals `total_liabilities_and_equity`.
Closed years already sit in the retained-earnings equity account and are not counted again.

Example shape:

```json
{
  "data": {
    "asset": [
      {"category_name": "Current Asset", "balance": "175000000.00"},
      {"category_name": "Fixed Asset", "balance": "320000000.00"}
    ],
    "liability": [
      {"category_name": "Current Liability", "balance": "85000000.00"}
    ],
    "equity": [
      {"category_name": "Owner Equity", "balance": "300000000.00"}
    ],
    "retained_earnings": "80000000.00",
    "current_year_earnings": "30000000.00"
  },
  "total_assets": "495000000.00",
  "total_liabilities": "85000000.00",
  "total_equity": "410000000.00",
  "total_liabilities_and_equity": "495000000.00"
}
```

#### Cash flow

`GET /api/accounting/reports/cash-flow?year=2026&month=1` or `?start_date=...&end_date=...`

Indirect method, computed from posted lines (year-end closing journals excluded):

- **Operating:** net income + changes in non-cash current assets/liabilities + non-cash adjustment accounts
  (e.g. accumulated depreciation).
- **Investing:** other (non-current) assets.
- **Financing:** other liabilities and equity.

Classification (5.0) uses each account's attributes: `cash_flow_tag = cash` marks cash and cash equivalents,
`cash_flow_activity` / the tag's default activity picks the section, and non-cash adjustment tags (`depreciation`,
`amortisation`, `impairment`, `deferred_tax`) go to operating adjustments. The 4.x `config('accounting.cash_flow')`
lists are no longer read (the upgrade migration copies them onto the accounts once).

```json
{
  "method": "indirect",
  "period": {"start_date": "2026-01-01", "end_date": "2026-01-31"},
  "data": {
    "operating": {"net_income": "2100.00", "adjustments": [{"code": "1101", "name": "Accounts Receivable", "amount": "-2000.00"}], "total_operating": "1000.00"},
    "investing": {"items": [{"code": "1230", "amount": "-4000.00"}], "total_investing": "-4000.00"},
    "financing": {"items": [{"code": "3000", "amount": "10000.00"}], "total_financing": "12000.00"}
  },
  "net_change_in_cash": "9000.00",
  "reconciliation": {"opening_cash": "0.00", "net_change_in_cash": "9000.00", "closing_cash": "9000.00", "difference": "0.00", "is_reconciled": true}
}
```

`closing_cash` is computed independently from the cash accounts' own balance at the end date (closed snapshots + posted
lines), not from the sections; `is_reconciled` is false when the ledger holds cash the classification cannot explain
(e.g. imported snapshots without matching lines).

### Internal service methods

These methods are available through the package but are not exposed as routes in the current codebase:

- [`JournalService::journalByMapping(array $data)`](./src/Services/JournalService.php)
- [`JournalService::journalManual(array $data)`](./src/Services/JournalService.php)
- [`JournalService::post($id)`](./src/Services/JournalService.php)
- [`CoaService::createAccount(array $data)`](./src/Services/CoaService.php)
- [`CoaService::getTree()`](./src/Services/CoaService.php)
- [`CoaService::activateAccount($id)`](./src/Services/CoaService.php)
- [`CoaService::deactivateAccount($id)`](./src/Services/CoaService.php)
- [`MappingService::findByKey(string $key)`](./src/Services/MappingService.php)
- [`MappingService::getByService($serviceId)`](./src/Services/MappingService.php)
- [`ClosingService::closeMonth($year, $month, $userId = null)`](./src/Services/ClosingService.php)
- [`ClosingService::closeThroughCurrentMonth($userId = null)`](./src/Services/ClosingService.php)
- [`ClosingService::closeUntilCurrentMonth($userId = null)`](./src/Services/ClosingService.php)
- [`ClosingService::reopenMonth($year, $month, $userId = null)`](./src/Services/ClosingService.php)

## Architecture Flow

```text
Business Module
    ->
Service Catalog
    ->
Account Mapping Engine
    ->
Journal Engine
    ->
Fiscal Period
    ->
Monthly Summary
    ->
Financial Reports
```

## Data Flow

1. A business module selects a standard service from the default `ServiceCatalog` or a custom service in `acc_services`.
2. The account mapping engine validates the selected service and loads its debit/credit mapping rules.
3. `JournalService` validates that every entry is balanced and that the fiscal period is not closed.
4. A journal header is created in `acc_journal_entries`, with detail lines stored in `acc_journal_entry_details`.
5. If `accounting.journal.auto_post` is enabled, the journal is immediately marked as `posted`.
6. `ClosingService` aggregates posted journal activity into `acc_monthly_balances` for each posting account.
7. `ReportService` reads posting-account balances and rolls them up through `acc_account_categories.parent_id` to generate category-tree based reports.

## Package Models

The package defines these main Eloquent models:

- [`AccountCategory`](./src/Models/AccountCategory.php)
- [`Account`](./src/Models/Account.php)
- [`Service`](./src/Models/Service.php)
- [`ServiceAccount`](./src/Models/ServiceAccount.php)
- [`JournalEntry`](./src/Models/JournalEntry.php)
- [`JournalEntryDetail`](./src/Models/JournalEntryDetail.php)
- [`FiscalPeriod`](./src/Models/FiscalPeriod.php)
- [`MonthlyBalance`](./src/Models/MonthlyBalance.php)
- [`ReportMapping`](./src/Models/ReportMapping.php)
- [`TaxCode`](./src/Models/TaxCode.php) (date-effective tax master)
- [`JournalTaxLine`](./src/Models/JournalTaxLine.php) (tax data of a journal line)

In this documentation baseline, account hierarchy is modeled only in `AccountCategory`, while `Account` is treated as a posting leaf with mandatory `category_id`.

## Notes for Integrators

- The package uses cache tags for accounts, categories, services, and journals. On stores without tag support (file, database) caching is skipped instead of failing.
- Domain errors extend `ESolution\LaravelAccounting\Exceptions\AccountingException` (implements laravel-support's
  `ApiException`) and render on API routes as `{"status", "message", "code", "errors": null, "data": null}` (envelope
  on: `{"status", "message", "data": null, "errors": null, "code"}`):

  | Exception | HTTP | `code` |
  |---|---|---|
  | `PeriodLockedException` | 409 | `ACCOUNTING_PERIOD_LOCKED` |
  | `JournalAlreadyReversedException` | 409 | `JOURNAL_ALREADY_REVERSED` |
  | `JournalNotReversibleException` | 409 | `JOURNAL_NOT_REVERSIBLE` |
  | `DuplicateJournalException` | 409 | `JOURNAL_DUPLICATE_IDEMPOTENCY_KEY` |
  | `JournalImmutableException` | 409 | `JOURNAL_IMMUTABLE` |
  | `UnbalancedJournalException` | 422 | `JOURNAL_UNBALANCED` |
  | `InvalidJournalLineException` | 422 | `JOURNAL_INVALID_LINE` |

  Reversing an unknown journal returns 404. Unexpected errors still return a generic 500 without internals.
- Route handlers support a tenant context from `{tenantId}` or `X-Tenant`; see [Security](#security).
- Master data lookup is repository-driven so the same service layer works for single database, multi database, and multi tenant setups.
- The service layer currently shows a naming mismatch between controller or request fields (`status`, `mappings`) and the `Service` model or schema (`is_active`, `accounts()`), so confirm service create or update behavior against the live app before depending on it.
- The VAT services (e.g. `SALES_CASH_VAT`) carry "11%" only in their names; the package never computes tax. Callers pass the VAT amount, so a rate change needs no code change (rename the seeded services if desired).

## Events

None.

## Testing

```bash
composer install
composer test
```

Tests run the real package migrations on SQLite through Orchestra Testbench.

## Upgrading

4.0 moves `route` to `routes`, replaces the `tenancy` block and the `accounting-tenant-access` Gate with laravel-support's
`elgibor.tenant-access` Gate, removes `AccountingPeriodLockedException` and requires PHP ^8.3. Responses are unchanged
unless you enable `ELGIBOR_RESPONSE_ENVELOPE`. See [UPGRADE.md](UPGRADE.md) for every step (also 3.0 and 2.0).
