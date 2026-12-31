# Upgrade guide

## From 5.3 to 5.4

No breaking change to the PHP API or the routes. Steps:

1. `composer require elgibor-solution/laravel-accounting:^5.4`.
2. `php artisan migrate` and, per tenant, `tenants:migrate` / `--tenant=`: nullable
   `acc_bank_statement_lines.original_hash` (rerun-safe, prefix-safe). Until a tenant is migrated, statement line
   corrections work but do not keep the original import hash (re-importing the original row would add it again).
3. `php artisan accounting:install` (rerunnable) syncs `Accounting.BankReconciliations.Update`. A published
   `config/accounting.php` replaces the `permissions` block as a whole: add `'update' =>
   'Accounting.BankReconciliations.Update'` under `permissions.bank_reconciliations` or the new statement line /
   balance routes deny (fail closed). `GET statements/category-tree` uses the existing `Accounting.Reports.View`
   (+ `Accounting.Reports.Export` for csv/xlsx/pdf).

Behaviour notes:
- New only: existing reconciliation calls, statement shapes and refusals are unchanged. From toko-bengkel: editing
  or deleting a `reconciliation_bank_statements` row of a draft session -> `updateLine()` / `deleteLine()` (unmatch
  first); its `end_external_balance` -> `updateStatementBalance()`; category balance screens -> `categoryTree()`.

## From 5.2 to 5.3

No breaking change to the PHP API or the routes. Steps:

1. `composer require elgibor-solution/laravel-accounting:^5.3`.
2. `php artisan migrate` and, per tenant, `tenants:migrate` / `--tenant=`: `acc_bank_reconciliation_reopen_histories`
   (per tenant, rerun-safe, honours `table_prefix` and the connection prefix). Until a tenant is migrated, reopening a
   bank reconciliation there is refused (409 `ACCOUNTING_SUBLEDGER_STATE`); nothing else needs the table. Also
   indexes `acc_bank_match_lines.journal_entry_detail_id` unless an index starting with that column exists already:
   an app that created its own (toko-bengkel's `CREATE INDEX IF NOT EXISTS`) keeps it and may drop its migration.
3. `php artisan accounting:install` (rerunnable) syncs `Accounting.BankReconciliations.Reopen`. A published
   `config/accounting.php` replaces the `permissions` block as a whole: add `'reopen' =>
   'Accounting.BankReconciliations.Reopen'` under `permissions.bank_reconciliations` or the reopen route denies (fail
   closed).

Behaviour notes:
- `BankReconciliationService::accounts()` now asks `Contracts\ReconcilableAccountPolicy` (default: same rule as 5.1).
  A subclass overriding `accounts()` keeps working.
- `posted_by`, subledger `created_by` / `closed_by` and audit `user_id` come from `Support\ActingUser::key()`: the
  `Accounting::actingAs()` key inside its callback, else `auth()->id()` as before. Period close/reopen and closing
  runs given no user record the `actingAs()` key; outside it they stay null as before. `reopenYear($year, $userId)`
  now uses `$userId` as `posted_by` of the reversal journals; `BudgetService::approve($id)` without a user records
  the acting user (`auth()->id()`) as `approved_by` instead of null.
- New refusal: `create()` of a later session while an earlier session of the same account was reopened and is still
  open (409 `ACCOUNTING_BANK_RECONCILIATION_EARLIER_REOPENED`). Merely open earlier sessions are not affected.
- From toko-bengkel: reopening a completed `reconciliation_sessions` row -> `reopen($sessionId, $reason)`; its
  history -> `acc_bank_reconciliation_reopen_histories`. Jobs that set `posted_by` by hand -> `Accounting::actingAs()`.

## From 5.2.x to 5.2.2 (forks / legacy installs)

No API change. `php artisan migrate` (and `tenants:migrate`) as usual; two upgrade cases now stop or warn instead of
failing or losing data:

- **`posted_by` / `closed_by` holding user names** (`acc_journal_entries`, `acc_fiscal_periods`, `acc_monthly_balances`):
  migration `2026_12_25_000012` keeps such a column wide and logs `kept <table>.<column> wide`. New rows store the
  user key. To narrow it to `string(36)`, map the old values to user keys (or shorten them), delete the
  `2026_12_25_000012_harden_acc_ledger_constraints` row from `migrations` (per tenant database under
  `tenants:migrate`), and migrate again. `migrate --pretend` skips this data check and shows the narrowing SQL.
- **Already ran 000012 on 5.2.0 / 5.2.1?** It is recorded as ran, so 5.2.2 does not revisit it. On pgsql / strict
  MySQL a long value made it fail (it reruns now with the fix). On **non-strict MySQL** it succeeded and silently
  truncated `posted_by` / `closed_by` to 36 characters: if the full names matter, restore those columns from a
  backup taken before the 5.2 upgrade (join on `id`).
- **An existing `acc_closing_runs` / `acc_closing_run_items` table of a different shape** (a fork's own): migration
  `2027_01_02_700001` throws `... already exists ... is not the laravel-accounting closing-runs table (missing
  columns: ...)`. Back it up, rename or drop it, and migrate again. Nothing is dropped automatically.

## From 5.1 to 5.2

No breaking change to the PHP API or the routes (existing signatures unchanged). Steps:

1. `composer require elgibor-solution/laravel-accounting:^5.2`.
2. `php artisan migrate` (central) and, per tenant, `tenants:migrate` / `--tenant=`: `acc_period_reopen_histories` (per
   tenant) and `acc_closing_runs` / `acc_closing_run_items` (central connection only; skipped while a stancl tenant is
   initialized). Connection tenancy without stancl's `tenancy.database.central_connection`: set
   `ACCOUNTING_CLOSING_RUNS_CONNECTION` before migrating. All rerun-safe. Reopening a month in a tenant that is not migrated
   yet still works, but no history row is kept (a warning is logged): migrate every tenant before relying on it.
3. `php artisan accounting:install` (rerunnable) syncs the new permissions `Accounting.ClosingRuns.{View,Create,Retry}`.
   A published `config/accounting.php` replaces the `permissions` block as a whole: copy the new
   `permissions.closing_runs` keys or the closing-run routes deny (fail closed). The top-level `closing_runs` settings
   block is merged from the package default when absent.
4. Optional: queue settings `ACCOUNTING_CLOSING_RUNS_QUEUE_CONNECTION` / `ACCOUNTING_CLOSING_RUNS_QUEUE` for the
   per-tenant jobs; a worker must run unless you use `--sync`.

Behaviour notes:
- `ClosingService::reopenMonth($year, $month, $userId = null)` keeps its signature and records a history row without a
  reason; the new `reopenMonthWithReason($year, $month, $userId = null, ?string $reason = null)` adds the reason (the API
  and `accounting:close-month --reopen` use it when a reason is given; without one they, and
  `reopenMonthWithReason()` itself, call `reopenMonth()`, so a subclass override of it keeps running).
- `JournalService` calls tagged `Contracts\JournalGuard`s; with none registered nothing changes.
- The doctor reports one more finding (`closing_runs`), `ok` unless a closing run has failed tenants or tenants stuck
  in `running` longer than `closing_runs.stale_after_minutes`.
- From the toko-bengkel fork (`dev-chore/package-stabilization`): `CloseTenantMonthJob` / closing runs ->
  `ClosingRunService` + `accounting:close-run`; `BeforeApiHook` reconciliation lock on `journals.reverse` ->
  a `JournalGuard` (`docs/closing-runs.md`); app reopen history -> `acc_period_reopen_histories` (per tenant).

Combined (cross-tenant) reports (G7a), [docs/consolidated-reports.md](docs/consolidated-reports.md):

1. `composer require elgibor-solution/laravel-accounting:^5.2`. No migration for these reports.
2. Published `config/accounting.php`: the `consolidation` block falls back to the defaults (no tenant visible = the
   `consolidated/*` and `summary/*` routes answer 403); set `consolidation.tenants` (list or `'*'`) or bind
   `Contracts\ConsolidationScope`. Add `consolidated_reports` (`view`, `export`) to your `permissions` block (it
   replaces the package's as a whole; missing = deny), then rerun `accounting:install` to sync
   `Accounting.ConsolidatedReports.View` / `.Export`.
3. Connection tenancy needs stancl/tenancy (`tenancy.tenant_model`) or your own `Contracts\TenantRunner`.
4. Apps on the fork branch `chore/package-stabilization` (`TenantReportRunner`, `ConsolidatedReportService`,
   `ProfitLossSummaryService`): map the calls with the table at the end of the doc; the KPI no longer needs
   `profit_loss_summary` account/category mappings (classification comes from `account_type`). Reports are labelled
   "Gabungan" (no eliminations), not "konsolidasi".

Bring your own chart (G7c): new commands only, no migration, no new permission.

1. Nothing to do for existing installs: `accounting:install` keeps seeding the template (`--chart=template` is the
   default). Apps that adopt the package with their own chart run `accounting:install --chart=none`, then
   `accounting:coa:import`, `accounting:roles:map` and `accounting:doctor` ([docs/coa.md](docs/coa.md#bring-your-own-chart-accountingcoaimport-52)).
2. New messages live in `lang/{id,en}/adoption.php` and `integration.doctor.roles_required.empty_chart`; published
   `lang/vendor/accounting` overrides keep working (missing keys fall back to the package).

## From 5.1.x to 5.1.2

No PHP API change. **Behaviour change for database-per-tenant apps (stancl/tenancy, `tenancy.mode=connection`):**
`accounting:install` no longer runs the central `php artisan migrate` (it created `acc_*` tables in the central
database). It runs `tenants:migrate --path=<package migrations> --realpath` instead: with `--tenants` (every tenant)
or `--tenant=<id>` (that tenant), or after a confirmation when interactive; `--no-interaction` without those only
prints the command (deploy scripts: add `--tenants`). A failing `tenants:migrate` stops the install (exit 1). Without
`--tenant=` the doctor is skipped (run `accounting:doctor --tenant=<id>`). Pass `--central` to keep migrating the
central database too, `--no-migrate` to run no migration. Apps without stancl and column mode are unchanged.

Optional: set `ACCOUNTING_MIGRATIONS_AUTOLOAD=false` (config `accounting.migrations.autoload`) so the central
`migrate` stops listing the package migrations as pending; see `docs/adoption.md` section 9. Central `acc_*` tables
created by an earlier install are not used in connection tenancy with stancl; drop them after checking they are empty.

## From 5.0 to 5.1

No breaking change to the PHP API. Steps, in this order (per tenant: `--tenant=` / `tenants:migrate`):

1. `composer require elgibor-solution/laravel-accounting:^5.1`. Optional, only for `format=xlsx|pdf` and
   `accounting:export`: `composer require phpoffice/phpspreadsheet dompdf/dompdf` (without them those formats answer
   501 `EXPORT_LIBRARY_MISSING`; CSV and JSON are unaffected).
2. `php artisan migrate`: subledger tables (`acc_open_items`, `acc_open_item_allocations`, `acc_bank_reconciliations`,
   `acc_bank_statement_lines`, `acc_bank_matches`, `acc_bank_match_lines`), fixed assets (`acc_fixed_asset_categories`,
   `acc_fixed_assets`, `acc_fixed_asset_depreciations`), budgets (`acc_budgets`, `acc_budget_lines`),
   `acc_exchange_rates` (master connection, like `acc_tax_codes`) and the nullable column `acc_accounts.is_monetary`
   (null = derived from `cash_flow_tag`). All rerun-safe.
3. `php artisan accounting:install` (rerunnable): inserts the new template accounts 7110 / 7111 (laba/rugi selisih
   kurs direalisasi / belum direalisasi) and the new roles `laba_rugi_selisih_kurs_direalisasi`,
   `laba_rugi_selisih_kurs_belum_direalisasi`, `aset_takberwujud`, `akumulasi_amortisasi` (insert-missing; edited
   accounts are kept), syncs the new permissions, and backfills AR/AP open items (step 4). `accounting:coa:seed`
   inserts the same accounts and roles (insert-missing) without the permissions and the backfill. 4.x-numbered charts
   (both refuse to add the template): `accounting:coa:migrate --map=...` inserts 7110 / 7111 and maps the two FX roles;
   it has no intangible accounts, so map `aset_takberwujud` / `akumulasi_amortisasi` yourself (`PUT account-roles/{role}`).
4. Open-item backfill: every posted line on a `piutang_usaha` / `utang_usaha` account gets an open item, settled by
   document reference. Cost: about 7 ms per journal on SQLite (a million journals is hours), so `accounting:install`
   runs it only up to `accounting.subledger.install_backfill_limit` pending journals (default 5000) and otherwise
   prints the command; `--skip-backfill` skips it. Run `php artisan accounting:open-items:backfill [--from= --to=
   --dry-run]` off-hours: it works a month at a time with one transaction per 200 journals and is resumable (a rerun
   only does what is missing). Until it ran, the doctor check `subledger_control` warns.

Published `config/accounting.php`:

- New blocks fall back to the package defaults when missing; copy them only to change them: `subledger`,
  `bank_reconciliation`, `fixed_assets`, `fx`, `exports`.
- `exports.taxpayer` (name, NPWP, NITKU) heads the Coretax XML and XLSX/PDF exports. Multi-tenant apps must set
  `exports.tenants` (tenant key => taxpayer) or bind `Contracts\TaxExportDataProvider`: with tenancy on, the global
  taxpayer is never used (fail closed), so one tenant's NPWP never lands on another's export.
- The `permissions` block replaces the package's as a whole: add the keys `receivables`, `payables`, `open_items`,
  `bank_reconciliations`, `fixed_assets`, `budgets`, `exchange_rates`, `fx` (copy them from the package config), else
  those routes deny (fail closed). Then rerun `accounting:install` to sync them.

Reserved source types: `FX_REVALUATION` and `FX_REVALUATION_REVERSAL` join `JournalService::RESERVED_SOURCE_TYPES`.
A caller posting with either `source_type` is now refused (422 on `source_type`); only `FxRevaluationService` writes
them. Rename such app source types before upgrading.

## From 4.x to 5.0

One procedure for every 5.0 change (chart of accounts, ledger core, tax, integration). Requirements are unchanged:
PHP ^8.3 with `ext-bcmath`, Laravel 12 or 13, `elgibor-solution/laravel-support` ^1.1.

### Procedure

1. **Back up** the database. The migrations are non-destructive and re-runnable, but one of them backfills a table from
   every posted journal and another refuses to run on invalid lines (step 3).
2. `composer require elgibor-solution/laravel-accounting:^5.0`. If you published `config/accounting.php`, diff it with
   the package config: new blocks `tenancy`, `dimensions`, `currency`, `daily_balances`, `integrity`, `seeding`,
   `coa`, `roles`, `tax`, `opening_balance`, `legacy_sources`, `statements` and new `permissions` keys; `cash_flow` is
   removed.
3. **MySQL / PostgreSQL:** the guard migration adds a CHECK constraint and triggers. With binary logging, MySQL needs
   the TRIGGER privilege plus SUPER or `log_bin_trust_function_creators=1`; if you cannot grant it, set
   `ACCOUNTING_DATABASE_GUARDS=false` before migrating. Lines with a negative amount or both debit and credit stop the
   migration with their count: fix them first.
4. `php artisan migrate` (stancl/tenancy: also `php artisan tenants:migrate`). What runs, in order:
   - account attribute columns (`account_type`, `normal_balance`, `is_contra`, `current_class`, `cash_flow_activity`,
     `cash_flow_tag`, `expense_function`, `expense_nature`, `oci_recycle`, `fiscal_treatment`, `fiscal_line`,
     `psak118_category`, `sak_tiers`, `template_key`) and `acc_account_categories.account_defaults`, filled for
     existing accounts from their category lineage (nothing renumbered or renamed);
   - `acc_account_roles` and `acc_service_accounts.role_key`;
   - `tenant_id` (`''`) on every table, every unique key becomes `(tenant_id, ...)` (indexes renamed
     `{table}_tenant_{column}_unique`);
   - journal dimensions (`entity_id`, `branch_id`; line `project_id`, `cost_center_id`, `counterparty_type`,
     `counterparty_id`, `currency_code`, `exchange_rate`, `debit_foreign`, `credit_foreign`) and
     `acc_journal_entries.idempotency_hash`;
   - `acc_daily_balances`, **backfilled from every posted journal** (one pass per month; allow time on a big ledger);
   - `acc_audit_logs`; `soft_closed_at` / `soft_closed_by` on `acc_fiscal_periods`;
   - the MySQL / PostgreSQL guards (step 3);
   - journals that have a reversal are marked `reversed`;
   - `acc_tax_codes` (master connection) and `acc_journal_tax_lines` (transaction connection), both with `tenant_id`;
     on MySQL / PostgreSQL the guards are reinstalled so posted tax lines are frozen too (except filling a null
     document number / date). Tax code changes are audited.
5. **Classify the chart and map roles.** For the 4.x seed chart:

   ```bash
   php artisan accounting:coa:migrate --map=database/seeders/data/coa/legacy-4x-map.csv --dry-run
   php artisan accounting:coa:migrate --map=database/seeders/data/coa/legacy-4x-map.csv
   # SAK EMKM: --tier=sak_emkm --map=database/seeders/data/coa/legacy-4x-map-emkm.csv
   ```

   A relative `--map` path that does not exist in the app falls back to the package directory, so the shipped maps
   resolve from the app root (5.0.1+); on 5.0.0 pass
   `vendor/elgibor-solution/laravel-accounting/database/seeders/data/coa/legacy-4x-map.csv` (or `-emkm.csv`).

   For a customised chart copy the CSV and edit it (columns in
   [docs/coa.md](docs/coa.md#migrating-a-4x-chart-accountingcoamigrate)). Renamed or custom accounts are not
   reclassified by name: check contra revenue and accumulated depreciation in the `--dry-run` table. Then make sure
   `GET account-roles` shows `missing_required` empty and map `saldo_laba` (year-end close needs it once any template
   account exists).

   The shipped maps also **rename the 4.x seed accounts whose names 5.0 no longer uses** (decision: SAK terms). A
   rename applies only while the account still has its 4.x name (`current_name` column), so customised and English
   names are kept; clear the `name` cell to skip one. Renames are audited.

   | Code | 4.x name | 5.0 name |
   |---|---|---|
   | 1060 | Pajak Dibayar Dimuka | Pajak Dibayar di Muka |
   | 1301 | Beban Dibayar Dimuka | Beban Dibayar di Muka |
   | 2000 / 2001 / 2010 / 2030 / 2040 | Hutang Dagang / Hutang Usaha / Hutang Pajak / Hutang Operasional / Hutang Jangka Pendek | Utang ... |
   | 2200 / 2210 / 2220 | Hutang Bank / Hutang Leasing / Hutang Jangka Panjang | Utang ... |
   | 3000 | Modal Pemilik | Modal Disetor (PT may prefer Modal Saham; UD may keep Modal Pemilik) |
   | 3101 | Laba Ditahan | Saldo Laba |
   | 5000 / 5001 | Harga Pokok Penjualan | Beban Pokok Penjualan |

   `coa:migrate` also renames the 4.x seed **categories** still carrying their 4.x name (same guard: only while the
   name is unchanged; audited), so `GET categories` and the deprecated reports' `category_path` use SAK terms:

   | Category code | 4.x name | 5.0 name |
   |---|---|---|
   | LIABILITY | Kewajiban | Liabilitas |
   | CURRENT_LIABILITY | Kewajiban Lancar | Liabilitas Lancar |
   | LONG_TERM_LIABILITY | Kewajiban Jangka Panjang | Liabilitas Jangka Panjang |
   | COST_OF_GOODS_SOLD | Harga Pokok Penjualan | Beban Pokok Penjualan |
   | PREPAID_EXPENSE | Beban Dibayar Dimuka | Beban Dibayar di Muka |

   The English 4.x category seed has no banned terms and is left alone.

   `coa:migrate` also **adds the template accounts the `TAX_*` roles need** and a 4.x chart lacks (PPh 21/22/23/24/25/29,
   PPN kurang/lebih bayar, PPN dipungut, PPnBM, BPJS, deferred and current income tax: 17 accounts on the 4.x seed) and
   maps those roles. It only inserts (audited), never changes existing accounts; when a template code is already used
   by a different account, that role is reported and left for you to map with the `roles` column.
6. `php artisan accounting:install --no-interaction` (column mode: `--tenant=<id>` per tenant). It is insert-missing:
   it seeds the tax codes, leaves a 4.x chart alone (no template accounts mixed in), syncs the permissions when
   laravel-authentication is installed and runs the doctor.
   **4.x chart and tax:** `accounting:coa:seed` refuses a 4.x chart, so the `TAX_*` services come from
   `accounting:install`, which adds only those services (new codes, no template accounts) with their lines on account
   roles. They post only once the tax roles point at your accounts: list them in the `roles` column of the
   `accounting:coa:migrate` CSV (`ppn_keluaran`, `ppn_masukan`, `piutang_usaha`, `pendapatan_penjualan`, `utang_pph23`,
   `pph24_dibayar_di_muka`, `pph_lebih_bayar`, ...) or set them with `PUT account-roles/{role}` (with the shipped map,
   step 5 already did it). `accounting:install` also adds the template lines to a service that has none (4.x
   `STOCK_TRANSFER`). The doctor check `tax_services` warns with the exact missing services or unmapped roles until
   this is done; after migrate -> coa:migrate (shipped map) -> install the doctor reports no warnings.
7. **Permissions.** New: `Accounting.Journals.{Edit,Delete,Post}`, `Accounting.Periods.{View,Close,Reopen,PostSoftClosed}`,
   `Accounting.AuditLogs.View`, `Accounting.Reports.Export`, `Accounting.Roles.{View,Edit}`,
   `Accounting.TaxCodes.{View,Create,Edit}`, `Accounting.TaxReports.{View,Export}`,
   `Accounting.OpeningBalances.Create`. Step 6 creates them with laravel-authentication; otherwise define Gates.
8. `MONTH_END_CLOSING` stays in `acc_services`; month closing posts no journal, so deactivate it
   (`PATCH services/{id}/toggle-status`) unless you post through it yourself.
9. `php artisan accounting:doctor` until it exits 0. If you write ledger rows with raw SQL anywhere, stop (use
   `JournalService`) or run `php artisan accounting:rebuild-balances` after each such write.
10. Optional: column tenancy (`ACCOUNTING_TENANCY_MODE=column`; `connection` behaves as 4.x). To move a shared
    database, fill `tenant_id` on every package table for each tenant's rows, switch the mode, then run
    `php artisan accounting:rebuild-balances` (no `--tenant` = all tenants).

### Breaking changes

Chart of accounts and roles:

- `AccountingSeeder` installs the 5.0 template (codes `1`, `11`, `110101`, ...) instead of the 4.x flat seed and refuses
  a 4.x chart (`AccountingConfigurationException`) unless `withOptions(['allow_legacy' => true])` / `--allow-legacy`.
  The 4.x seeders (`AccountCategorySeeder`, `AccountSeeder`, `ServiceSeeder`, `ServiceAccountSeeder`,
  `ReportMappingSeeder`) remain, deprecated, and insert missing rows only (`accounting.seeding.sync = true` resets).
- `Account` validates on every save (type vs category element, normal balance vs type, attributes per type, `parent_id`
  a non-postable header of the same element): `ValidationException` (422).
- Config `cash_flow` removed; the cash flow reads `cash_flow_tag` / `cash_flow_activity` per account.
- `Support\ServiceAccountTemplateRegistry` removed (template data in `database/seeders/data/coa/services.php`).
- `MONTH_END_CLOSING` no longer seeded or in `ServiceCatalog::closing()` (enum case deprecated). VAT service names no
  longer contain "11%".
- 4.x seed data uses SAK terms (`Liabilitas`, `Beban Pokok Penjualan`, `Saldo Laba`, `Utang`, `Dibayar di Muka`); only
  fresh seeds, existing rows are not renamed.
- Year-end close posts into the `saldo_laba` role. `closing.retained_earnings_account` defaults to null and is only used
  on a chart without template accounts (null = `3101`); otherwise an unmapped `saldo_laba` fails the close (500
  `ACCOUNTING_MISCONFIGURED`). Required roles cannot be unmapped.
- `journalByMapping()`: a non-dynamic line still on its role default takes a scoped role override for the payload's
  `entity_id`, `branch_id`, `counterparty_id`, `product_id`. Without overrides nothing changes.
- `PUT services/{id}` only updates that service's mappings (another service's mapping id is 404).
- Structural fields of an account with posted journals (`category_id`, `parent_id`, `account_type`, `normal_balance`,
  `is_contra`, `current_class`, `cash_flow_activity`, `cash_flow_tag`) and `type` / `parent_id` of a used category are
  locked (409 `ACCOUNTING_STRUCTURE_LOCKED`); an empty value may only be filled with its category default.
  Reclassify with `accounting:coa:migrate`. Category parents cannot form a cycle and must share the type (422).

Ledger:

- A reversed journal gets status `reversed` (4.x left it `posted`); both stay in balances. `GET journals?status=posted`
  no longer lists reversed originals; unknown `status` values are 422.
- `JournalEntry` is created as `draft` and moves draft -> posted -> reversed only (`JournalImmutableException`,
  refused by the triggers otherwise).
- Balances and reports read `acc_daily_balances`; raw SQL ledger writes need `accounting:rebuild-balances`.
- MySQL / PostgreSQL refuse raw `UPDATE` / `DELETE` of posted journals and lines, and negative or two-sided lines.
- Reusing an idempotency key with a different payload is 409 `IDEMPOTENCY_KEY_REUSED` (4.x returned the first journal
  silently); keys stored before 5.0 have no hash and still replay. `POST journals` answers 200 (not 201) on a repeat.
- Reserved `source_type` values (`YEAR_END_CLOSING`, `MANUAL_JOURNAL`, `OPENING_BALANCE`, `LEGACY_IMPORT`) are refused
  from callers (422 / `InvalidJournalLineException`). `journalManual()` now stores a caller's `source_type` /
  `source_id` (4.x ignored them and always wrote `MANUAL_JOURNAL`); a reserved type other than `MANUAL_JOURNAL` is a
  `ValidationException`.
- Year-end closing journals cannot be reversed with `reverse()` (409 `JOURNAL_NOT_REVERSIBLE`); use `reopenYear()`.
- Month close of a closed month / reopen of an open month: `PeriodStateException` (409 `ACCOUNTING_PERIOD_STATE`)
  instead of a generic exception.
- Cache flushes and the new events run after commit.
- `JournalService::reverse($journalId, string $reason, $date = null, array $options = [])`: subclasses overriding
  `reverse()` must accept the new arguments. Reversals copy dimensions and the original's tax lines.
- `ReportService::applyBalances()` (protected) is static.
- Year-end close posts one closing journal per entity (and per branch when `accounting.dimensions.branch` is on),
  each with its `entity_id` / `branch_id`, into the `saldo_laba` account resolved for it (map per-entity overrides
  with `PUT account-roles/saldo_laba` and a scope). `FiscalYearClosing.journal_entry_id` points at the first one;
  `ClosingService::closingJournals($year)` returns all. A year closed by 4.x or an earlier 5.0 pre-release with
  several entities: `reopenYear()` then `closeYear()` (the doctor check `closed_year_profit_loss` lists such years).
  Project / cost-centre (line) dimensions are not closed separately: P&L by project is a period report.
- Opening balance journals (`OPENING_BALANCE`) are saldo awal in the cash flow, changes in equity, trial balance and
  general ledger of a period that contains their date (4.x and earlier 5.0 builds showed them as period activity).
- Reversing a journal that has tax lines without `date` uses `original` (period open) or `next_open_period` instead
  of today; pass `date: 'today'` for the old behaviour.
- New JSON keys on accounts, categories, journals and lines (additive). Messages are Indonesian by default
  (`ACCOUNTING_LOCALE=en` reproduces the 4.x English texts), including the 4.x journal / closing errors ("Journal is not balanced ...",
  "All 12 months ...", mapping key errors) and default exception messages: code that matched message text should
  match the exception class or the HTTP `error_code` instead. New closing and reversal journal descriptions follow
  `accounting.default_language` (default `id`: "Jurnal penutup tahun buku 2025", "Jurnal balik JV/...").

Tax:

- An item key `tax_lines` sent to `journalByMapping()` / `POST journals/mapped` was ignored; it is now validated and
  stored (an invalid entry rejects the journal with 422).

Integration:

- `accounting:install` now migrates, seeds and runs the doctor (4.x only published the config); it returns the
  doctor's exit code. Scripts that called it before their own `migrate` keep working (both are idempotent).

Not breaking: the 4.x `reports/*` endpoints keep their responses (deprecated in favour of `statements/*`). Their trial
balance and general ledger keep the 4.x shape and do **not** apply the 5.0 opening-balance rule (an `OPENING_BALANCE`
journal inside the period shows as a movement there, not as opening balance); only `reports/cash-flow` does. Use
`statements/trial-balance` and `statements/general-ledger` (Neraca Saldo, Buku Besar) for figures that treat the cut-over
opening balance as saldo awal.

## From 3.x to 4.0

Requires elgibor-solution/laravel-support ^1.1, PHP ^8.3, Laravel 12 or 13.

### Config

`route` is renamed to `routes` (same keys and env vars; defaults keep every URL, route name and middleware):

```diff
- 'route' => [
+ 'routes' => [
      'enabled' => env('ACCOUNTING_ROUTES_ENABLED', true),
      'prefix' => 'api/accounting',
      'middleware' => ['api', 'auth:api'],
      'authorize' => env('ACCOUNTING_ROUTES_AUTHORIZE', true),
  ],
```

The `tenancy` block and the `ACCOUNTING_TENANCY_REQUIRE_GATE` env var are removed (tenancy is configured once in
`config/elgibor.php`, see below):

```diff
- 'tenancy' => [
-     'gate' => 'accounting-tenant-access',
-     'require_gate' => env('ACCOUNTING_TENANCY_REQUIRE_GATE', true),
- ],
+ 'removed_env' => ElgiborSolution\Support\Config\LegacyConfig::env(['ACCOUNTING_TENANCY_REQUIRE_GATE']),
```

Republish (`php artisan accounting:install --force`) or edit your `config/accounting.php`. Customized removed keys
(`route.*` with values other than the new `routes.*` ones, `tenancy.gate` other than `accounting-tenant-access`,
`tenancy.require_gate` false) and a set `ACCOUNTING_TENANCY_REQUIRE_GATE` throw `LegacyConfigException` until they
are moved (HTTP, queue workers, scheduled commands, `route:cache`, `config:cache`, `migrate`); only maintenance commands
(`package:discover`, `vendor:publish`, `config:clear`, `accounting:install`, ...) warn. An untouched 3.x file is inert.
Such a kept block has no `mode`: the package then runs in `connection` mode (as 4.x), `accounting:install` uses
`connection`, and `accounting:doctor` warns until `'mode' => env('ACCOUNTING_TENANCY_MODE', 'connection')` is added.
A config whose `routes` array has no `prefix` throws as well (no route table is cached without the package routes).

### Tenancy

The tenant named by `{tenantId}` / `X-Tenant` is resolved through laravel-support's `TenantResolver` (only on the
package routes), looked up with stancl/tenancy (404 when unknown, as before), then authorized with **one Gate shared
by all Elgibor packages** that receives the tenant key **string** (not the model):

```diff
- Gate::define('accounting-tenant-access', fn ($user, $tenant) => $user->tenants()->whereKey($tenant->getKey())->exists());
+ Gate::define('elgibor.tenant-access', fn ($user, string $tenantId) => $user->tenants()->whereKey($tenantId)->exists());
```

- Without the Gate, the user's tenant attribute decides (`ELGIBOR_TENANT_USER_ATTRIBUTE`, default `tenant_id`, must
  equal the tenant key). 3.x denied every tenant request without its gate; `require_gate => false` (any user, any
  tenant) no longer exists.
- An `accounting-tenant-access` Gate is no longer consulted. Rename it to `elgibor.tenant-access`: while the old Gate
  is defined and the new one is not, every request naming a tenant fails with `LegacyConfigException` (500).
- Route segment and `X-Tenant` naming different tenants is now 403 (3.x used the route segment).
- Requests without an authenticated user (relaxed middleware) may name a tenant only when your own service-auth
  middleware sets the request attribute `elgibor.trusted_tenant` to the same key.
- Cache tags use the tenant key (`getTenantKey()`) of the initialized tenant.
- Your own routes to the accounting controllers (`routes.enabled => false`) must be marked, or `{tenantId}` / `X-Tenant`
  are not read; a route that passes `{tenantId}` without the marker fails with `LegacyConfigException` instead of using
  the central database:

  ```diff
- Route::middleware(['api', 'auth:api'])->prefix('custom')->group(fn () => ...);
+ Route::group(PackageRoutes::marker('accounting') + ['middleware' => ['api', 'auth:api'], 'prefix' => 'custom'], fn () => ...);
  ```

  (`ElgiborSolution\Support\Http\PackageRoutes`). Keep `elgibor.tenancy.route_parameter` = `tenantId` (the package's
  route segment); another value makes tenant routes fail the same way.
- `accounting:close-year --tenant` is unchanged.

### Exceptions

`ESolution\LaravelAccounting\Exceptions\AccountingPeriodLockedException` (deprecated since 2.x) is removed:

```diff
- } catch (AccountingPeriodLockedException $e) {
+ } catch (PeriodLockedException $e) {
```

`AccountingException` now implements `ElgiborSolution\Support\Contracts\ApiException` (`status()`, `errorCode()`,
unchanged).

### Responses (optional)

Unchanged by default (off = byte-identical to 3.3.1, pinned by golden tests). With `ELGIBOR_RESPONSE_ENVELOPE=true`:

```diff
- {"status": 200, "message": "Accounts retrieved successfully", "data": [...]}
+ {"status": 200, "message": "Accounts retrieved successfully", "data": [...], "errors": null}
- {"current_page": 1, "data": [...], "first_page_url": "...", "per_page": 15, "total": 42, ...}
+ {"status": 200, "message": "OK", "data": [...], "errors": null, "meta": {"current_page": 1, "per_page": 15, "total": 42, "last_page": 3}}
- {"status": 409, "message": "...", "code": "JOURNAL_ALREADY_REVERSED", "errors": null, "data": null}
+ {"status": 409, "message": "...", "data": null, "errors": null, "code": "JOURNAL_ALREADY_REVERSED"}
- {"success": false, "message": "Accounting data is not available. ...", "error_code": "ACCOUNTING_DATABASE_ERROR"}
+ {"status": 500, "message": "Server error.", "data": null, "errors": null}
- {"message": "No query results for model [ESolution\\LaravelAccounting\\Models\\Account] ..."}
+ {"status": 404, "message": "Not found.", "data": null, "errors": null}
```

Validation errors become `{"status": 422, "message", "data": null, "errors": {...}}`, 401 `Unauthenticated.`.
Host-app routes (even under the accounting prefix) keep the 3.x error bodies.

### Commands

New `php artisan accounting:install [--force]`: publishes `accounting-config`, lists the permissions, prints the next
steps (never migrates).

## From 2.x to 3.0

Breaking change: every money amount in API and report JSON (account `balance.*`, general-ledger `opening_balance`,
trial balance, profit & loss, balance sheet and cash flow `balance` / `total_*` / `net_income` / `amount` / reconciliation
values) is now an exact decimal **string** at the money scale (`accounting.money.scale`, default 2), e.g. `"1234.50"`
instead of the JSON number `1234.5`. JSON numbers are IEEE doubles and silently lose cents above about 2^53 / 100.

- Frontends: parse amounts with a decimal library (e.g. `decimal.js`, `big.js`), not `parseFloat`/`Number`, when you do math on them; display them as-is.
- PHP callers: `AccountBalanceService::getBalances()` now returns the same strings as `getExactBalances()`; use bcmath or `Support\Money` for math.
- `Support\Money::toFloat()` was removed.
- Flush the application cache after upgrading (`php artisan cache:clear`): cached account balances from 2.x hold floats.

## From 1.x to 2.0

Breaking changes:

1. **Routes require authentication and permissions.** Default middleware is now `['api', 'auth:api']` and each route
   checks a `can:Accounting.*` ability (see README "Permissions"). If you published `config/accounting.php`,
   update its `route` section and add `permissions`, `tenancy` and `money` (or re-publish). Grant the permissions to your roles.
2. **Tenant requests fail closed.** Define the `accounting-tenant-access` Gate (see README "Security"). Unknown tenants now return 404 instead of silently using the default database.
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
