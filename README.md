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
- General ledger, trial balance, profit & loss, balance sheet, and cash flow reports aggregated through the category tree
- Tenant-aware routes when a `{tenantId}` segment is used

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

The current codebase does not include invoice, tax, AR/AP, or payment controllers/routes. Those concepts may exist in a larger application, but they are not implemented here.

## Installation

1. Require the package in your Laravel application.

```bash
composer require elgibor-solution/laravel-accounting
```

2. Publish the configuration file if you want to customize defaults.

```bash
php artisan vendor:publish --tag=accounting-config
```

3. Publish the package migrations if you want them in your application database folder.

```bash
php artisan vendor:publish --tag=accounting-migrations
```

4. Run migrations.

```bash
php artisan migrate --path database/migrations/accounting
```

5. Seed the default chart of accounts, account categories, and ERP accounting services.

```bash
php artisan db:seed --class="ESolution\LaravelAccounting\Database\Seeders\AccountingSeeder"
```

The service provider also loads the package migrations automatically when Laravel is running in console.

`AccountingSeeder` now includes the default ERP accounting service catalog, so a fresh installation starts with standard transaction services in `acc_services`.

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
    'route' => [
        'enabled' => env('ACCOUNTING_ROUTES_ENABLED', true),
        'prefix' => 'api/accounting',
        'middleware' => ['api', 'auth:api'],
        'authorize' => env('ACCOUNTING_ROUTES_AUTHORIZE', true),
    ],
    'permissions' => [
        'accounts' => ['view' => 'Accounting.Accounts.View', /* create, edit, delete */],
        // categories, services, journals (view, create, reverse), reports (view)
    ],
    'tenancy' => [
        'gate' => 'accounting-tenant-access',
        'require_gate' => env('ACCOUNTING_TENANCY_REQUIRE_GATE', true),
    ],
    'money' => [
        'scale' => 2,
    ],
];
```

- `table_prefix` controls every package table name.
- `master_data.use_shared_database` enables a shared master database for `acc_account_categories`, `acc_accounts`, `acc_services`, and `acc_service_accounts`.
- `master_data.connection` points to the master database connection name used when shared master mode is enabled.
- `journal.auto_post` determines whether a created journal is immediately posted.
- `journal.number_format` is used by `JournalService::generateJournalNo()` to build the journal number.
- `fiscal.start_month` is present for fiscal-year configuration.
- `route.enabled` set to `false` to skip the package routes and register your own.
- `route.prefix` and `route.middleware` control package API routing. The default middleware is `['api', 'auth:api']`.
- `route.authorize` adds a `can:<permission>` middleware to every route (see [Permissions](#permissions)). A permission missing from the config fails closed (`can:accounting-unconfigured-permission`, denied).
- `permissions` maps each route to a `Module.Resource.Action` ability; rename to fit your app.
- `tenancy.gate` / `tenancy.require_gate` control tenant access checks (see [Security](#security)).
- `money.scale` is the number of decimals used for bcmath money math; keep it equal to the `decimal(18,2)` columns.
- `journal.number_format` must contain `{SEQ}`; `{YEAR}` and `{MONTH}` are optional. One counter is kept per resolved prefix in `acc_journal_sequences`.

In shared master mode the chart of accounts, categories and service mappings live in one database: edits (create, rename, deactivate, delete) affect **all tenants**. Grant the `Edit`/`Delete` permissions accordingly.

Shared master mode does not change the public API. When it is disabled, the package keeps using the active application or tenant connection exactly as before.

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
  into `closing.retained_earnings_account` (default code `3101`; must be an active, postable EQUITY account, else
  500 `ACCOUNTING_MISCONFIGURED`). The closed month's (and later months') snapshots are updated with it.
- Closing twice returns 409 `FISCAL_YEAR_CLOSED`; months of a closed year cannot be reopened until the year is reopened.
- `reopenYear` posts a reversal of the closing journal (same date) and keeps the months closed.
- P&L and cash flow ignore `YEAR_END_CLOSING` journals, so period performance is unchanged by the close.

If a fiscal period does not exist yet, the package now creates it automatically from the earliest journal date through the current month before closing.

### Generate reports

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

## Default ERP Accounting Services

`DefaultAccountingServicesSeeder` seeds `acc_services` with a standard ERP-ready service catalog. The seeder is idempotent and uses `updateOrCreate()` so rerunning seeds updates definitions without creating duplicates.

### Module grouping

| Module | Service Codes |
| --- | --- |
| SALES | `SALES_CASH`, `SALES_CASH_VAT`, `SALES_CREDIT`, `SALES_CREDIT_VAT`, `SALES_RETURN`, `SALES_DISCOUNT`, `SALES_WRITE_OFF` |
| PURCHASE | `PURCHASE_CASH`, `PURCHASE_CREDIT`, `PURCHASE_RETURN` |
| INVENTORY | `STOCK_OPENING`, `STOCK_ADJUSTMENT_PLUS`, `STOCK_ADJUSTMENT_MINUS`, `STOCK_TRANSFER`, `STOCK_OPNAME_GAIN`, `STOCK_OPNAME_LOSS` |
| FINANCE | `CASH_IN`, `CASH_OUT`, `BANK_TRANSFER`, `JOURNAL_MANUAL`, `PETTY_CASH` |
| EXPENSE | `EXPENSE`, `PREPAID_EXPENSE` |
| PAYROLL | `PAYROLL`, `PAYROLL_ACCRUAL` |
| ASSET | `ASSET_PURCHASE`, `ASSET_DEPRECIATION`, `ASSET_DISPOSAL`, `ASSET_REVALUATION` |
| ACCOUNT_RECEIVABLE | `CUSTOMER_RECEIVABLE_PAYMENT`, `CUSTOMER_RECEIVABLE_WRITE_OFF` |
| ACCOUNT_PAYABLE | `VENDOR_PAYMENT`, `VENDOR_PAYABLE_WRITE_OFF` |
| TAX | `TAX_OUTPUT`, `TAX_INPUT`, `VAT_PAYMENT`, `TAX_PAYMENT` |
| CLOSING | `MONTH_END_CLOSING`, `YEAR_END_CLOSING` |

### Purpose of each service

| Service Code | Purpose |
| --- | --- |
| `SALES_CASH` | Cash sales recognized immediately without creating receivables. |
| `SALES_CASH_VAT` | Cash sales with output VAT recognition and VAT payable. |
| `SALES_CREDIT` | Sales invoices that create customer receivables. |
| `SALES_CREDIT_VAT` | Credit sales with output VAT recognition and VAT payable. |
| `SALES_RETURN` | Reversals for goods returned by customers. |
| `SALES_DISCOUNT` | Discounts granted on sales transactions. |
| `SALES_WRITE_OFF` | Sales-related balances written off after approval. |
| `PURCHASE_CASH` | Purchases paid immediately by cash or bank. |
| `PURCHASE_CREDIT` | Purchases that create vendor payables. |
| `PURCHASE_RETURN` | Returns of purchased goods to vendors. |
| `STOCK_OPENING` | Initial inventory balance recognition. |
| `STOCK_ADJUSTMENT_PLUS` | Positive inventory adjustments. |
| `STOCK_ADJUSTMENT_MINUS` | Negative inventory adjustments. |
| `STOCK_TRANSFER` | Inventory movement between locations. |
| `STOCK_OPNAME_GAIN` | Surplus stock found during stock count. |
| `STOCK_OPNAME_LOSS` | Missing stock found during stock count. |
| `CASH_IN` | General non-sales cash receipts. |
| `CASH_OUT` | General non-purchase cash disbursements. |
| `BANK_TRANSFER` | Transfers between cash and bank accounts. |
| `JOURNAL_MANUAL` | Manual accounting adjustments entered by finance users. |
| `PETTY_CASH` | Petty cash funding, usage, and replenishment. |
| `EXPENSE` | Standard operating expense recognition. |
| `PREPAID_EXPENSE` | Prepaid expense acquisition and amortization flows. |
| `PAYROLL` | Payroll payment transactions. |
| `PAYROLL_ACCRUAL` | Payroll accrual and liability recognition. |
| `ASSET_PURCHASE` | Fixed asset acquisitions and capitalization. |
| `ASSET_DEPRECIATION` | Periodic depreciation entries. |
| `ASSET_DISPOSAL` | Disposal or retirement of fixed assets. |
| `ASSET_REVALUATION` | Approved asset revaluation entries. |
| `CUSTOMER_RECEIVABLE_PAYMENT` | Customer payments against receivables. |
| `CUSTOMER_RECEIVABLE_WRITE_OFF` | Write-off of uncollectible receivables. |
| `VENDOR_PAYMENT` | Vendor payments against payables. |
| `VENDOR_PAYABLE_WRITE_OFF` | Write-off of payable balances after reconciliation. |
| `TAX_OUTPUT` | Output tax recognition from taxable sales. |
| `TAX_INPUT` | Input tax recognition from taxable purchases or expenses. |
| `VAT_PAYMENT` | Settlement of output VAT payable to the tax authority. |
| `TAX_PAYMENT` | Settlement of tax liabilities. |
| `MONTH_END_CLOSING` | Month-end adjustment and closing entries. |
| `YEAR_END_CLOSING` | Year-end closing and retained earnings transfer. |

### Service catalog registry

[`ServiceCatalog`](./src/Support/ServiceCatalog.php) is the central registry for default services. It groups services by module through `all()`, `sales()`, `purchase()`, `inventory()`, `finance()`, `expense()`, `payroll()`, `asset()`, `receivable()`, `payable()`, `tax()`, and `closing()`. The sales module now includes VAT-aware entries, and the tax module includes a dedicated VAT payment service.

## Default ERP Journal Templates

`DefaultServiceAccountMappingsSeeder` seeds `acc_service_accounts` with production-ready journal templates for the default ERP services. The seeder resolves `account_id` from seeded `account_code`, never hardcodes account IDs, and uses `updateOrCreate()` for idempotent installs and upgrades. In shared master mode, the seeders write master data through `ACCOUNTING_MASTER_CONNECTION`; otherwise they use the active application or tenant connection.

### What `acc_service_accounts` does

- Journal template registry
- Account mapping engine
- Auto journal generator blueprint
- Dynamic account resolver
- Validation layer for required mapping keys

### Default category and posting account examples

| Type | Category path | Example posting accounts |
| --- | --- | --- |
| `ASSET` | `Current Asset > Cash & Cash Equivalent` | `Kas`, `Bank BCA`, `Bank Mandiri` |
| `ASSET` | `Current Asset > Account Receivable` | `Piutang Dagang`, `Piutang Karyawan` |
| `ASSET` | `Current Asset > Inventory` | `Persediaan Barang Dagang`, `Inventory In Transit` |
| `ASSET` | `Current Asset > Prepaid Expense` | `Uang Muka Pembelian`, `Pajak Dibayar Dimuka` |
| `ASSET` | `Fixed Asset > Land / Building / Vehicle / Equipment` | `Tanah`, `Bangunan`, `Kendaraan`, `Peralatan Kantor` |
| `LIABILITY` | `Current Liability` | `Hutang Dagang`, `Hutang Pajak`, `Uang Muka Penjualan` |
| `EQUITY` | `Owner Equity` | `Modal Pemilik`, `Saldo Laba Tahun Berjalan` |
| `REVENUE` | `Sales Revenue` | `Penjualan Retail`, `Penjualan Online` |
| `EXPENSE` | `Operating Expense > Salary / Electricity / Water` | `Salary Expense`, `Electricity Expense`, `Water Expense` |

### Template registry

[`ServiceAccountTemplateRegistry`](./src/Support/ServiceAccountTemplateRegistry.php) centralizes the default mapping blueprints. Each template definition includes:

- `mapping_key`
- `mapping_name`
- `position`
- `account_code`
- `sequence_no`
- `is_dynamic`
- `is_required`
- `is_active`

### Default mapping matrix

| Service Code | Default Mappings | Dynamic |
| --- | --- | --- |
| `SALES_CASH` | `sales_cash_cash_d`, `sales_cash_sales_k`, `sales_cash_cogs_d`, `sales_cash_inventory_k` | Cash/Bank |
| `SALES_CASH_VAT` | `sales_cash_vat_cash_d`, `sales_cash_vat_sales_k`, `sales_cash_vat_vat_k`, `sales_cash_vat_cogs_d`, `sales_cash_vat_inventory_k` | Cash/Bank |
| `SALES_CREDIT` | `sales_credit_ar_d`, `sales_credit_sales_k`, `sales_credit_cogs_d`, `sales_credit_inventory_k` | No |
| `SALES_CREDIT_VAT` | `sales_credit_vat_ar_d`, `sales_credit_vat_sales_k`, `sales_credit_vat_vat_k`, `sales_credit_vat_cogs_d`, `sales_credit_vat_inventory_k` | No |
| `SALES_RETURN` | `sales_return_sales_return_d`, `sales_return_receivable_k`, `sales_return_inventory_d`, `sales_return_cogs_k` | Receivable/Cash |
| `SALES_DISCOUNT` | `sales_discount_discount_d`, `sales_discount_receivable_k` | Receivable/Cash |
| `SALES_WRITE_OFF` | `sales_writeoff_bad_debt_d`, `sales_writeoff_ar_k` | No |
| `PURCHASE_CASH` | `purchase_cash_inventory_d`, `purchase_cash_cash_k` | Cash/Bank |
| `PURCHASE_CREDIT` | `purchase_credit_inventory_d`, `purchase_credit_ap_k` | No |
| `PURCHASE_RETURN` | `purchase_return_ap_d`, `purchase_return_inventory_k` | No |
| `STOCK_OPENING` | `stock_opening_inventory_d`, `stock_opening_opening_balance_k` | No |
| `STOCK_ADJUSTMENT_PLUS` | `stock_adjustment_plus_inventory_d`, `stock_adjustment_plus_gain_k` | No |
| `STOCK_ADJUSTMENT_MINUS` | `stock_adjustment_minus_loss_d`, `stock_adjustment_minus_inventory_k` | No |
| `STOCK_TRANSFER` | No default journal mapping | Future customization |
| `STOCK_OPNAME_GAIN` | `stock_opname_gain_inventory_d`, `stock_opname_gain_gain_k` | No |
| `STOCK_OPNAME_LOSS` | `stock_opname_loss_loss_d`, `stock_opname_loss_inventory_k` | No |
| `CASH_IN` | `cash_in_cash_d`, `cash_in_other_income_k` | Cash/Bank |
| `CASH_OUT` | `cash_out_expense_d`, `cash_out_cash_k` | Expense Account, Cash/Bank |
| `BANK_TRANSFER` | `bank_transfer_destination_bank_d`, `bank_transfer_source_bank_k` | Source Bank, Destination Bank |
| `JOURNAL_MANUAL` | No default mapping | Manual journal engine |
| `PETTY_CASH` | `petty_cash_fund_d`, `petty_cash_cash_k` | Cash/Bank |
| `EXPENSE` | `expense_expense_d`, `expense_cash_k` | Expense Account, Cash/Bank |
| `PREPAID_EXPENSE` | `prepaid_expense_asset_d`, `prepaid_expense_cash_k`, `prepaid_expense_amortization_d`, `prepaid_expense_asset_k` | Expense Account on amortization, optional customization |
| `PAYROLL` | `payroll_salary_expense_d`, `payroll_cash_k` | Cash/Bank |
| `PAYROLL_ACCRUAL` | `payroll_accrual_expense_d`, `payroll_accrual_payable_k` | No |
| `ASSET_PURCHASE` | `asset_purchase_asset_d`, `asset_purchase_cash_k` | Asset Account, Cash/Bank/AP |
| `ASSET_DEPRECIATION` | `asset_depreciation_expense_d`, `asset_depreciation_accumulated_k` | No |
| `ASSET_DISPOSAL` | `asset_disposal_accumulated_d`, `asset_disposal_asset_k` | No |
| `ASSET_REVALUATION` | `asset_revaluation_asset_d`, `asset_revaluation_reserve_k` | No |
| `CUSTOMER_RECEIVABLE_PAYMENT` | `receivable_payment_cash_d`, `receivable_payment_ar_k` | Cash/Bank |
| `CUSTOMER_RECEIVABLE_WRITE_OFF` | `receivable_writeoff_bad_debt_d`, `receivable_writeoff_ar_k` | No |
| `VENDOR_PAYMENT` | `vendor_payment_ap_d`, `vendor_payment_cash_k` | Cash/Bank |
| `VENDOR_PAYABLE_WRITE_OFF` | `vendor_writeoff_ap_d`, `vendor_writeoff_income_k` | No |
| `TAX_OUTPUT` | `tax_output_receivable_d`, `tax_output_vat_k` | Cash/Receivable |
| `TAX_INPUT` | `tax_input_vat_d`, `tax_input_payable_k` | Cash/AP |
| `VAT_PAYMENT` | `vat_payment_vat_d`, `vat_payment_cash_k` | Cash/Bank |
| `TAX_PAYMENT` | `tax_payment_payable_d`, `tax_payment_cash_k` | Cash/Bank |
| `MONTH_END_CLOSING` | `month_closing_revenue_d`, `month_closing_income_summary_k`, `month_closing_income_summary_d`, `month_closing_expense_k` | Revenue Accounts, Expense Accounts |
| `YEAR_END_CLOSING` | `year_closing_income_summary_d`, `year_closing_retained_earnings_k` | No |

## API Reference

All endpoints return the package response format from [`ApiResponse`](./src/Traits/ApiResponse.php):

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

### Permissions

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
| `Accounting.Journals.Create` | `POST journals` (manual journal, posted immediately) |
| `Accounting.Journals.Reverse` | `POST journals/{id}/reverse` |
| `Accounting.Reports.View` | `GET reports/*` |
| `Accounting.Periods.CloseYear` | `POST periods/{year}/close-year` |
| `Accounting.Periods.ReopenYear` | `POST periods/{year}/reopen-year` |

Create them with:

```bash
php artisan authentication:sync-permissions \
  Accounting.Categories.View Accounting.Categories.Create Accounting.Categories.Edit Accounting.Categories.Delete \
  Accounting.Accounts.View Accounting.Accounts.Create Accounting.Accounts.Edit Accounting.Accounts.Delete \
  Accounting.Services.View Accounting.Services.Create Accounting.Services.Edit Accounting.Services.Delete \
  Accounting.Journals.View Accounting.Journals.Create Accounting.Journals.Reverse \
  Accounting.Reports.View Accounting.Periods.CloseYear Accounting.Periods.ReopenYear
```

Apps without laravel-authentication define Gates, e.g. `Gate::define('Accounting.Journals.Reverse', fn ($user) => $user->isAccountant());`.

### Security

- Routes are authenticated and authorized by default. Relax via `route.middleware` / `route.authorize` only if your app guards the prefix itself.
- **Tenants.** A tenant named by the `{tenantId}` route segment or the `X-Tenant` header is only accepted when
  stancl/tenancy (`tenancy()` + `tenancy.tenant_model`) can resolve it **and** the authenticated user passes the
  `accounting-tenant-access` Gate for it. Unknown tenants return 404; denied tenants return 403; the request never
  falls back to the default database. The package cannot know how users relate to tenants, so you must define the gate:

  ```php
  Gate::define('accounting-tenant-access', fn ($user, $tenant) => $user->tenants()->whereKey($tenant->getKey())->exists());
  ```

  Without the gate, tenant-scoped requests are denied unless `tenancy.require_gate` is `false` (only do that when
  tenancy is already initialized and verified by your own middleware).
- **Ledger integrity.** Posted journals and their lines cannot be updated or deleted, and lines cannot be added to or moved into a posted journal (Eloquent model guards); corrections are made by reversal.
  The guards run on model events only: query-builder mass `update()`/`delete()` (e.g. `JournalEntry::query()->update(...)`, `DB::table(...)`) bypasses them, so do not write to the ledger tables that way.
  Journal lines reference accounts with `ON DELETE RESTRICT`. With a shared master database there is no cross-database FK,
  so only the current tenant's ledger is checked before an account is deleted.
- Money is computed with bcmath (`ext-bcmath` is required), never float, and returned in JSON as exact decimal strings (e.g. `"1234.50"`).

### Base route

Machine-readable spec: [`docs/openapi.json`](docs/openapi.json) (OpenAPI 3.1, generated by `composer openapi`; each operation lists its required permission in `x-permission`). Paths use the default prefix `api/accounting`; routes are absent at runtime when `accounting.route.enabled` is false. Tenant-aware variants are listed separately; the `X-Tenant` header alternative is not in the spec.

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
- `POST /api/accounting/periods/{year}/close-year`
- `POST /api/accounting/periods/{year}/reopen-year`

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

Classification uses `config('accounting.cash_flow')`: an account matches a category list when its category or any
ancestor category code is listed (`cash_categories` default `CASH_CASH_EQUIVALENT`, `current_asset_categories`
`CURRENT_ASSET`, `current_liability_categories` `CURRENT_LIABILITY`); `noncash_adjustment_accounts` lists account codes.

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

In this documentation baseline, account hierarchy is modeled only in `AccountCategory`, while `Account` is treated as a posting leaf with mandatory `category_id`.

## Notes for Integrators

- The package uses cache tags for accounts, categories, services, and journals. On stores without tag support (file, database) caching is skipped instead of failing.
- Domain errors extend `ESolution\LaravelAccounting\Exceptions\AccountingException` and render on API routes as
  `{"status", "message", "code", "errors": null, "data": null}`:

  | Exception | HTTP | `code` |
  |---|---|---|
  | `PeriodLockedException` (and deprecated `AccountingPeriodLockedException`) | 409 | `ACCOUNTING_PERIOD_LOCKED` |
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

## Testing

```bash
composer install
composer test
```

Tests run the real package migrations on SQLite through Orchestra Testbench.

## Upgrading

### To 3.0

Breaking change: every money amount in API and report JSON (account `balance.*`, general-ledger `opening_balance`,
trial balance, profit & loss, balance sheet and cash flow `balance` / `total_*` / `net_income` / `amount` / reconciliation
values) is now an exact decimal **string** at the money scale (`accounting.money.scale`, default 2), e.g. `"1234.50"`
instead of the JSON number `1234.5`. JSON numbers are IEEE doubles and silently lose cents above about 2^53 / 100.

- Frontends: parse amounts with a decimal library (e.g. `decimal.js`, `big.js`), not `parseFloat`/`Number`, when you do math on them; display them as-is.
- PHP callers: `AccountBalanceService::getBalances()` now returns the same strings as `getExactBalances()`; use bcmath or `Support\Money` for math.
- `Support\Money::toFloat()` was removed.
- Flush the application cache after upgrading (`php artisan cache:clear`): cached account balances from 2.x hold floats.

### To 2.0

Breaking changes:

1. **Routes require authentication and permissions.** Default middleware is now `['api', 'auth:api']` and each route
   checks a `can:Accounting.*` ability (see [Permissions](#permissions)). If you published `config/accounting.php`,
   update its `route` section and add `permissions`, `tenancy` and `money` (or re-publish). Grant the permissions to your roles.
2. **Tenant requests fail closed.** Define the `accounting-tenant-access` Gate (see [Security](#security)). Unknown tenants now return 404 instead of silently using the default database.
3. **Run the new migrations** (`php artisan migrate`):
   - `2026_12_25_000012_harden_acc_ledger_constraints`: account FKs on `acc_journal_entry_details` / `acc_monthly_balances` become `RESTRICT`; `posted_by` / `closed_by` become `string(36)` so integer user ids work on Postgres.
   - `2026_12_25_000013_create_acc_journal_sequences_table`: journal number counters. Existing numbers are picked up automatically the first time a month is used.
   - `2026_12_25_000014_create_acc_fiscal_year_closings_table`: year-end close records.
   - `2026_12_25_000015_change_acc_journal_entries_source_id_to_string`: `source_id` becomes `string(64)` so integer document ids (e.g. from laravel-inventory) work on Postgres.
4. `DELETE accounts/{id}` deactivates (does not delete) accounts with journal lines or monthly balances and returns `data.deleted = false`.
5. Posted journals/lines throw `JournalImmutableException` on update or delete (the old guard never fired).
6. `JournalService::journalByMapping()` throws `InvalidJournalLineException` / `UnbalancedJournalException` (both extend `AccountingException`, which extends `Exception`) for invalid input, including negative or non-numeric amounts, inactive/non-postable/missing accounts and all-zero journals; zero-amount lines are skipped. Signatures are unchanged. Reversal errors throw `JournalAlreadyReversedException` / `JournalNotReversibleException`; API responses use 409/422 with a stable `code` instead of 500.
7. Reversals are checked against the period of the reversal date (today), not the original journal's period.
8. Reports now use posted journal lines for open months; P&L is per period (not cumulative); the balance sheet adds `retained_earnings`, `current_year_earnings` and `total_liabilities_and_equity`, and `total_equity` includes earnings. `cash-flow` is now a real indirect-method statement with a different response shape (sections + `reconciliation`). Set `closing.retained_earnings_account` and review `cash_flow` classification if your chart of accounts differs from the seeded one.
9. Requires `ext-bcmath` and Laravel 12 or 13 (Laravel 11 dropped).

