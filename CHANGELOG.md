# Changelog

All notable changes to this project are documented here. The format is based on
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and this project adheres to
[Semantic Versioning](https://semver.org/).

## [Unreleased] - 5.0.0

### Breaking
Full procedure: [UPGRADE.md](UPGRADE.md#from-4x-to-50).
- `AccountingSeeder` installs the Indonesian standard CoA template and refuses a 4.x chart unless `allow_legacy`;
  4.x flat seeders insert missing rows only (`accounting.seeding.sync` to reset).
- `Account` attributes are validated on save; structural fields of accounts / categories with postings are locked
  (409); category hierarchy validated (422).
- Config `cash_flow` removed (cash flow reads account `cash_flow_tag` / `cash_flow_activity`);
  `ServiceAccountTemplateRegistry` removed; `MONTH_END_CLOSING` no longer seeded; VAT service names without rate;
  4.x seed names use SAK terms.
- Year-end close posts into the `saldo_laba` role (`closing.retained_earnings_account` only on a pure 4.x chart);
  required roles cannot be unmapped; `PUT services/{id}` only updates that service's mappings.
- Every unique key is per tenant (`tenant_id`, ...); unique indexes renamed.
- Journal status lifecycle enforced (draft -> posted -> reversed); reversed journals get status `reversed`;
  `GET journals?status=` validated.
- Balances and reports read `acc_daily_balances` (rebuild after raw SQL writes); MySQL / PostgreSQL CHECK constraint
  and triggers refuse raw changes to posted journals.
- Reusing an idempotency key with a different payload is 409 `IDEMPOTENCY_KEY_REUSED` (manual journals ignore
  keys equal to their default, e.g. `post: true`); reserved `source_type` values
  refused from callers (also by `journalManual()`, which now stores a caller `source_type`); closing journals only undone by reopen-year.
- Month close / reopen state errors are `PeriodStateException` (409); cache flush and events after commit.
- `JournalService::reverse()` takes `$date` and `$options` (`tax_document`); `ReportService::applyBalances()` static.
- `items[].tax_lines` on mapped journals is validated and stored (was ignored).
- `accounting:install` migrates, seeds and runs the doctor (was publish only).

### Added
- Chart of accounts: explicit account classification columns and account hierarchy, backfilled for 4.x data;
  templates for industry (dagang, jasa, manufaktur) x entity (PT, CV, UD, koperasi) x tier (SAK Indonesia, SAK EP,
  SAK EMKM) in Indonesian and English; `accounting:coa:seed`, `accounting:coa:migrate --map=` with the 4.x seed maps;
  account roles with entity / branch / counterparty / product overrides (`AccountRoleService`,
  `Contracts\AccountRoleResolver`, `GET/PUT account-roles`); services `PURCHASE_CASH_VAT`, `PURCHASE_CREDIT_VAT`,
  `STOCK_TRANSFER` lines; optional income summary in the year-end close; `docs/coa.md`.
- Statements (`StatementService`, `statements/*`): Laporan Posisi Keuangan, Laba Rugi dan PKL, Perubahan Ekuitas, Arus
  Kas (indirect, direct), Neraca Saldo, Buku Besar, Jurnal Umum; comparative column; per-tier set; JSON and CSV.
- Ledger core: column tenancy (`tenancy.mode = column`, fail closed, `--tenant=` on every command); journal dimensions
  and multi-currency lines; `acc_daily_balances` and `accounting:rebuild-balances`; drafts, `PUT` / `DELETE` /
  `POST journals/{id}/post`, `POST journals/mapped`, `Contracts\JournalApprovalGate`, reversal dates, HTTP idempotency
  with payload hash; month close API and `accounting:close-month` with soft close; events `JournalPosted`,
  `JournalReversed`, `PeriodClosed`, `PeriodReopened`, `YearClosed`, `YearReopened`; `acc_audit_logs` and
  `GET audit-logs`; MySQL / PostgreSQL guards; `lang/{id,en}` (`ACCOUNTING_LOCALE`, tag `accounting-lang`).
- Tax: date-effective `acc_tax_codes` (PPN incl. DPP Nilai Lain 11/12, PPnBM, PPh 21 TER, 22, 23, 4(2), 15, 26, 25,
  PPh Badan with Pasal 31E) seeded insert-missing; `acc_journal_tax_lines` from `items[].tax_lines` (NPWP / NIK /
  NITKU / faktur / masa validation, PPN credit window), also over `POST journals/mapped`; reversals mirror tax lines
  (pembatalan or nota retur); `Accounting::tax()` calculator, `Accounting::taxPosting()` templates (`TAX_*`
  services), `Accounting::taxReports()` and `tax/reports/*` (PPN masa, PPh masa, bupot, fiscal reconciliation,
  calendar); `tax-codes` API with versioning; `docs/tax.md`. `ppnNetting` / `currentIncomeTax` recompute on every call
  (409 `TAX_NETTING_OUTDATED` with the delta when the posted journal is stale; versioned key after a reversal); draft
  create/update carry `tax_lines` (409 `TAX_LINES_REQUIRED`).
- Integration: `accounting:install` (interactive or `--industry --entity --tier --tenancy --locale --tenant
  --tenants`; idempotent; migrates, seeds, syncs permissions, runs the doctor); `accounting:doctor` (`--json --tenant
  --deep`; 16 checks with Indonesian messages and fix hints; exit 1 on errors); opening balances
  (`accounting:opening-balance`, `POST opening-balances`, permission `Accounting.OpeningBalances.Create`, config
  `opening_balance.difference_role`); legacy import (`Contracts\LegacyJournalSource`, CSV and database sources,
  config `legacy_sources`, `accounting:import-legacy` with verification report, resumable); `Accounting::fake()` with
  `assertJournalPosted`, `assertJournalNotPosted`, `assertNothingPosted`, `assertBalanced`, `assertTaxLine`;
  `Testing\InteractsWithLedger` and `Testing\LedgerFactory`; `docs/adoption.md`; README and AGENTS.md rewritten.

### Fixed
- A year-end closing journal could be reversed through the journal API (bypassing reopen-year).
- A caller-chosen `source_type` `YEAR_END_CLOSING` hid revenue from profit and loss.
- 4.x reversed journals are marked `reversed` by migration.
- Journal search no longer escapes the status / date filters (OR conditions grouped).
- A published 3.x/4.x `tenancy` block without `mode` no longer breaks `accounting:install --no-interaction` (falls
  back to `connection`); the doctor warns about the missing `tenancy.mode`.
- Balance queries use plain date ranges (no `strftime` / `YEAR()` on `trx_date`); the last day of a range is included
  on SQLite.
- Re-posting an already posted journal in a closed month returns it instead of failing.
- Journal posting no longer writes debug log lines; `STOCK_TRANSFER` has mapping lines in the 4.x seed data.

### Removed
- `penjualan_ppn.md` (the tax posting templates and `docs/tax.md` replace it).

### Deprecated
- `reports/*` endpoints and `ReportService` (use `statements/*`); 4.x flat seeders; `AccountingServiceCode::MONTH_END_CLOSING`.

## [4.0.0] - 2026-12-26

### Breaking
See [UPGRADE.md](UPGRADE.md#from-3x-to-40).
- Requires `elgibor-solution/laravel-support` ^1.1 and PHP ^8.3 (Laravel 12 or 13).
- Config `route` renamed to `routes` (same keys, env vars and defaults; URLs, route names and middleware unchanged). Routes are registered with laravel-support `PackageRoutes::api()`.
- Tenancy through laravel-support's `TenantResolver`: the `{tenantId}` / `X-Tenant` tenant is looked up (404 when unknown), then its tenant key is authorized with the shared `elgibor.tenant-access` Gate (receives the key string), else the user's `ELGIBOR_TENANT_USER_ATTRIBUTE`; without a user it must equal the app-set `elgibor.trusted_tenant` attribute. Route and header naming different tenants is 403. Config `tenancy` (`gate`, `require_gate`) and env `ACCOUNTING_TENANCY_REQUIRE_GATE` removed; the `accounting-tenant-access` Gate is no longer consulted.
- Removed config keys/env vars that are still customized throw `LegacyConfigException` (maintenance commands and `accounting:install` only warn).
- Removed the deprecated `Exceptions\AccountingPeriodLockedException` (use `PeriodLockedException`).
- Fails loudly (`LegacyConfigException`) instead of using the central database when a route names `{tenantId}` that `TenantResolver` cannot read (an app's own route without `PackageRoutes::marker('accounting')`, or a changed `elgibor.tenancy.route_parameter`), and when the old `accounting-tenant-access` Gate is defined without `elgibor.tenant-access`.
- Stale 3.x config only warns in `accounting:install` (laravel-support `LegacyConfig::installCommand()`); other `*:install` commands throw.

### Added
- Optional response envelope (`ELGIBOR_RESPONSE_ENVELOPE`, default off): `{status, message, data, errors}` on the package routes, journals list as `data` + `meta`, domain errors with `code`, other errors rendered by laravel-support. Off = byte-identical to 3.3.1 (golden tests over every endpoint).
- `AccountingException` implements laravel-support's `ApiException`.
- `php artisan accounting:install [--force]`.
- `UPGRADE.md`; PHPStan level 5 (baseline), money and README lint in CI; CI matrix PHP 8.3/8.4 x Laravel 12/13; Dependabot; CODEOWNERS.

## [3.3.1] - 2026-12-26

### Changed
- License is Apache-2.0 everywhere: `composer.json` and the LICENSE file now agree.

## [3.3.0] - 2026-12-26

### Added
- `docs/openapi.json`: OpenAPI 3.1 spec of every package route, plain and `{tenantId}/` variants (request/response schemas, bearer auth, required permission in `x-permission`), generated with dedoc/scramble (dev-only, pinned `0.13.55`) via `tools/openapi.php`.
- `composer openapi` (regenerate) and `composer openapi:check` (fails on drift; runs in CI on PHP 8.4 / Laravel 13).
- One-line PHPDoc summaries on every API controller action, plus Scramble `#[QueryParameter]` / `#[Response]` attributes for unvalidated query parameters (`with`, `year`, `month`, `per_page`) and for response bodies Scramble cannot infer (cached lookups, reports, services, journal paginator). Attributes are inert at runtime (no behaviour change; scramble is not required in apps).

### Removed
- `postman_collection.json`, superseded by `docs/openapi.json`.

## [3.2.0] - 2026-12-26

### Added
- `JournalService::journalByMapping()` accepts an optional `idempotency_key` (string or integer, max 191;
  other types throw `InvalidJournalLineException`). A repeated call with the same key (e.g. a retried bank
  webhook) returns the journal from the first call, even if reversed since, and writes nothing, also when
  the period closed in between. Concurrent duplicates resolve to the winner outside a caller transaction;
  inside one they may throw the new `DuplicateJournalException` (409) and should be retried afterwards.
  Calls without a key are unchanged and work before the migration has run.
- Migration `2026_12_26_000016_add_idempotency_key_to_acc_journal_entries_table`: nullable
  `idempotency_key` column with a unique index (NULLs never collide). Rerun-safe. Run `php artisan migrate`
  (apps that published the migrations: publish again with `--tag=accounting-migrations`).

## [3.1.1] - 2026-12-26

### Added
- `AGENTS.md` (with `CLAUDE.md` pointing to it) and `llms.txt`: install, public API, routes and
  permissions, config keys, money and ledger invariants, and the contract laravel-inventory relies on.
  Documentation only; no code change.

## [3.1.0] - 2026-12-26

### Added
- `accounting.max_per_page` (env `ACCOUNTING_MAX_PER_PAGE`, default 100) caps the `per_page` query
  parameter of `GET journals`. Values above the cap are clamped to it, values below 1 become 1.
  Previously any size was accepted, so one request could load the whole journal table.

### Fixed
- Migrations `2026_12_25_000012` to `000014` can be re-run after a partial failure. MySQL DDL is not
  transactional, so a run that stopped halfway left the database in a state the rerun failed on
  (dropping an already-dropped foreign key, creating an existing table). Each step now checks
  first. `000015` was already safe to repeat.

## [3.0.0] - 2026-12-26

### Changed (breaking)
- API and report JSON return every money amount as an exact decimal string at the money scale (e.g. `"1234.50"`) instead of a float, so large balances and sums keep every cent. Affects account `balance.*`, general ledger `opening_balance`, trial balance, profit & loss, balance sheet and cash flow.
- `AccountBalanceService::getBalances()` returns decimal strings (same as `getExactBalances()`).

### Removed
- `Support\Money::toFloat()`.

### Fixed
- Closed monthly balances are read from the raw column value, so drivers that return floats (SQLite) no longer round balances to 14 significant digits.

### Upgrading from 2.x
- Amounts are now strings like `"1234.50"`. Frontends should parse them with a decimal library (e.g. `decimal.js`, `big.js`), not `parseFloat`, for exact math. PHP callers of `getBalances()` get strings; use bcmath / `Money`. Clear the cache after deploying (cached balances hold floats). See README "Upgrading → To 3.0".

## [2.0.0] - 2026-12-25

### Security
- API routes require `auth:api` by default and a per-route `Accounting.*` permission (`can:` middleware); names configurable in `accounting.permissions`. Routes can be disabled with `accounting.route.enabled`.
- Tenant from `{tenantId}` / `X-Tenant` fails closed (404) when it cannot be resolved and must pass the `accounting-tenant-access` Gate (403 otherwise). Cache tags are scoped to the resolved tenant.

### Fixed
- Deleting an account no longer cascades to journal lines or monthly balances (FK `RESTRICT`); the delete endpoint deactivates accounts with ledger history.
- Posted-journal immutability guard now fires (enum vs string comparison); added delete guard and guards on journal lines of posted journals.
- Journal numbers come from a locked `acc_journal_sequences` counter: no duplicates under concurrency or after 9,999 per month.
- `journalByMapping()` validates amounts (negative, non-numeric, all-zero) and account existence/active/postable.
- Money math uses bcmath instead of float in journals, balances, closing and reports.
- Fiscal period row is locked while posting/closing; reversals check the reversal date's period.
- `posted_by` / `closed_by` columns accept integer user ids (Postgres).
- `acc_journal_entries.source_id` is `string(64)` instead of uuid, so integer source document ids post on Postgres.
- Cache works on stores without tag support (falls back to no caching).
- `ClosingService` queries use the accounting transaction connection; normal-balance detection is case-insensitive.
- Reports include open (unclosed) months; P&L covers the requested period; balance sheet includes retained and current-year earnings; general-ledger opening balance no longer requires a closed month.

- Journal lines cannot be created in or moved into a posted journal; journals are posted after their lines are written.
- Reopening a month deletes stale monthly snapshots (that month and later) so later postings appear in reports; closing computes opening balances from posted lines when the previous month has no snapshot.
- A route whose permission is missing from config is denied instead of unguarded.
- General ledger lines filter by date consistently and are ordered by transaction date.

### Changed
- Cash-flow report rewritten as an indirect-method statement (operating/investing/financing) with a cash reconciliation; accepts `start_date`/`end_date`. The old figures were incorrect.
- Profit & loss excludes year-end closing journals.
- Profit & loss accepts `start_date`/`end_date`.
- Requires PHP ^8.2, `ext-bcmath`, Laravel ^12.0|^13.0.

### Added
- Year-end close: `ClosingService::closeYear()/reopenYear()`, `POST periods/{year}/close-year|reopen-year` (`Accounting.Periods.CloseYear|ReopenYear`), `php artisan accounting:close-year`, `acc_fiscal_year_closings` table, `closing.retained_earnings_account` config. Earlier fiscal years with P&L must be closed first; `--tenant` option on the command.
- Configurable cash-flow classification (`accounting.cash_flow`).
- `AccountingException` hierarchy (`PeriodLockedException`, `JournalAlreadyReversedException`, `JournalNotReversibleException`, `JournalImmutableException`, `UnbalancedJournalException`, `InvalidJournalLineException`) rendered by the API as 409/422 JSON with a stable `code`.
- Orchestra Testbench test suite running the real migrations; `composer test`; GitHub Actions CI.
