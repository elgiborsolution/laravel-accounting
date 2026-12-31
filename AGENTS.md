# elgibor-solution/laravel-accounting

Double-entry accounting engine for Laravel: chart of accounts, service-mapped and manual journals,
reversals, month/year closing and financial reports, with a guarded JSON API.

## Install

```bash
composer require elgibor-solution/laravel-accounting     # PHP ^8.3, ext-bcmath, Laravel ^12|^13, laravel-support ^1.1
php artisan accounting:install                           # idempotent: config, migrate, seed template + tax codes, permissions, doctor
php artisan accounting:doctor                            # exit 1 = errors to fix; --json, --tenant=, --deep
```

- `accounting:install [--industry= --entity= --tier= --tenancy=connection|column --locale= --tenant= --tenants --skip-backfill --central --no-migrate --force]`;
  interactive unless options / `--no-interaction` (then config). Column mode seeds only with `--tenant=`; stancl
  (5.1.2): `tenants:migrate` with `--tenants` / `--tenant=` (that tenant) or confirmation (`--no-interaction` alone
  prints it; failure = exit 1), central `migrate` only with `--central`, doctor only with `--tenant=`;
  `--no-migrate` skips all migrations. A 4.x chart is left alone (tax codes and `TAX_*` services still seeded via `CoaInstaller::installServices($template, 'TAX_')`;
  map their roles with `accounting:coa:migrate`); returns the doctor's code. `--chart=none` (5.2; default `template`):
  no template accounts/categories, only tax codes + every template service via `installServices($template, '')`
  (lines carry role keys, no account); doctor `roles_required` is a warning (variant `empty_chart`) while the chart is empty.
- Bring your own chart (5.2, `docs/coa.md`): `accounting:coa:import {csv|LegacyChartSource class} [--update --dry-run
  --suggest-names --rename-legacy-terms --tenant=]` (`Services\ChartImportService`: fail-closed full report, upsert by
  code, posted accounts keep structural fields = `locked`, legacy-term warnings via `Support\Coa\LegacyTerms`);
  `accounting:roles:template [--output=]`; `accounting:roles:map {csv} [--dry-run --tenant=]` (role_key, account_code,
  entity|branch; all-or-nothing through `AccountRoleService::assign()`).
- Migrations are **auto-loaded** (`loadMigrationsFrom`, console only) unless `accounting.migrations.autoload=false`
  (database per tenant); publishing them is optional (`--tag=accounting-migrations`).
- `AccountingSeeder` (= `accounting:coa:seed`) installs the CoA template (`accounting.coa` industry/entity/tier), roles,
  the service catalog, role-based mapping lines and the tax codes. Insert-missing only; refuses a 4.x chart unless
  `allow_legacy` (upgrade those with `accounting:coa:migrate`). Reference: `docs/coa.md`.
- Env keys (none required): `ACCOUNTING_DEFAULT_LANGUAGE`, `ACCOUNTING_LOCALE`, `ACCOUNTING_MAX_PER_PAGE`,
  `ACCOUNTING_USE_SHARED_DATABASE`, `ACCOUNTING_MASTER_CONNECTION`, `ACCOUNTING_TENANCY_MODE`,
  `ACCOUNTING_BASE_CURRENCY`, `ACCOUNTING_DATABASE_GUARDS`, `ACCOUNTING_RETAINED_EARNINGS_ACCOUNT`,
  `ACCOUNTING_COA_INDUSTRY`, `ACCOUNTING_COA_ENTITY`, `ACCOUNTING_COA_TIER`, `ACCOUNTING_CLOSING_USE_INCOME_SUMMARY`,
  `ACCOUNTING_TAX_ROUNDING`, `ACCOUNTING_TAX_PPN_KODE`, `ACCOUNTING_OPENING_BALANCE_DIFFERENCE_ROLE`,
  `ACCOUNTING_STATEMENTS_MAX_PER_PAGE`, `ACCOUNTING_ROUTES_ENABLED`, `ACCOUNTING_ROUTES_AUTHORIZE`, `ACCOUNTING_TAXPAYER_NAME`,
  `ACCOUNTING_TAXPAYER_NPWP`, `ACCOUNTING_TAXPAYER_NITKU`, `ACCOUNTING_EXPORT_XLSX_MAX_ROWS`, `ACCOUNTING_EXPORT_PDF_MAX_ROWS`, `ACCOUNTING_MIGRATIONS_AUTOLOAD`. Shared
  (laravel-support): `ELGIBOR_RESPONSE_ENVELOPE`, `ELGIBOR_TENANT_USER_ATTRIBUTE`.
- Multi-tenant apps define the `elgibor.tenant-access` Gate (receives the tenant key string) or rely on the user's
  tenant attribute if they send `{tenantId}` / `X-Tenant` (see Invariants).

## Rules for coding agents

- **Post through the services, never raw inserts.** Ledger rows (`acc_journal_entries`, `acc_journal_entry_details`,
  `acc_daily_balances`, `acc_journal_tax_lines`) are written only by `JournalService` / `TaxPostingService` / the
  models. No `DB::table(...)->insert/update/delete`, no query-builder mass updates on ledger tables (they bypass the
  immutability guards and the daily balances).
- **Prefer templates over manual journals.** Business events go through `journalByMapping()` with a seeded service
  (or `Accounting::taxPosting()` for tax); add an app service (`POST services` / `ServiceCatalog`) rather than building
  `journalManual()` lines in app code. Opening balances: `accounting:opening-balance`; history: `accounting:import-legacy`.
- **Use roles, not account codes.** Resolve accounts with `Accounting::roles()->resolveOrFail('kas')`; never hard-code
  `110101` or derive anything from a code's first digit. Mapping lines reference roles.
- **Always pass an `idempotency_key`** that is stable per business event (`invoice:<id>`, `bca:<trx id>`).
- **Corrections are reversals** (`reverse()`), never edits of posted journals.
- **Money is a decimal string** through `Support\Money` (bcmath), never float.
- **Tenancy:** never read `X-Tenant` / `{tenantId}` yourself; jobs use `TenantResolver::runAs()`, commands `--tenant=`.
- **Run `php artisan accounting:doctor`** after changing roles, mappings, config or migrations, and before claiming an
  integration works. In tests use `Accounting::fake()` (no database) or `Testing\InteractsWithLedger`.
- Do not add `source_type` values from `JournalService::RESERVED_SOURCE_TYPES` in app code (`journalManual()` and
  `journalByMapping()` refuse them; `journalManualForPackage()` is internal to the package's opening-balance and
  legacy-import services).

## Public API

Facade `ESolution\LaravelAccounting\Facades\Accounting` -> `Services\AccountingService` (container alias
`laravel-accounting`): `journal()`, `coa()`, `mapping()`, `closing()`, `report()`, `roles()`, `statements()`, `tax()`,
`taxPosting()`, `taxReports()`, `fixedAssets()`, `service(string|AccountingServiceCode $code): ?Service`, `catalog(): ServiceCatalog`;
`Accounting::fake(array $template = []): Testing\AccountingFake` (see Testing in apps).

| Class | Purpose / key methods |
|---|---|
| `Services\JournalService` | `journalByMapping(array $data)` (keys `service_code`, `items[] {mapping_key, amount, account_id?, description?, tax_lines?}`, `trx_date?`, `source_type?`, `source_id?`, `reference_no?`, `description?`, `idempotency_key?`; `items[].tax_lines[]` -> `acc_journal_tax_lines` on that item's line, validated by `Support\Tax\TaxLineData`, errors keyed `items.N.tax_lines.M.*`); `journalManual(array $data)` (`details[] {account_id|account_code, type D/K, amount}`, >= 2 lines; `post` default true, `idempotency_key?`); both take header `entity_id?`, `branch_id?` and line `project_id?`, `cost_center_id?`, `counterparty_type?`+`counterparty_id?`, `currency_code?`, `exchange_rate?`, `amount_foreign?`; `updateDraft($id, array)`, `deleteDraft($id)`, `post($id)` (a posted journal is returned unchanged); `reverse($journalId, string $reason, ReversalDate\|string\|null $date = null, array $options = [])` (`original`, `today`, `next_open_period`, `Y-m-d`; `tax_document` {type pembatalan\|nota_retur, number, date} mirrors tax lines in the reversal masa; original becomes `reversed`); `nextJournalNo($date)` |
| `Services\ClosingService` | `closeMonth($year, $month, $userId = null)`, `softCloseMonth(...)`, `reopenMonth($year, $month, $userId = null)` (soft or hard), 5.2 `reopenMonthWithReason($year, $month, $userId = null, ?string $reason = null)` (both write `acc_period_reopen_histories`; skipped with a warning when that table is missing), `reopenHistory(?int $year, ?int $month)`, `periodStatuses(int $fiscalYear)`, `closeThroughCurrentMonth($userId = null)`, `closeYear(int $fiscalYear, $userId = null): FiscalYearClosing`, `reopenYear(int $fiscalYear, $userId = null): ?JournalEntry` (one closing journal per entity/branch; `closingJournals(int $fiscalYear)`), `fiscalYearRange(int $fiscalYear): array` |
| `Services\ClosingRunService` (5.2, docs/closing-runs.md) | Month close across tenants: `create(string $period, ?array $tenants = null, ['close_year', 'cutoff_date', 'requested_by'])` (409 `ClosingRunConflictException` when the period has a pending/running run), `start($run, bool $sync = false)` (one `Jobs\CloseTenantMonthJob` per tenant via `Contracts\TenantRunner`), `retryFailed($run, ?array $tenants, bool $sync)`, `cancel($run)`, `process($itemId)` (job body, claims the item), `latest($period)`, `counts($run)`; models `ClosingRun` / `ClosingRunItem` on the central connection (`ClosingRun::connectionName()`) |
| `Accounting::actingAs($userKey, Closure)` (5.3) | Acting user for queued/system jobs: `posted_by`, subledger `created_by`/`closed_by`, audit `user_id` (`Support\ActingUser::key()`, else `auth()->id()`); also `ClosingService` close/reopen `$userId = null` and closing-run `requested_by` (`ActingUser::override()`, else null as before); max 36 chars (`InvalidArgumentException`); nested calls restore the outer key |
| `Contracts\JournalGuard` (5.2) | `check(string $action, JournalEntry $journal, array $context = [])` for `post`, `reverse`, `update_draft`, `delete_draft`, consulted inside the transaction, register with `$app->tag([...], JournalGuard::TAG)`, throw `JournalGuardException` (409) to refuse |
| `Services\StatementService` | SAK statements (rows + totals + checks, `current`/`comparative` columns): `financialPosition($asOf, $compareAsOf = null, $filters = [], $tier = null)`, `profitOrLoss($start, $end, $compareStart = null, $compareEnd = null, $filters = [], $tier = null)`, `changesInEquity(` same `)`, `cashFlow($start, $end, 'indirect'\|'direct', ...)`, `trialBalance($start, $end, $filters = [])`, `generalLedger($accountId, $start, $end, $page, $perPage, $filters = [])`, `generalJournal($start, $end, $page, $perPage, $filters = [])`, 5.4 `categoryTree($start, $end, $filters = [], $includeZero = false)` (account-category tree: `sections[]` aset/liabilitas/ekuitas/pendapatan/beban -> categories -> accounts with rolled-up `total`; balance sheet as of `$end` + unclosed earnings, P&L movements in range without closing journals; totals equal the statements), `statementSet($tier)`. Filters `entity_id`, `branch_id`, `project_id`, `cost_center_id` (422 when the column is missing); totals from `acc_daily_balances` when the filters are tracked dimensions, else journal lines |
| `Services\AccountRoleService` | `resolve(string $role, array $context = [])` (context `product_id`, `counterparty_id`, `branch_id`, `entity_id`), `resolveOrFail()`, `assign($role, ?$accountId, $scopeType = '', $scopeId = '')`, `mappings()`, `requiredRoles()`, `missingRequired()`, `catalog()`; resolver contract `Contracts\AccountRoleResolver` (bind to replace) |
| `Services\TaxService` (`tax()`) | Calculator, bcmath, whole-rupiah rounding (`accounting.tax.rounding`): `code($code, $date)`, `ppn($price, $code = 'PPN_UMUM', $date, $options)` (`ppnbm_rate`, `dpp_ratio`, `rate`, `kode_transaksi`), `withholding($code, $gross, $hasNpwp, $date, $options)` (`rate` needs `facility_code`), `pph21Monthly`, `pph21Daily`, `pph21Annual(array)`, `corporateIncomeTax($pkp, $turnover, $date, $apply31E)`, `pph25Installment`, `deferredTax`, `round`, `floorThousand` |
| `Services\TaxPostingService` (`taxPosting()`) | Templates through `journalByMapping()` (`TAX_*` services, role lines): `salesWithPpn`, `salesReturn`, `purchaseWithPpn`, `purchaseReturn`, `ppnNetting($masa)` (idempotent per masa), `vendorPaymentWithholding`, `customerPaymentWithholding`, `payroll`, `pph25Installment`, `currentIncomeTax` (idempotent per year), `deferredTax`, `attachDocument($taxLineId, $number, $date)` |
| `Services\TaxReportService` (`taxReports()`) | `ppnMasa($masa)`, `ppnSummary($masa)`, `pphMasa($masa, $direction)`, `bupotRegister($masa, $taxType)`, `fiscalReconciliation($year, $filters)`, `calendar($year)` |
| `Services\FixedAssetService` (`fixedAssets()`, 5.1) | `saveCategory(array, ?FixedAssetCategory)`, `deleteCategory()`, `saveAsset(array, ?FixedAsset)` (financial fields locked after the first posting), `deleteAsset()`, `commercialSchedule(FixedAsset)`, `fiscalSchedule(FixedAsset)` (PMK 72/2023, `Enums\FiscalGroup`), `card(FixedAsset)`, `depreciate(string $period, ['entity_id','branch_id','dry_run'])` (one journal per entity x branch, idempotent per asset x period, `PeriodLockedException` on a closed month), `dispose(FixedAsset, ['disposed_at','type' sale\|write_off,'proceeds','proceeds_account_id'])`, `register($asOf, $filters)` (commercial vs fiscal book value), `annualDifferences(int $year)`; calculator `Support\FixedAssets\DepreciationCalculator::schedule()` (docs/fixed-assets.md) |
| `Services\CoretaxExportService` (container, 5.1) | `export($form, $masa, $options)` (`efaktur`, `bppu`, `bp21`, `bpmp`; options `entity_id`, `branch_id`, `include_numbered`, `part`) -> `{xml, form, masa, filename, records, skipped, parts}`; ValidationException keyed `lines.<tax line id>` listing every problem; skips numbered (already issued) and cancelled lines; whole rupiah or error. Extra data via `Contracts\TaxExportDataProvider` (`taxpayer($entityId)`, `lineDetails($line, $form)`; default `Support\Exports\ConfigTaxExportDataProvider` = `accounting.exports`). Spec + DJP sources: `docs/coretax.md` |
| `Support\Exports\DocumentExporter` (5.1) | XLSX (phpoffice/phpspreadsheet) / PDF (dompdf/dompdf) of a statement or tax report, `?format=xlsx\|pdf`; `idr($amount)` Indonesian notation; optional libraries (501 `ExportUnavailableException`); row caps `exports.{xlsx,pdf}_max_rows` (422). `docs/exports.md` |
| `Services\OpeningBalanceService` | `linesFromCsv($path)`; `import(array $lines, string $date, array $options)` (`entity_id`, `branch_id`, `replace`, `dry_run`) -> `{status: created\|replaced\|unchanged\|dry_run, journal, total_debit, total_credit, difference, lines}`; errors keyed `lines.{n}`; `OpeningBalanceConflictException` (409) |
| `Services\LegacyImportService`, `Contracts\LegacyJournalSource` | `loadMap($csv)`, `import(LegacyJournalSource, $map, $from, $to, $dryRun)` -> `{imported, existing, unbalanced, unmapped, failed, verification}`; sources `Support\Legacy\CsvLegacyJournalSource`, `QueryLegacyJournalSource` (config `legacy_sources`) |
| `Services\Subledger\OpenItemService` (`openItems()`) | AR/AP open items (5.1, docs/subledger.md): `describe($journalId, ['due_date', 'document_ref'])`, `update($itemId, ...)`, `allocate($debitItemId, $creditItemId, $amount = null)`, `release($allocationId, $date = null)`, `backfill($from, $to, $dryRun)`, `accounts()`, `syncJournal(JournalEntry)` (posting hook) |
| `Services\Subledger\SubledgerReportService` (`subledger()`) | `aging('receivable'\|'payable', $asOf, $filters, $buckets = null, $detail = false)`, `statementOfAccount($kind, $counterpartyId, $from, $to, $filters)`, `items($kind, $filters)`, `controlDifferences()` |
| `Services\Subledger\BankReconciliationService` (`bankReconciliation()`) | Bank reconciliation (5.1, docs/bank-reconciliation.md): `create(array)`, `importFile($id, $path, $profile)`, `importLines($id, array)`, `autoMatch($id)`, `match($id, $statementLineIds, $detailIds)`, `unmatch($id, $matchId)`, `adjust($id, $lineId, $type, $options)`, `report($id)`, `close($id)`, 5.3 `reopen($id, ?string $reason, $userId = null)` (reason required; latest closed session only, period end not in a closed month; 409 `ACCOUNTING_BANK_RECONCILIATION_{NOT_CLOSED,NOT_LATEST,PERIOD_CLOSED}`; while reopened, `create()` of a later session of the account is 409 `..._EARLIER_REOPENED`; create/reopen lock the account's session rows; history `acc_bank_reconciliation_reopen_histories`, event `BankReconciliationReopened`), `reopenHistory($id)`, 5.4 `updateLine($id, $lineId, array)` (date/description/amount/reference; hash recomputed), `deleteLine($id, $lineId)`, `updateStatementBalance($id, array)` (open sessions only; unmatched, unadjusted lines only; 409 `ACCOUNTING_BANK_RECONCILIATION_CLOSED`, `ACCOUNTING_BANK_STATEMENT_LINE_{MATCHED,ADJUSTED}` via `BankStatementLineException`; zero amount 422; audited), `bookLines(...)`, `accounts()` (5.3: `Contracts\ReconcilableAccountPolicy::accountIds()`, default `Support\Subledger\DefaultReconcilableAccountPolicy`); parser `Support\Subledger\BankStatementParser` |
| `Services\BudgetService` (`budgets()`, 5.1) | `create(array)` (`fiscal_year`, `name`, `entity_id?`, `branch_id?`, `notes?`, `lines?`), `update($id, array)`, `replaceLines($id, array)` (line: `account_id`\|`account_code`, `project_id?`, `cost_center_id?`, `amounts` [12] or `annual` + `spread` even\|pattern + `pattern` [12]), `approve($id, $userId)`, `lock($id)`, `delete($id)` (drafts only, else `BudgetNotEditableException` 409), `copyFromBudget($id, array)`, `copyFromActuals($year, array)` (`adjust_percent`), `importCsv($id, $path)`, `exportRows($id)`, `report($id, $period = 12, $includeBalanceSheet = false)` (Laporan Anggaran vs Realisasi) |
| `Services\ExchangeRateService` (`exchangeRates()`, 5.1) | `rateFor($currency, $date, $source)` (nearest earlier rate of that source within `fx.max_rate_age_days`; base = 1; `ExchangeRateNotFoundException` 422), `find()`, `convert($foreign, $currency, $date, $source)`, `taxBase($foreign, $currency, $date)` (kurs pajak `kmk_pajak`, whole rupiah); sources `Enums\ExchangeRateSource` |
| `Services\FxRevaluationService` (`fx()`, 5.1) | `revalue('YYYY-MM', ['entity_id'?, 'branch_id'?, 'source'?, 'dry_run'?, 'redo'?])` -> per entity x branch `{status posted\|unchanged\|nothing\|dry_run, period, entity_id, branch_id, source, rate_date, net, lines, residuals, journal, reversal}` (`FxRevaluationOutdatedException` 409 without redo, `PeriodLockedException` 409 on a closed month or closed next month); `settlementLines([...])` -> `{difference, lines}` for journalManual; `isMonetary(Account)`; constants `ROLE_UNREALISED`, `ROLE_REALISED`, `SOURCE_TYPE`, `REVERSAL_SOURCE_TYPE` |
| `Services\ConsolidatedStatementService` (container, 5.2) | Combined cross-tenant statements, labelled "Gabungan" (no eliminations, not PSAK 110; docs/consolidated-reports.md): `financialPosition(array $tenants, $asOf, $compareAsOf = null, $filters = [], $options = [])`, `profitOrLoss($tenants, $start, $end, $compareStart = null, $compareEnd = null, $filters, $options)`, `trialBalance($tenants, $start, $end, $filters, $options)` (options `group_by` code\|role, `tier`, `cache`) -> statement shape + `basis`, `eliminations` false, `tenants[] {tenant, status succeeded\|failed, error?}`, `complete`, row `tenants.<key>`, `tenant_totals`; `forEachTenant($tenants, Closure, ?$cacheKey)` -> `{results, tenants, complete}` (failures recorded, never thrown); `forget(?$tenant)`. No authorization inside: routes use `Contracts\ConsolidationScope` |
| `Services\ProfitLossSummaryService` (container, 5.2) | `summary($tenants, $start, $end, $filters, $options)` (KPI per tenant from Laporan Laba Rugi totals: `pendapatan`, `beban_pokok`, `laba_kotor`, `beban_usaha`, `laba_usaha`, `laba_bersih`, margins %, `previous` (MoM) / `last_year` (YoY) + `mom` / `yoy` deltas, `total`), `detail($tenant, ...)`, `accountBreakdown($tenants, $accountCode, $start, $end, $filters)` |
| `Contracts\TenantRunner`, `Contracts\ConsolidationScope` (5.2) | `keys()`, `run($key, Closure)` (defaults `Support\Consolidation\StanclTenantRunner` connection / `ColumnTenantRunner` column, chosen per resolution); `allowedTenants(?Authenticatable)` (default `ConfigConsolidationScope`: `consolidation.tenants` list or `'*'`, each through `TenantResolver::allows()`, empty/no user = none) |
| `Services\DoctorService` | `run(bool $deep = false)` -> findings `{code, severity error\|warning\|ok, title, message, hint, details}` |
| `Services\ReportService` | 4.x reports, deprecated (same shape): `generalLedger($accountId, $startDate, $endDate)`, `trialBalance($year, $month)`, `profitLoss($year, $month, $startDate = null, $endDate = null)`, `balanceSheet($year, $month)`, `cashFlow(...)` |
| `Services\AccountBalanceService` | `getBalances(array $accountIds, ?int $year = null, ?int $month = null, array $filters = []): Collection` / `getExactBalances(` same `)` (decimal strings) |
| `Services\DailyBalanceService` | `applyJournal(JournalEntry)` (posting hook), `rebuild(?Carbon $from, ?Carbon $to, bool $allTenants = false)`, `totals(?array $accountIds, $from, $to, $filters, $excludeClosing)` |
| `Services\CoaService`, `MappingService`, `FiscalPeriodService` | `CoaService`: `createAccount(array $data)`, `getTree()`, `activateAccount($id)`, `deactivateAccount($id)`; `MappingService`: `findByKey(string $key)`, `getByService($serviceId)`; `FiscalPeriodService`: `ensureForDate($date)`, `ensureThroughCurrentMonth(?Carbon $fromDate = null)`, `ensureForJournalDate($date)` |
| `Support\Coa\CoaTemplate`, `CoaInstaller`, `AccountAttributes` | `CoaTemplate::make(['industry','entity','tier','locale'])` -> `accounts()`, `roles()`, `services()`; `CoaInstaller::install($template, $sync, $allowLegacy)` -> report; `AccountAttributes::rules()` / `apply(Account)` (run on every `Account` save) |
| `Support\AccountingTenancy`, `Support\Dimensions`, `Support\LedgerDatabaseGuards`, `Contracts\JournalApprovalGate` | Tenancy mode/key/scope; dimension config; MySQL/PG CHECK + triggers (`install()`, `installed()`); approval hook (`allows(JournalEntry): bool`, default allow-all) |
| `Support\Tax\TaxIdentity` | NPWP/NIK/NITKU/faktur/masa/document-number validators and normalizers (15-digit NPWP -> `0` + 15) |
| `Support\Money` | bcmath helpers: `of`, `round`, `add`, `sub`, `cmp`, `isZero`, `sum`, `applyMovement` |
| `Enums\AccountingServiceCode` | Seeded service codes (`SALES_CASH`, `PURCHASE_CREDIT`, `PURCHASE_CREDIT_VAT`, `STOCK_TRANSFER`, `TAX_*`, ...; `MONTH_END_CLOSING` deprecated) |
| `Enums\AccountType`, `Enums\CashFlowTag` | Account class (`element()`, `normalBalance()`, `isProfitOrLoss()`); cash-flow tag (`defaultActivity()`, `isNonCashAdjustment()`, `directLine()`) |
| `Exceptions\AccountingException` | Base of `TenantRequiredException` (403), `StructureLockedException`, `PeriodStateException`, `JournalNotDraftException`, `JournalApprovalPendingException`, `PeriodLockedException`, `JournalAlreadyReversedException`, `JournalNotReversibleException`, `DuplicateJournalException`, `IdempotencyKeyReusedException`, `JournalImmutableException`, `OpeningBalanceConflictException`, `FiscalYearClosedException`, `FiscalYearNotClosableException`, `TaxCodeInUseException`, `TaxSettlementOutdatedException`, `TaxLinesRequiredException`, `SubledgerStateException`, `BudgetConflictException`, `BudgetNotEditableException`, `FxRevaluationOutdatedException` (409), `InvalidHierarchyException`, `UnbalancedJournalException`, `InvalidJournalLineException`, `TaxCodeNotFoundException`, `ExchangeRateNotFoundException` (422), `AccountingConfigurationException` (500), `ExportUnavailableException` (501, 5.1); 5.2: `ClosingRunConflictException`, `JournalGuardException` (409) |

Models (`Models\`): `Account`, `AccountCategory`, `AccountRole`, `Service`, `ServiceAccount`, `JournalEntry`,
`JournalEntryDetail`, `FiscalPeriod`, `MonthlyBalance`, `FiscalYearClosing`, `ReportMapping`, `AuditLog` (append-only),
`TaxCode` (master connection, `effective($code, $date)`, `isUsed()`), `JournalTaxLine` (transaction connection);
5.1: `ExchangeRate` (master, audited), `Budget` (audited), `BudgetLine`, `FixedAssetCategory`, `FixedAsset` (audited), `FixedAssetDepreciation` (transaction connection).
5.1 (transaction connection): `Subledger\OpenItem`, `Subledger\OpenItemAllocation`, `Subledger\BankReconciliation`,
`Subledger\BankStatementLine`, `Subledger\BankMatch`, `Subledger\BankMatchLine`.
5.2: `ClosingRun`, `ClosingRunItem` (central connection, not tenant-scoped), `PeriodReopenHistory` (transaction connection, append-only).
5.3: `Subledger\BankReconciliationReopenHistory` (transaction connection, append-only).

Commands (all take `--tenant=`): `accounting:install`, `accounting:doctor [--json --deep]`,
`accounting:opening-balance {file} --date= [--entity= --branch= --dry-run --replace]`,
`accounting:import-legacy {source} --map= [--source-name= (CSV, required) --force --from= --to= --dry-run --json]`,
`accounting:coa:seed [--industry= --entity= --tier= --locale= --sync --allow-legacy]`,
`accounting:coa:migrate --map=file.csv [--industry= --entity= --tier= --dry-run]`,
`accounting:coa:import {source} [--format=csv --update --dry-run --suggest-names --rename-legacy-terms]` (5.2),
`accounting:roles:template [--output=]` (5.2), `accounting:roles:map {csv} [--dry-run]` (5.2),
`accounting:close-month {year} {month} [--soft] [--reopen] [--reason=] [--user=]`,
`accounting:close-run --period=YYYY-MM [--tenants=a,b --retry-failed --close-year --cutoff= --user= --sync]` (5.2, central, no `--tenant`), `accounting:close-year {year} [--reopen] [--user=]`,
`accounting:rebuild-balances [--from= --to=]`, `accounting:open-items:backfill [--from= --to= --dry-run --json]`,
`accounting:depreciate [--period= --entity= --branch= --dry-run]`,
`accounting:coretax:export {efaktur|bppu|bp21|bpmp} --masa=YYYY-MM [--entity= --branch= --include-numbered --part= --output=]`,
`accounting:export {report} [--format=xlsx|pdf|csv --param=key=value... --output=]`,
`accounting:fx-revalue --period=YYYY-MM [--entity= --branch= --source= --dry-run --redo]`.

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
| POST | `journals/mapped` | `Accounting.Journals.Create` | `journalByMapping()` over HTTP (incl. `items[].tax_lines`) |
| PUT/PATCH, DELETE | `journals/{id}` | `Accounting.Journals.Edit` / `Accounting.Journals.Delete` | Edit / delete a draft (409 when posted) |
| POST | `journals/{id}/post` | `Accounting.Journals.Post` | Post a draft |
| POST | `journals/{id}/reverse` | `Accounting.Journals.Reverse` | Reverse a posted journal (`reason`, `date?`, `tax_document?`) |
| POST | `opening-balances` | `Accounting.OpeningBalances.Create` | Opening balance (JSON `lines[]` or CSV `file`; 409 on a different one unless `replace`) |
| GET | `periods?fiscal_year=` | `Accounting.Periods.View` | Month statuses (open / soft_closed / closed) |
| POST | `periods/{year}/{month}/close`, `.../reopen` | `Accounting.Periods.Close` / `Accounting.Periods.Reopen` | Hard close (`mode=soft` for soft close) / reopen |
| GET | `periods/reopen-history?year=&month=` | `Accounting.Periods.View` | Reopen history: who, when, why (5.2) |
| GET, POST | `closing-runs`, `closing-runs/{id}`, POST `closing-runs/{id}/retry`, `closing-runs/{id}/cancel` | `Accounting.ClosingRuns.View` / `.Create` (create, cancel) / `.Retry` | Closing runs across tenants (5.2, central only, no `{tenantId}/` variant; every tenant must pass `TenantResolver::allows`) |
| GET | `audit-logs` | `Accounting.AuditLogs.View` | Audit trail (`auditable_type`, `auditable_id`, `event`) |
| GET | `reports/{general-ledger,trial-balance,profit-loss,balance-sheet,cash-flow}` | `Accounting.Reports.View` | 4.x reports (deprecated) |
| GET | `statements`, `statements/{financial-position,profit-or-loss,changes-in-equity,cash-flow,trial-balance,general-ledger,general-journal,category-tree}` | `Accounting.Reports.View` (+ `Accounting.Reports.Export` for `format=csv\|xlsx\|pdf`) | SAK statements |
| GET | `account-roles` | `Accounting.Roles.View` | Roles with mappings + `missing_required` |
| PUT | `account-roles/{role}` | `Accounting.Roles.Edit` | Map a role (`account_id`, optional `scope_type` + `scope_id`) |
| POST | `periods/{year}/close-year` | `Accounting.Periods.CloseYear` | Year-end close |
| POST | `periods/{year}/reopen-year` | `Accounting.Periods.ReopenYear` | Reverse year-end close |
| GET | `tax-codes`, `tax-codes/{id}` | `Accounting.TaxCodes.View` | List (`tax_type`, `code`, `date` filters) / show (`is_used`) |
| POST | `tax-codes` | `Accounting.TaxCodes.Create` | New code, or new version of a code (later `effective_from`; closes the previous one) |
| PUT/PATCH | `tax-codes/{id}` | `Accounting.TaxCodes.Edit` | Update a code without tax lines (409 otherwise) |
| GET | `tax/reports/{ppn-masa,pph-masa,bupot,fiscal-reconciliation,calendar}` | `Accounting.TaxReports.View` (+ `Accounting.TaxReports.Export` for `format=csv\|xlsx\|pdf`) | Tax reports |
| GET | `tax/exports/coretax/{efaktur,bppu,bp21,bpmp}?masa=` | `Accounting.TaxReports.Export` | Coretax import XML (5.1, `docs/coretax.md`) |
| GET | `receivables/{aging,statement,open-items}`, `payables/{aging,statement,open-items}` | `Accounting.Receivables.View` / `Accounting.Payables.View` (+ `Accounting.Reports.Export` for `format=csv`) | Umur Piutang/Utang, Kartu Piutang/Utang, open items (5.1) |
| POST, PATCH | `open-items/allocations`, `open-items/allocations/{id}/release`, PATCH `open-items/{id}` | `Accounting.OpenItems.Allocate` | Allocate / release / due date + document_ref |
| GET | `bank-reconciliations`, `bank-reconciliations/{id}`, `bank-reconciliations/{id}/report` | `Accounting.BankReconciliations.View` | Sessions, Laporan Rekonsiliasi Bank |
| POST | `bank-reconciliations`, `bank-reconciliations/{id}/statement-lines` | `Accounting.BankReconciliations.Create` | Session, statement import |
| POST, DELETE | `bank-reconciliations/{id}/{auto-match,matches}`, DELETE `.../matches/{matchId}` | `Accounting.BankReconciliations.Match` | Match / unmatch |
| POST | `bank-reconciliations/{id}/adjustments` | `Accounting.BankReconciliations.Match` + `Accounting.Journals.Create` | Adjusting journal through roles |
| POST | `bank-reconciliations/{id}/close` | `Accounting.BankReconciliations.Close` | Close (difference 0) |
| POST | `bank-reconciliations/{id}/reopen` | `Accounting.BankReconciliations.Reopen` | Reopen latest closed session (5.3, `reason` required) |
| PATCH, PUT, DELETE | PATCH `bank-reconciliations/{id}`, PUT / DELETE `bank-reconciliations/{id}/statement-lines/{lineId}` | `Accounting.BankReconciliations.Update` | Statement balance, correct / delete unmatched lines of open sessions (5.4) |
| CRUD | `fixed-asset-categories[/{id}]`, `fixed-assets[/{id}]`; GET `fixed-assets/register` | `Accounting.FixedAssets.View/Create/Edit/Delete` | Fixed assets (5.1); `GET fixed-assets/{id}` = Kartu Aset |
| POST | `fixed-assets/depreciate`, `fixed-assets/{id}/dispose` | `Accounting.FixedAssets.Depreciate` / `Accounting.FixedAssets.Dispose` | Monthly run (`period`, `dry_run`) / disposal |
| GET | `budgets`, `budgets/{id}`, `budgets/{id}/report` (`period`, `include_balance_sheet`, `format`), `budgets/{id}/export` | `Accounting.Budgets.View` | Budgets (5.1) |
| POST | `budgets`, `budgets/copy` | `Accounting.Budgets.Create` | Draft / copy (`source` budget\|actuals) |
| PUT/PATCH | `budgets/{id}`; PUT `budgets/{id}/lines`; POST `budgets/{id}/import` | `Accounting.Budgets.Edit` | Edit a draft (409 otherwise) |
| POST | `budgets/{id}/approve`, `budgets/{id}/lock` | `Accounting.Budgets.Approve` | Status |
| DELETE | `budgets/{id}` | `Accounting.Budgets.Delete` | Delete a draft |
| GET | `exchange-rates`, `exchange-rates/lookup` | `Accounting.ExchangeRates.View` | Rates / rate used on a date |
| POST, PUT/PATCH, DELETE | `exchange-rates`, `exchange-rates/{id}` | `Accounting.ExchangeRates.{Create,Edit,Delete}` | Maintain rates |
| POST | `fx/revaluations` | `Accounting.Fx.Revalue` | Month-end FX revaluation |
| GET | `consolidated/{tenants,financial-position,profit-or-loss,trial-balance}`, `summary/{profit-or-loss,profit-or-loss/{tenant},account-breakdown}` (central only, no `{tenantId}/` variant) | `Accounting.ConsolidatedReports.View` (+ `.Export` for `format=csv\|xlsx\|pdf`) | Combined reports (5.2); `tenants[]` narrows the scope (outside = 403), `group_by`, `allow_partial` (export of an incomplete report, else 422) |

## Config (`config/accounting.php`)

- `table_prefix`: prefix of all tables (`acc_`).
- `default_language`: seed data language (`id`, `en`).
- `max_per_page`: cap for `per_page` on `GET journals`.
- `master_data`: `use_shared_database` + `connection` for master tables (accounts, categories, services).
- `journal`: `auto_post` for `journalByMapping`, `number_format` (`JV/{YEAR}/{MONTH}/{SEQ}`).
- `fiscal`: `start_month`.
- `closing`: `retained_earnings_account` (equity account code, pure 4.x charts only; null = 4.x seed `3101`),
  `use_income_summary` (close through the `ikhtisar_laba_rugi` role).
- `coa`: default template `industry`, `entity`, `tier`.
- `roles.extra` (top-level `accounting.roles.extra`, not under `coa`): app roles; `statements.max_per_page` (also top-level).
- `tax`: `rounding` (`half_up` default, `half_down`, `down`, `up`), `ppn_umum_kode_transaksi` (`04` default or `01`).
- `tenancy.mode` (`connection`/`column`), `dimensions`, `currency.base`, `daily_balances.dimensions`,
  `integrity.database_guards`, `seeding.sync`, `locale`.
- `fx` (5.1): `revaluation_source` (default `bi_kurs_transaksi`), `max_rate_age_days` (7; null = unlimited).
- `consolidation` (5.2): `tenants` (list \| `'*'`; empty = routes 403), `tenant_keys` (column tenancy `'*'` source),
  `max_tenants` (100), `cache_ttl` (null = off; tagged stores only).
- `opening_balance.difference_role`: role absorbing an unbalanced opening balance (null = refuse);
  `legacy_sources`: named `QueryLegacyJournalSource` configs for `accounting:import-legacy`.
- `subledger`: `roles` (role => receivable|payable), `default_due_days`, `aging_buckets`, `auto_allocate`;
  `bank_reconciliation`: `roles`, `match_window_days`, `adjustments` (type => role + direction), `profiles` (CSV import).
- `fixed_assets.commercial_convention` (5.1): `full_month` (default), `next_month`, `mid_month`.
- `closing_runs` (5.2): `connection` (null = `tenancy.database.central_connection`, else default), `queue_connection`, `queue`,
  `stale_after_minutes` (running items older than this are retried by `retryFailed()`).
- Removed in 5.0: `cash_flow` (the cash flow reads account `cash_flow_tag` / `cash_flow_activity`).
- `routes`: `enabled`, `prefix` (required while enabled), `middleware`, `authorize` (adds the `can:` middleware).
- `permissions`: route ability names, nested `resource => [action => ability]`.
- `money`: `scale` for bcmath math (2, matches `decimal(18,2)` columns).
- `exports` (5.1): `taxpayer` {name, npwp, nitku, entities.<id>} (Coretax TIN, XLSX/PDF header; single-tenant only),
  `tenants.<tenant key>` (same shape; multi-tenant reads only this, never the global taxpayer: fail closed; with
  `entities` the entity_id is required; better bind your own `Contracts\TaxExportDataProvider`), `coretax.defaults.<form>`
  (per-line extra fields), `xlsx_max_rows`, `pdf_max_rows`.
- `removed_env`: names of removed env vars still set (read by `LegacyConfig`; do not edit).
- Removed in 4.0: `route`, `tenancy` (customized values throw `LegacyConfigException`, see UPGRADE.md). Tenancy and the
  envelope switch live in `config/elgibor.php` (laravel-support).

## Permissions

`Accounting.Categories.{View,Create,Edit,Delete}`, `Accounting.Accounts.{View,Create,Edit,Delete}`,
`Accounting.Services.{View,Create,Edit,Delete}`, `Accounting.Journals.{View,Create,Edit,Delete,Post,Reverse}`,
`Accounting.OpeningBalances.Create`, `Accounting.Reports.{View,Export}`, `Accounting.Roles.{View,Edit}`,
`Accounting.Periods.{View,Close,Reopen,PostSoftClosed,CloseYear,ReopenYear}` (`PostSoftClosed` is not a route: posting
into a soft-closed month), `Accounting.AuditLogs.View`, `Accounting.TaxCodes.{View,Create,Edit}`,
`Accounting.TaxReports.{View,Export}`, 5.1: `Accounting.Receivables.View`, `Accounting.Payables.View`,
`Accounting.OpenItems.Allocate`, `Accounting.BankReconciliations.{View,Create,Match,Close,Reopen}` (Reopen 5.3), `Accounting.Budgets.{View,Create,Edit,Approve,Delete}`,
`Accounting.ExchangeRates.{View,Create,Edit,Delete}`, `Accounting.Fx.Revalue`, `Accounting.FixedAssets.{View,Create,Edit,Delete,Depreciate,Dispose}`, 5.2: `Accounting.ConsolidatedReports.{View,Export}`, `Accounting.ClosingRuns.{View,Create,Retry}` (central routes; cancel = Create). Renamable in `accounting.permissions`; a missing/empty name denies the route
(fail closed). `accounting:install` syncs them with laravel-authentication; the doctor reports missing ones.

## Events

`ESolution\LaravelAccounting\Events\{JournalPosted, JournalReversed, PeriodClosed, PeriodReopened, YearClosed,
YearReopened}`, 5.3 `BankReconciliationReopened`, all `ShouldDispatchAfterCommit` (never fired on rollback), each with `tenantId`. 5.2 (central, no
`tenantId`): `ClosingRunStarted`, `ClosingRunCompleted` (`run`), `ClosingRunItemFailed` (`item`, `error`). No webhooks.

## Testing in apps

- `Accounting::fake($template = [])`: in-memory `Testing\JournalServiceFake` (no database) that keeps the posting rules
  (service/mapping key exist, amounts >= 0, roles mapped from the CoA template, balanced, reserved source types,
  idempotency with payload hash) and records `Testing\RecordedJournal`s. Assertions: `assertJournalPosted($service,
  ?fn(RecordedJournal): bool)`, `assertJournalNotPosted(...)`, `assertNothingPosted()`, `assertBalanced()`,
  `assertTaxLine(array $expected, $service = null)`; `recorded($service)`, `withService($code, $lines)`.
- Real database: `use Testing\InteractsWithLedger` (`installLedger($options)`, `ledgerAccount($roleOrCode)`,
  `assertLedgerBalanced()`, `assertAccountBalance($roleOrCode, $expected, $asOf = null)`, debit minus credit) and
  `Testing\LedgerFactory::install()` / `account()`.
- Use the `array` cache store or any store (caching is skipped without tags). To bypass abilities in API tests set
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
  index on `acc_journal_entries.idempotency_key`): the same key and payload returns the first journal (even if reversed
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
- Approval: only the `Contracts\JournalApprovalGate` hook (no laravel-approval-flow bridge here). App rules on journal
  changes: `Contracts\JournalGuard` (5.2), called inside the transaction; never add generic "mutate API" hooks.
- Column tenancy (`tenancy.mode = column`): every package model uses `BelongsToTenant` (global scope + stamping from
  `TenantResolver`); raw query-builder reads must call `AccountingTenancy::scope()`; no tenant = `TenantRequiredException`,
  never all tenants. New tables get `tenant_id` and per-tenant unique keys. Exception (5.2): `acc_closing_runs` /
  `acc_closing_run_items` are central (cross-tenant), live on `ClosingRun::connectionName()` and name tenants in `tenant_key`.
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
  `acc_tax_codes` / `acc_journal_tax_lines` have `tenant_id` (unique `(tenant_id, code, effective_from)`); `TaxCode` is
  `Audited`; the MySQL/PG triggers (`LedgerDatabaseGuards::installTaxLineGuards()`) freeze posted tax lines except the
  fill-once columns. `ppnNetting` / `currentIncomeTax` always recompute: same figures return the posted journal, other figures throw
  `TaxSettlementOutdatedException` (409 `TAX_NETTING_OUTDATED`, `posted` / `current` / `delta` per role, also as
  top-level JSON fields via `AccountingException::responseData()`), a reversed one
  is redone under `<key>:v2`, `:v3`. `ppnNetting` refuses `branch_id` (PPN per NPWP). Drafts: `journalManual` /
  `updateDraft` take `details.*.tax_lines`; `updateDraft` of a draft with tax lines must resend them (409
  `TAX_LINES_REQUIRED`); `deleteDraft` cascades to its tax lines.
- Opening balances: at most one active (non-reversed) `OPENING_BALANCE` journal per date + entity + branch; replace =
  reverse + post. Legacy imports: idempotency key `legacy:{source}:{legacy id}`, balanced journals only.
- Idempotency: the key is stored with `idempotency_hash` (sha256 of the normalised input minus the key); same key +
  same payload = replay, different payload = `IdempotencyKeyReusedException` (409); manual journals hash without keys equal to their default (`post: true`, line base `currency_code`, `exchange_rate` 1). Add new input fields freely:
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
- Subledger (5.1): open items / allocations / bank reconciliation rows reference posted lines by id and never change
  them. Open items are written by the JournalEntry draft -> posted hook in the posting transaction (skipped while the
  tables are missing); allocations are released (`released_on`), never deleted; a closed bank reconciliation is
  frozen (409 `ACCOUNTING_SUBLEDGER_STATE`). Compare dates half-open (`>= next day`), never `<=` on a date column.
- FX (5.1): revaluation journals (`FX_REVALUATION` + `FX_REVALUATION_REVERSAL`, reserved) are written only by
  `FxRevaluationService`, in the base currency, one pair per month x entity x branch (`source_id` `YYYY-MM|entity|branch`); the booked basis
  of a revaluation is the lines in that currency, so revaluation lines never feed the next one. One pair per month x entity
  x branch (branch while the dimension is on); zero-foreign residuals are reported, never revalued. Tax conversions use
  `kmk_pajak` rates only; accounting uses `fx.revaluation_source`. Only monetary accounts (`is_monetary`, else
  `FxRevaluationService::MONETARY_TAGS`) are revalued.
- Budgets (5.1): amounts in the account's normal-balance direction; only drafts change; a change after approval is a new
  version (unique tenant x year x entity x branch x name x version; '' = none). Report rows per account add up to the
  ledger (dimensioned lines exact, the undimensioned line or an `is_remainder` row takes the rest).
- Combined reports (5.2): user-visible titles say "Gabungan", never "Konsolidasian" (no eliminations); a failed tenant is
  always in `tenants[]`, never dropped from the response; the scope fails closed; the runner restores the previous tenant
  and default connection. Section totals are sums of each tenant's own totals, independent of row matching. Combined
  trial-balance rows are keyed by account_type + code/role (`type_conflict`, `name_conflict` flags), never code alone.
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
