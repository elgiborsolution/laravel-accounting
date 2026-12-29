# Changelog

All notable changes to this project are documented here. The format is based on
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and this project adheres to
[Semantic Versioning](https://semver.org/).

## [Unreleased] - 5.0

### Breaking
See [UPGRADE.md](UPGRADE.md#from-4x-to-50).
- `AccountingSeeder` installs the Indonesian standard CoA template and refuses a 4.x chart unless `allow_legacy`.
- `Account` attributes are validated on save (type, normal balance, class, hierarchy).
- Config `cash_flow` removed: cash flow classification comes from account `cash_flow_tag` / `cash_flow_activity`.
- `ServiceAccountTemplateRegistry` removed; `MONTH_END_CLOSING` no longer seeded; VAT service names without rate.
- 4.x seed names use SAK terms (Liabilitas, Utang, Beban Pokok Penjualan, Saldo Laba).
- Year-end close posts into the `saldo_laba` role; `closing.retained_earnings_account` defaults to null and is only used on a pure 4.x chart (null = `3101`); required roles cannot be unmapped.
- `PUT services/{id}` only updates that service's mappings; `mappings.*.role_key` accepted (null opts a line out of roles).
- Every unique key is per tenant (`tenant_id`, ...); unique indexes are renamed.
- Reversed journals get status `reversed`; `GET journals?status=` is validated.
- Balances and reports read `acc_daily_balances` (rebuild after raw SQL imports).
- MySQL / PostgreSQL CHECK constraint and triggers refuse raw changes to posted journals (needs TRIGGER privilege).
- Structural fields of accounts / categories with postings are locked (409); category hierarchy validated (422).
- 4.x flat seeders insert missing rows only (`accounting.seeding.sync` to reset).
- Month close/reopen state errors are `PeriodStateException` (409) instead of a generic exception.
- Cache flush and events after commit; additive JSON keys on journals and lines.
- Reusing an idempotency key with a different payload is 409 `IDEMPOTENCY_KEY_REUSED`.
- Reserved `source_type` values refused on mapped journals; closing journals only undone by reopen-year.
- Journal status lifecycle enforced (created as draft; draft -> posted -> reversed); `ReportService::applyBalances()` static.

### Added
- Explicit account classification columns (`account_type`, `normal_balance`, `is_contra`, `current_class`,
  `cash_flow_activity`, `cash_flow_tag`, `expense_function`, `expense_nature`, `oci_recycle`, `fiscal_treatment`,
  `fiscal_line`, `psak118_category`, `sak_tiers`, `template_key`) and account hierarchy via `parent_id`;
  non-destructive backfill for 4.x data.
- CoA templates for industry (dagang, jasa, manufaktur) x entity (PT, CV, UD, koperasi) x tier (SAK Indonesia,
  SAK EP, SAK EMKM), Indonesian and English (`lang/`), `accounting:coa:seed`, `AccountingSeeder::withOptions()`.
- Account roles with entity / branch / counterparty / product overrides (`AccountRoleService`,
  `Contracts\AccountRoleResolver`, `GET/PUT account-roles`); service lines reference roles.
- Services `PURCHASE_CASH_VAT`, `PURCHASE_CREDIT_VAT`; `STOCK_TRANSFER` mapping lines; separate cash and bank roles.
- SAK statements (`StatementService`, `statements/*`): Laporan Posisi Keuangan, Laporan Laba Rugi dan Penghasilan
  Komprehensif Lain, Laporan Perubahan Ekuitas, Laporan Arus Kas (indirect and direct), Neraca Saldo, Buku Besar
  (paginated, running balance), Jurnal Umum; comparative column; per-tier statement set; JSON and CSV.
- `accounting:coa:migrate --map=file.csv` and the 4.x seed map `database/seeders/data/coa/legacy-4x-map.csv`.
- Optional income summary (Ikhtisar Laba Rugi) in the year-end close (`accounting.closing.use_income_summary`).
- `docs/coa.md`.
- Column tenancy mode (`tenancy.mode = column`): `tenant_id` on every table, global scope from `TenantResolver`,
  fail closed (`TenantRequiredException`); `--tenant=` on every command.
- Journal dimensions (entity, branch, project, cost centre, counterparty) and multi-currency lines (currency code,
  exchange rate, foreign amounts); reports and statements filter by entity / branch / project / cost centre.
- `acc_daily_balances` maintained on post / reverse, read by balances, reports and statements;
  `accounting:rebuild-balances`.
- Journal lifecycle: drafts (`post: false`), `PUT` / `DELETE journals/{id}` for drafts, `POST journals/{id}/post`,
  `POST journals/mapped`, `Contracts\JournalApprovalGate`, reversal `date` (original, today, next_open_period, Y-m-d),
  idempotency over HTTP (`idempotency_key` or `Idempotency-Key`).
- Month close API: `GET periods`, `POST periods/{year}/{month}/close` (hard or `mode=soft`), `.../reopen`,
  `accounting:close-month`; soft close with `Accounting.Periods.PostSoftClosed`.
- Events after commit: `JournalPosted`, `JournalReversed`, `PeriodClosed`, `PeriodReopened`, `YearClosed`, `YearReopened`.
- `acc_audit_logs` for master data, roles, periods and year closings; `GET audit-logs`.
- MySQL / PostgreSQL ledger guards (`Support\LedgerDatabaseGuards`); CI on SQLite, MySQL 8.4 and PostgreSQL 16.
- `lang/{id,en}` messages, enum and dimension labels (`ACCOUNTING_LOCALE`, publish tag `accounting-lang`).

- Tax (G3): date-effective `acc_tax_codes` (PPN schemes incl. DPP Nilai Lain 11/12, PPnBM, PPh 21 TER A/B/C, daily,
  Pasal 17 last masa, non-employee, PPh 22, PPh 23, PPh 4(2), PPh 15, PPh 26, PPh 25, PPh Badan with Pasal 31E;
  Coretax object codes, faktur kode transaksi, GL roles) seeded insert-missing; `acc_journal_tax_lines` written by
  `journalByMapping()` from `items[].tax_lines` (NPWP/NIK/NITKU/faktur/masa validation, PPN credit window);
  `Accounting::tax()` calculator, `Accounting::taxPosting()` templates (`TAX_*` services), `Accounting::taxReports()`
  (PPN masa, PPh masa, bupot register, fiscal reconciliation, tax calendar); `tax-codes` CRUD with versioning and
  `tax/reports/*` endpoints (JSON, CSV with Indonesian headers); permissions `Accounting.TaxCodes.*`,
  `Accounting.TaxReports.*`; config `tax`; account `110709` and roles `pph24_dibayar_di_muka`, `pph_lebih_bayar`;
  `docs/tax.md`.
- `JournalService::reverse($id, $reason, $date = null, $options = [])` (and `POST journals/{id}/reverse` `tax_document`) mirrors the
  journal's tax lines in the reversal masa (negated pembatalan copy, or a nota retur for PPN faktur lines).
- `ppnNetting` / `currentIncomeTax` recompute on every call (409 `TAX_NETTING_OUTDATED` with the delta when the posted
  journal is stale; versioned key after a reversal); draft create/update carry `tax_lines` (409 `TAX_LINES_REQUIRED`).

### Fixed
- A year-end closing journal could be reversed through the journal API (bypassing reopen-year).
- A caller-chosen `source_type` `YEAR_END_CLOSING` hid revenue from profit and loss.
- 4.x reversed journals are marked `reversed` by migration `2026_12_30_000025`.
- Journal search no longer escapes the status / date filters (OR conditions grouped).
- Balance queries use plain date ranges (no `strftime` / `YEAR()` on `trx_date`).
- The last day of a range is included on SQLite, where dates are stored with a time part.
- Re-posting an already posted journal in a closed month returns it instead of failing.
- Journal posting no longer writes debug log lines; `STOCK_TRANSFER` has mapping lines in the 4.x seed data.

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
