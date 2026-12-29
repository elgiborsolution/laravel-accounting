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
- `AccountingSeeder` (= `php artisan accounting:coa:seed`) installs the Indonesian CoA template
  (`accounting.coa` industry/entity/tier), account roles, the ERP service catalog, role-based mapping lines and the tax codes
  (language from `ACCOUNTING_DEFAULT_LANGUAGE`, `id` or `en`). Insert-missing only; refuses a 4.x chart unless
  `allow_legacy` (upgrade those with `accounting:coa:migrate`). Reference: `docs/coa.md`.
- Env keys: `ACCOUNTING_DEFAULT_LANGUAGE`, `ACCOUNTING_MAX_PER_PAGE`, `ACCOUNTING_USE_SHARED_DATABASE`,
  `ACCOUNTING_MASTER_CONNECTION`, `ACCOUNTING_RETAINED_EARNINGS_ACCOUNT`, `ACCOUNTING_COA_INDUSTRY`,
  `ACCOUNTING_COA_ENTITY`, `ACCOUNTING_COA_TIER`, `ACCOUNTING_CLOSING_USE_INCOME_SUMMARY`, `ACCOUNTING_ROUTES_ENABLED`,
  `ACCOUNTING_ROUTES_AUTHORIZE`, `ACCOUNTING_TAX_ROUNDING`, `ACCOUNTING_TAX_PPN_KODE`. None is required. Shared (laravel-support): `ELGIBOR_RESPONSE_ENVELOPE`,
  `ELGIBOR_TENANT_USER_ATTRIBUTE`.
- Multi-tenant apps define the `elgibor.tenant-access` Gate (receives the tenant key string) or rely on the
  user's tenant attribute if they send `{tenantId}` / `X-Tenant` (see Invariants).

## Public API

Facade `ESolution\LaravelAccounting\Facades\Accounting` -> `Services\AccountingService` (container alias
`laravel-accounting`): `journal()`, `coa()`, `mapping()`, `closing()`, `report()`, `roles()`, `statements()`, `tax()`, `taxPosting()`, `taxReports()`,
`service(string|AccountingServiceCode $code): ?Service`, `catalog(): ServiceCatalog`.

| Class | Purpose / key methods |
|---|---|
| `Services\JournalService` | `journalByMapping(array $data)` (keys `service_code`, `items[] {mapping_key, amount, account_id?, description?}`, `trx_date?`, `source_type?`, `source_id?`, `reference_no?`, `description?`, `idempotency_key?`); `journalManual(array $data)` (`details[] {account_id|account_code, type D/K, amount}`, >= 2 lines; `post` default true, `idempotency_key?`); both take header `entity_id?`, `branch_id?` and line `project_id?`, `cost_center_id?`, `counterparty_type?`+`counterparty_id?`, `currency_code?`, `exchange_rate?`, `amount_foreign?`; `updateDraft($id, array)`, `deleteDraft($id)`, `post($id)` (drafts; a posted journal is returned unchanged); `reverse($journalId, string $reason, ReversalDate|string|null $date = null)` (`original`, `today`, `next_open_period`, `Y-m-d`; original becomes `reversed`); `nextJournalNo($date)` |
| `Services\ClosingService` | `closeMonth($year, $month, $userId = null)`, `softCloseMonth($year, $month, $userId = null)`, `reopenMonth($year, $month, $userId = null)` (soft or hard), `periodStatuses(int $fiscalYear)`, `closeThroughCurrentMonth($userId = null)`, `closeYear(int $fiscalYear, $userId = null): FiscalYearClosing`, `reopenYear(int $fiscalYear, $userId = null): ?JournalEntry`, `fiscalYearRange(int $fiscalYear): array` |
| `Services\StatementService` | SAK statements (rows + totals + checks, `current`/`comparative` columns): `financialPosition($asOf, $compareAsOf = null, $filters = [], $tier = null)`, `profitOrLoss($start, $end, $compareStart = null, $compareEnd = null, $filters = [], $tier = null)`, `changesInEquity(` same `)`, `cashFlow($start, $end, 'indirect'|'direct', ...)`, `trialBalance($start, $end, $filters = [])`, `generalLedger($accountId, $start, $end, $page, $perPage, $filters = [])`, `generalJournal($start, $end, $page, $perPage, $filters = [])`, `statementSet($tier)`. Filters `entity_id`, `branch_id`, `project_id`, `cost_center_id`; totals come from `acc_daily_balances` when the filters are tracked dimensions, else journal lines |
| `Services\AccountRoleService` | `resolve(string $role, array $context = [])` (context `product_id`, `counterparty_id`, `branch_id`, `entity_id`), `resolveOrFail()`, `assign($role, ?$accountId, $scopeType = '', $scopeId = '')`, `mappings()`, `requiredRoles()`, `missingRequired()`, `catalog()`; resolver contract `Contracts\AccountRoleResolver` (bind to replace) |
| `Support\Coa\CoaTemplate`, `CoaInstaller`, `AccountAttributes` | `CoaTemplate::make(['industry','entity','tier','locale'])` -> `accounts()`, `roles()`, `services()`; `CoaInstaller::install($template, $sync, $allowLegacy)` -> report; `AccountAttributes::rules()` / `apply(Account)` (validation run on every `Account` save) |
| `Services\ReportService` | 4.x reports, deprecated (kept, same shape): | `generalLedger($accountId, $startDate, $endDate)`, `trialBalance($year, $month)`, `profitLoss($year, $month, $startDate = null, $endDate = null)`, `balanceSheet($year, $month)`, `cashFlow($year, $month, $startDate = null, $endDate = null)` |
| `Services\AccountBalanceService` | `getBalances(array $accountIds, ?int $year = null, ?int $month = null, array $filters = []): Collection` / `getExactBalances(` same `)` (decimal strings) |
| `Services\DailyBalanceService` | `applyJournal(JournalEntry)` (called by the posting hook), `rebuild(?Carbon $from, ?Carbon $to, bool $allTenants = false)`, `totals(?array $accountIds, $from, $to, $filters, $excludeClosing)` (null = untracked filter) |
| `Support\AccountingTenancy`, `Support\Dimensions`, `Support\LedgerDatabaseGuards`, `Contracts\JournalApprovalGate` | Tenancy mode/key/scope; dimension config; MySQL/PG CHECK + triggers (`install()`, `installed()`); approval hook (`allows(JournalEntry): bool`, default allow-all) |
| `Services\JournalService` | `journalByMapping(array $data)` (keys `service_code`, `items[] {mapping_key, amount, account_id?, description?}`, `trx_date?`, `source_type?`, `source_id?`, `reference_no?`, `description?`, `idempotency_key?`; `items[].tax_lines[]` -> `acc_journal_tax_lines` on that item's line, validated by `Support\Tax\TaxLineData`, errors keyed `items.N.tax_lines.M.*`); `journalManual(array $data)` (`details[] {account_id|account_code, type D/K, amount}`, >= 2 lines); `reverse($journalId, string $reason, array $options = [])` (`tax_document` {type pembatalan|nota_retur, number, date}: tax lines mirrored in the reversal masa); `post($id)`; `nextJournalNo($date)` |
| `Services\ClosingService` | `closeMonth($year, $month, $userId = null)`, `reopenMonth($year, $month, $userId = null)`, `closeThroughCurrentMonth($userId = null)`, `closeYear(int $fiscalYear, $userId = null): FiscalYearClosing`, `reopenYear(int $fiscalYear, $userId = null): ?JournalEntry`, `fiscalYearRange(int $fiscalYear): array` |
| `Services\StatementService` | SAK statements (rows + totals + checks, `current`/`comparative` columns): `financialPosition($asOf, $compareAsOf = null, $filters = [], $tier = null)`, `profitOrLoss($start, $end, $compareStart = null, $compareEnd = null, $filters = [], $tier = null)`, `changesInEquity(` same `)`, `cashFlow($start, $end, 'indirect'|'direct', ...)`, `trialBalance($start, $end, $filters = [])`, `generalLedger($accountId, $start, $end, $page, $perPage, $filters = [])`, `generalJournal($start, $end, $page, $perPage, $filters = [])`, `statementSet($tier)`. Filters `entity_id`, `branch_id`, `project_id`, `cost_center_id` throw 422 when the column is missing |
| `Services\AccountRoleService` | `resolve(string $role, array $context = [])` (context `product_id`, `counterparty_id`, `branch_id`, `entity_id`), `resolveOrFail()`, `assign($role, ?$accountId, $scopeType = '', $scopeId = '')`, `mappings()`, `requiredRoles()`, `missingRequired()`, `catalog()`; resolver contract `Contracts\AccountRoleResolver` (bind to replace) |
| `Support\Coa\CoaTemplate`, `CoaInstaller`, `AccountAttributes` | `CoaTemplate::make(['industry','entity','tier','locale'])` -> `accounts()`, `roles()`, `services()`; `CoaInstaller::install($template, $sync, $allowLegacy)` -> report; `AccountAttributes::rules()` / `apply(Account)` (validation run on every `Account` save) |
| `Services\ReportService` | 4.x reports, deprecated (kept, same shape): | `generalLedger($accountId, $startDate, $endDate)`, `trialBalance($year, $month)`, `profitLoss($year, $month, $startDate = null, $endDate = null)`, `balanceSheet($year, $month)`, `cashFlow($year, $month, $startDate = null, $endDate = null)` |
| `Services\TaxService` (`tax()`) | Calculator, bcmath, whole-rupiah rounding (`accounting.tax.rounding`): `code($code, $date)`, `ppn($price, $code = 'PPN_UMUM', $date, $options)` (`ppnbm_rate`, `dpp_ratio`, `rate`, `kode_transaksi`), `withholding($code, $gross, $hasNpwp, $date, $options)` (`rate` needs `facility_code`), `pph21Monthly`, `pph21Daily`, `pph21Annual(array)`, `corporateIncomeTax($pkp, $turnover, $date, $apply31E)`, `pph25Installment`, `deferredTax`, `round`, `floorThousand` |
| `Services\TaxPostingService` (`taxPosting()`) | Templates through `journalByMapping()` (`TAX_*` services, role lines): `salesWithPpn`, `salesReturn`, `purchaseWithPpn`, `purchaseReturn`, `ppnNetting($masa)` (idempotent per masa), `vendorPaymentWithholding`, `customerPaymentWithholding`, `payroll`, `pph25Installment`, `currentIncomeTax` (idempotent per year), `deferredTax`, `attachDocument($taxLineId, $number, $date)` |
| `Services\TaxReportService` (`taxReports()`) | `ppnMasa($masa)`, `ppnSummary($masa)`, `pphMasa($masa, $direction)`, `bupotRegister($masa, $taxType)`, `fiscalReconciliation($year, $filters)`, `calendar($year)`; posted, non-reversed journals only |
| `Support\Tax\TaxIdentity` | NPWP/NIK/NITKU/faktur/masa/document-number validators and normalizers (15-digit NPWP -> `0` + 15) |
| `Services\AccountBalanceService` | `getBalances(array $accountIds, ?int $year = null, ?int $month = null): Collection` / `getExactBalances(` same `)` (decimal strings) |
| `Services\CoaService`, `MappingService`, `FiscalPeriodService` | `CoaService`: `createAccount(array $data)`, `getTree()`, `activateAccount($id)`, `deactivateAccount($id)`; `MappingService`: `findByKey(string $key)`, `getByService($serviceId)`; `FiscalPeriodService`: `ensureForDate($date)`, `ensureThroughCurrentMonth(?Carbon $fromDate = null)`, `ensureForJournalDate($date)` |
| `Support\Money` | bcmath helpers: `of`, `round`, `add`, `sub`, `cmp`, `isZero`, `sum`, `applyMovement` |
| `Enums\AccountingServiceCode` | Seeded service codes (`SALES_CASH`, `PURCHASE_CREDIT`, `PURCHASE_CREDIT_VAT`, `STOCK_TRANSFER`, ...; `MONTH_END_CLOSING` deprecated, not seeded) |
| `Enums\AccountType`, `Enums\CashFlowTag` | Account class (`element()`, `normalBalance()`, `isProfitOrLoss()`); cash-flow tag (`defaultActivity()`, `isNonCashAdjustment()`, `directLine()`) |
| `Exceptions\AccountingException` | Base of `TenantRequiredException` (403), `StructureLockedException` (409), `InvalidHierarchyException` (422), `PeriodStateException` (409), `JournalNotDraftException` (409), `JournalApprovalPendingException` (409), `PeriodLockedException`, `JournalAlreadyReversedException`, `JournalNotReversibleException`, `DuplicateJournalException`, `JournalImmutableException`, `UnbalancedJournalException`, `InvalidJournalLineException`, `FiscalYearClosedException`, `FiscalYearNotClosableException`, `AccountingConfigurationException` |

Models (`Models\`): `Account`, `AccountCategory`, `AccountRole`, `Service`, `ServiceAccount`, `JournalEntry`,
`JournalEntryDetail`, `FiscalPeriod`, `MonthlyBalance`, `FiscalYearClosing`, `ReportMapping`, `AuditLog` (append-only).
| `Exceptions\AccountingException` | Base of `PeriodLockedException`, `JournalAlreadyReversedException`, `JournalNotReversibleException`, `DuplicateJournalException`, `JournalImmutableException`, `UnbalancedJournalException`, `InvalidJournalLineException`, `FiscalYearClosedException`, `FiscalYearNotClosableException`, `AccountingConfigurationException`, `TaxCodeNotFoundException` (422 `TAX_CODE_NOT_EFFECTIVE`), `TaxCodeInUseException` (409 `TAX_CODE_IN_USE`) |

Models (`Models\`): `Account`, `AccountCategory`, `AccountRole`, `Service`, `ServiceAccount`, `JournalEntry`,
`JournalEntryDetail`, `FiscalPeriod`, `MonthlyBalance`, `FiscalYearClosing`, `ReportMapping`, `TaxCode` (master connection,
`effective($code, $date)`, `isUsed()`), `JournalTaxLine` (transaction connection).

Commands: `php artisan accounting:close-year {year} [--reopen] [--user=] [--tenant=]`, `php artisan accounting:install [--force]`,
`php artisan accounting:coa:seed [--industry= --entity= --tier= --locale= --sync --allow-legacy --tenant=]`,
`php artisan accounting:coa:migrate --map=file.csv [--industry= --entity= --tier= --dry-run --tenant=]`,
`php artisan accounting:close-month {year} {month} [--soft] [--reopen] [--user=] [--tenant=]`,
`php artisan accounting:rebuild-balances [--from= --to= --tenant=]`.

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
| POST | `journals` | `Accounting.Journals.Create` | Manual journal (posted unless `post: false`; idempotent with `idempotency_key` / `Idempotency-Key`, 200 on repeat) |
| POST | `journals/mapped` | `Accounting.Journals.Create` | `journalByMapping()` over HTTP |
| PUT/PATCH, DELETE | `journals/{id}` | `Accounting.Journals.Edit` / `Accounting.Journals.Delete` | Edit / delete a draft (409 when posted) |
| POST | `journals/{id}/post` | `Accounting.Journals.Post` | Post a draft |
| POST | `journals/{id}/reverse` | `Accounting.Journals.Reverse` | Reverse a posted journal (`reason`, `date?`) |
| GET | `periods?fiscal_year=` | `Accounting.Periods.View` | Month statuses (open / soft_closed / closed) |
| POST | `periods/{year}/{month}/close`, `.../reopen` | `Accounting.Periods.Close` / `Accounting.Periods.Reopen` | Hard close (`mode=soft` for soft close) / reopen |
| GET | `audit-logs` | `Accounting.AuditLogs.View` | Audit trail (`auditable_type`, `auditable_id`, `event`) |
| GET | `reports/{general-ledger,trial-balance,profit-loss,balance-sheet,cash-flow}` | `Accounting.Reports.View` | 4.x reports (deprecated) |
| GET | `statements`, `statements/{financial-position,profit-or-loss,changes-in-equity,cash-flow,trial-balance,general-ledger,general-journal}` | `Accounting.Reports.View` (+ `Accounting.Reports.Export` for `format=csv`) | SAK statements |
| GET | `account-roles` | `Accounting.Roles.View` | Roles with mappings + `missing_required` |
| PUT | `account-roles/{role}` | `Accounting.Roles.Edit` | Map a role (`account_id`, optional `scope_type` + `scope_id`) |
| POST | `periods/{year}/close-year` | `Accounting.Periods.CloseYear` | Year-end close |
| POST | `periods/{year}/reopen-year` | `Accounting.Periods.ReopenYear` | Reverse year-end close |
| GET | `tax-codes`, `tax-codes/{id}` | `Accounting.TaxCodes.View` | List (`tax_type`, `code`, `date` filters) / show (`is_used`) |
| POST | `tax-codes` | `Accounting.TaxCodes.Create` | New code, or new version of a code (later `effective_from`; closes the previous one) |
| PUT/PATCH | `tax-codes/{id}` | `Accounting.TaxCodes.Edit` | Update a code without tax lines (409 otherwise) |
| GET | `tax/reports/{ppn-masa,pph-masa,bupot,fiscal-reconciliation,calendar}` | `Accounting.TaxReports.View` (+ `Accounting.TaxReports.Export` for `format=csv`) | Tax reports |

## Config (`config/accounting.php`)

- `table_prefix`: prefix of all tables (`acc_`).
- `default_language`: seed data language (`id`, `en`).
- `max_per_page`: cap for `per_page` on `GET journals`.
- `master_data`: `use_shared_database` + `connection` for master tables (accounts, categories, services).
- `journal`: `auto_post` for `journalByMapping`, `number_format` (`JV/{YEAR}/{MONTH}/{SEQ}`).
- `fiscal`: `start_month`.
- `closing`: `retained_earnings_account` (equity account code, pure 4.x charts only; null = 4.x seed `3101`),
  `use_income_summary` (close through the `ikhtisar_laba_rugi` role).
- `coa`: default template `industry`, `entity`, `tier`; `roles.extra`: app roles; `statements.max_per_page`.
- `tax`: `rounding` (`half_up` default, `half_down`, `down`, `up`), `ppn_umum_kode_transaksi` (`04` default or `01`).
- Removed in 5.0: `cash_flow` (the cash flow reads account `cash_flow_tag` / `cash_flow_activity`).
- `routes`: `enabled`, `prefix` (required while enabled), `middleware`, `authorize` (adds the `can:` middleware).
- `permissions`: route ability names, nested `resource => [action => ability]`.
- `money`: `scale` for bcmath math (2, matches `decimal(18,2)` columns).
- `removed_env`: names of removed env vars still set (read by `LegacyConfig`; do not edit).
- Removed in 4.0: `route`, `tenancy` (customized values throw `LegacyConfigException`, see UPGRADE.md). Tenancy and the
  envelope switch live in `config/elgibor.php` (laravel-support).

## Permissions

`Accounting.Categories.{View,Create,Edit,Delete}`, `Accounting.Accounts.{View,Create,Edit,Delete}`,
`Accounting.Services.{View,Create,Edit,Delete}`, `Accounting.Journals.{View,Create,Edit,Delete,Post,Reverse}`,
`Accounting.Reports.{View,Export}`, `Accounting.Roles.{View,Edit}`,
`Accounting.Periods.{View,Close,Reopen,PostSoftClosed,CloseYear,ReopenYear}` (`PostSoftClosed` is not a route: posting
into a soft-closed month), `Accounting.AuditLogs.View`. Renamable in
`Accounting.Services.{View,Create,Edit,Delete}`, `Accounting.Journals.{View,Create,Reverse}`,
`Accounting.Reports.{View,Export}`, `Accounting.Roles.{View,Edit}`, `Accounting.Periods.{CloseYear,ReopenYear}`,
`Accounting.TaxCodes.{View,Create,Edit}`, `Accounting.TaxReports.{View,Export}`. Renamable in
`accounting.permissions`; a missing/empty name denies the route (fail closed).

## Events

`ESolution\LaravelAccounting\Events\{JournalPosted, JournalReversed, PeriodClosed, PeriodReopened, YearClosed,
YearReopened}`, all `ShouldDispatchAfterCommit` (never fired on rollback), each with `tenantId`. No webhooks.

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
  account; only a line still on the role default (or empty) takes a scoped role override (entity/branch/counterparty/product)
  for the payload. Renaming these signatures, columns or semantics breaks inventory.
- Account classification is explicit (`account_type`, `normal_balance`, `current_class`, `cash_flow_tag`, ...), never
  derived from the code's first digit or the category name; `AccountAttributes::apply()` validates every save.
  User-visible names are Indonesian SAK terms by default (lang/id, lang/en); no "Hutang", "Kewajiban", "Harga Pokok",
  "Laba Ditahan", "Aktiva" (tests enforce it). Code and other packages reference accounts by role key, not code.
- Approval: only the `Contracts\JournalApprovalGate` hook (no laravel-approval-flow bridge here).
- Column tenancy (`tenancy.mode = column`): every package model uses `BelongsToTenant` (global scope + stamping from
  `TenantResolver`); raw query-builder reads must call `AccountingTenancy::scope()`; no tenant = `TenantRequiredException`,
  never all tenants. New tables get `tenant_id` and per-tenant unique keys.
- Every ledger write goes through `JournalService` / the models: posting updates `acc_daily_balances` in the same
  transaction (`JournalEntry` updated hook); raw SQL writes need `accounting:rebuild-balances`. Ledger statuses are
  `JournalStatus::ledgerValues()` (posted + reversed). Use half-open date ranges (`Support\DateRange`), never date
  functions on `trx_date` (SQLite stores dates with a time part).
- A migration that adds columns to `journal_entries` / `journal_entry_details` must reinstall the MySQL triggers
  (`app(LedgerDatabaseGuards::class)->install()`): they list the guarded columns.
- Structural fields of accounts with postings (`Account::STRUCTURAL_FIELDS`) and category `type`/`parent_id` are
  locked; only `accounting:coa:migrate` bypasses it (`Account::withoutStructureLock()`, audited).
- Master data, roles, periods and year closings are `Audited` (`acc_audit_logs`, append-only).
- Domain events and cache flushes run after commit.
- Tax: posted journals' tax lines are immutable like their details, except `document_number` / `document_date` may be
  filled once while null (`JournalTaxLine::FILL_ONCE`, `attachDocument()`): faktur/bupot numbers arrive after posting.
  A `TaxCode` with tax lines is never edited; versions are new rows (`code` + `effective_from` unique). Resolve codes
  with `TaxCode::effective($code, $date)` (whereDate). Faktur/bupot numbers are stored, never generated. Tax reports
  include reversals (mirrored lines in the reversal masa; a filed masa is never restated). Kode 07/08 input is never credited. Tax amounts round to whole rupiah, PKP floors to thousands.
- No approval-flow integration in this package.
- Idempotency: the key is stored with `idempotency_hash` (sha256 of the normalised input minus the key); same key +
  same payload = replay, different payload = `IdempotencyKeyReusedException` (409). Add new input fields freely:
  they are part of the hash.
- `JournalService::RESERVED_SOURCE_TYPES` are set by the package only (closing journals: `ClosingService` alone);
  closing journals are not reversible except by `reopenYear()`.
- Journal status: created `draft`, then `posted`, then `reversed` (model hooks + triggers). `acc_audit_logs` is
  append-only (model + triggers).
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
- CI (`.github/workflows/ci.yml`): PHP 8.3/8.4 x Laravel 12/13 x SQLite / MySQL 8.4 / PostgreSQL 16 (`ACCOUNTING_TEST_DB`,
  `DB_*`; the same env runs the suite locally against a server); OpenAPI, PHPStan, README and money lint in the 8.4/13 cell.
- Breaking changes need an `UPGRADE.md` section.
- CHANGELOG.md (Keep a Changelog) entry per change; SemVer, tags without prefix (`3.1.0`). Breaking change -> major.
