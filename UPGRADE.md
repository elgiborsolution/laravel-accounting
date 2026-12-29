# Upgrade guide

## From 4.x to 5.0

### Chart of accounts (G2)

Run `php artisan migrate`. Migration `2026_12_30_000017` adds the account attribute columns (`account_type`,
`normal_balance`, `is_contra`, `current_class`, `cash_flow_activity`, `cash_flow_tag`, `expense_function`,
`expense_nature`, `oci_recycle`, `fiscal_treatment`, `fiscal_line`, `psak118_category`, `sak_tiers`, `template_key`)
and `acc_account_categories.account_defaults`, and fills them for existing accounts from their category lineage
(the 4.x seed categories are known; `config('accounting.cash_flow')` lists are used once if still present).
Nothing is renumbered or renamed. `2026_12_30_000018` adds `acc_account_roles` and `acc_service_accounts.role_key`.

Then review the classification and map the account roles:

```bash
php artisan accounting:coa:migrate --map=database/seeders/data/coa/legacy-4x-map.csv --dry-run   # 4.x seed chart
php artisan accounting:coa:migrate --map=database/seeders/data/coa/legacy-4x-map.csv
# SAK EMKM: --tier=sak_emkm --map=database/seeders/data/coa/legacy-4x-map-emkm.csv
```

The backfill uses the category defaults plus the untouched 4.x seed accounts (matched by code and seed name);
renamed or custom accounts (e.g. a custom "Pendapatan Potongan ..." revenue) are not reclassified by name, so
check contra revenue and accumulated depreciation accounts in the `--dry-run` table.

`MONTH_END_CLOSING` from the 4.x seed stays in `acc_services` (the migration does not touch services). Month
closing posts no journal, so deactivate it (`PATCH services/{id}/toggle-status`) unless you post through it
yourself; journals already posted with it are unaffected.

For a customised chart copy the CSV and edit it (columns in [docs/coa.md](docs/coa.md#migrating-a-4x-chart-accountingcoamigrate)).
Check `GET account-roles` -> `missing_required` is empty.

Breaking:

- `AccountingSeeder` installs the 5.0 template (codes `1`, `11`, `110101`, ...; template keys) instead of the 4.x
  flat seed and **refuses to run on a 4.x chart** (`AccountingConfigurationException`) unless
  `withOptions(['allow_legacy' => true])` / `--allow-legacy`. The 4.x seeders (`AccountCategorySeeder`,
  `AccountSeeder`, `ServiceSeeder`, `ServiceAccountSeeder`, `ReportMappingSeeder`) still exist, deprecated.
- `Account` validates on every save: `account_type` must match the category element, `normal_balance` must match
  the type (opposite for `is_contra`), attributes that do not apply to the type are rejected, `parent_id` must be a
  non-postable header of the same element. Invalid writes throw `ValidationException` (422 over HTTP).
- Config `cash_flow` is removed; the cash flow reads `cash_flow_tag` (`cash` = cash and cash equivalents) and
  `cash_flow_activity` per account. Set them on accounts you added after the upgrade migration.
- `Support\ServiceAccountTemplateRegistry` is removed (template data: `database/seeders/data/coa/services.php`).
- `MONTH_END_CLOSING` is no longer seeded or listed in `ServiceCatalog::closing()`; the enum case stays, deprecated.
  VAT service names no longer contain "11%".
- 4.x seed data uses SAK terms: categories `Kewajiban` -> `Liabilitas`, `Harga Pokok Penjualan` ->
  `Beban Pokok Penjualan`, `Laba Ditahan` -> `Saldo Laba`, `Hutang` -> `Utang`, `Dibayar Dimuka` -> `Dibayar di Muka`.
  Only fresh seeds are affected; existing rows are not renamed.
- New JSON keys on accounts (the attribute columns) and categories (`account_defaults`).
- Year-end close posts into the account mapped to the `saldo_laba` role. `accounting.closing.retained_earnings_account`
  now defaults to null and is only used while the chart has no template accounts (null = the 4.x seed code `3101`);
  once any template account exists, an unmapped `saldo_laba` role makes the close fail (500 `ACCOUNTING_MISCONFIGURED`).
  Required roles cannot be unmapped through `assign()` / `PUT account-roles`.
- `journalByMapping()`: a non-dynamic line still on its role default takes a scoped role override for the payload's
  `entity_id`, `branch_id`, `counterparty_id`, `product_id`; a line pointed at another account keeps it. Without
  overrides nothing changes. `mappings.*.role_key` (nullable) is accepted by the services API.
- `PUT services/{id}` only updates mappings of that service (a mapping id of another service is 404).

Not breaking: the 4.x `reports/*` endpoints keep their responses and are deprecated in favour of `statements/*`
(new permission `Accounting.Reports.Export` for CSV, `Accounting.Roles.View` / `Accounting.Roles.Edit` for
`account-roles`; add them to your permission sync).

### Ledger core (G1)

Run `php artisan migrate` (after the G2 migrations). All are non-destructive and can be re-run:

- `2026_12_30_000019` adds `tenant_id` (`''` by default) to every package table and turns every unique key into
  `(tenant_id, ...)` (account code, category code, service code, mapping key, account role, journal number,
  idempotency key, fiscal period, monthly balance, year closing). Unique indexes are dropped and recreated with new
  names (`{table}_tenant_{column}_unique`).
- `2026_12_30_000020` adds journal dimensions: `entity_id`, `branch_id` on `acc_journal_entries`; `project_id`,
  `cost_center_id`, `counterparty_type`, `counterparty_id`, `currency_code`, `exchange_rate`, `debit_foreign`,
  `credit_foreign` on `acc_journal_entry_details` (all nullable).
- `2026_12_30_000021` creates `acc_daily_balances` and **backfills it from every posted journal** (one pass per
  month; allow time on a large ledger).
- `2026_12_30_000022` creates `acc_audit_logs`; `2026_12_30_000023` adds `soft_closed_at` / `soft_closed_by` to
  `acc_fiscal_periods`.
- `2026_12_30_000020` also adds `acc_journal_entries.idempotency_hash` (payload hash stored with an idempotency key).
- `2026_12_30_000025` marks journals that have a reversal as `reversed` (4.x left them `posted`).
- `2026_12_30_000024` (MySQL / PostgreSQL only) adds the CHECK constraint `{prefix}journal_entry_details_amounts_check`
  and the triggers (posted journals immutable, status only draft -> posted -> reversed, `acc_audit_logs`
  append-only on the transaction and shared master connections). Existing lines that break the amount rule stop the migration with their count:
  fix them first. MySQL with binary logging needs the TRIGGER privilege plus SUPER or
  `log_bin_trust_function_creators=1`; if you cannot grant it set `ACCOUNTING_DATABASE_GUARDS=false` before migrating.

Add the new permissions to your permission sync: `Accounting.Journals.Edit`, `Accounting.Journals.Delete`,
`Accounting.Journals.Post`, `Accounting.Periods.View`, `Accounting.Periods.Close`, `Accounting.Periods.Reopen`,
`Accounting.Periods.PostSoftClosed`, `Accounting.AuditLogs.View`.

Column tenancy is opt-in (`ACCOUNTING_TENANCY_MODE=column`); `connection` (default) behaves as 4.x. To move a
shared database to column mode, fill `tenant_id` on every package table for each tenant's rows, then switch the
mode and run `php artisan accounting:rebuild-balances` (without `--tenant`, it rebuilds all tenants).

Breaking:

- A reversed journal now gets status `reversed` (4.x left it `posted`). Both the original and its reversal stay in
  every balance and report; `GET journals?status=posted` no longer lists reversed originals (use `status=reversed`).
  Unknown `status` values are 422.
- Balances and reports read `acc_daily_balances`. Journals written with raw SQL (bypassing `JournalService` and the
  models) are not in it: run `php artisan accounting:rebuild-balances` after such imports.
- On MySQL / PostgreSQL raw `UPDATE` / `DELETE` of posted journals and their lines, and lines with a negative or
  two-sided amount, are refused by the database. `JournalEntryDetail` also refuses such lines on save.
- `category_id`, `parent_id`, `account_type`, `normal_balance`, `is_contra`, `current_class`, `cash_flow_activity`
  and `cash_flow_tag` of an account with posted journals, and `type` / `parent_id` of a category used by posted
  journals, cannot change (`StructureLockedException`, 409 `ACCOUNTING_STRUCTURE_LOCKED`). Filling an empty value is
  allowed. Reclassify with `accounting:coa:migrate` (validated and audited; uses `Account::withoutStructureLock()`).
- Category parents cannot form a cycle and must have the same `type` as the category (`InvalidHierarchyException`, 422).
- The 4.x flat seeders insert missing rows only (they used to overwrite names and mappings on every run); set
  `accounting.seeding.sync = true` for a run to reset them.
- `ClosingService::closeMonth()` on a closed month and `reopenMonth()` on an open month throw
  `PeriodStateException` (409 `ACCOUNTING_PERIOD_STATE`) instead of a generic `Exception` (500).
- Package cache flushes and the new domain events run after the database transaction commits.
- New JSON keys on journals (`entity_id`, `branch_id`) and journal lines (dimensions and currency fields). The
  legacy golden-response fixture was re-recorded for these additive keys only.
- New package messages (and enum labels) are Indonesian by default (`ACCOUNTING_LOCALE=en` for English); existing
  4.x English messages are unchanged.
- `POST journals` answers 200 (not 201) when an `idempotency_key` / `Idempotency-Key` repeats an existing journal
  with the same payload. Reusing a key with a different payload (also through `journalManual()` /
  `journalByMapping()`) is now 409 `IDEMPOTENCY_KEY_REUSED` (4.x returned the first journal silently). Keys stored
  before 5.0 have no payload hash and still replay.
- `journalByMapping()` / `POST journals/mapped` refuse the reserved `source_type` values `YEAR_END_CLOSING`,
  `MANUAL_JOURNAL`, `OPENING_BALANCE` (case-insensitive; 422 / `InvalidJournalLineException`).
- Year-end closing journals cannot be reversed with `reverse()` / `POST journals/{id}/reverse` (409
  `JOURNAL_NOT_REVERSIBLE`); use `reopenYear()`. `reopenYear()` refuses a closing journal that was already reversed.
- `JournalEntry` is created as `draft` only and moves draft -> posted -> reversed; other status writes throw
  `JournalImmutableException` (and are refused by the triggers).
- An empty classification field of an account with postings may only be filled with its category default.
- `ReportService::applyBalances()` (protected) is now `static`; subclasses overriding it must declare it static.

### Tax (G3)

Run `php artisan migrate`. Migration `2026_12_30_000026` (after the G1 migrations) adds `acc_tax_codes` (master connection) and
`acc_journal_tax_lines` (transaction connection), both with `tenant_id` and tenant-scoped unique keys.
On MySQL/PostgreSQL it
reinstalls the ledger guards so posted tax lines are frozen too (except filling a NULL document number/date); same
privileges as `2026_12_30_000024`, skipped with `ACCOUNTING_DATABASE_GUARDS=false`. Tax code changes are audited. Then rerun the seeder (insert-missing, existing rows untouched):

```bash
php artisan accounting:coa:seed     # or db:seed --class=...AccountingSeeder
```

It adds the tax codes, the `TAX_*` services, the account `110709` (PPh Lebih Bayar / Klaim PPh Badan Lebih Bayar)
and the roles `pph24_dibayar_di_muka`, `pph_lebih_bayar`. On a chart without the template accounts, map those roles
(`PUT account-roles/{role}`) before using the tax posting templates. Add the permissions
`Accounting.TaxCodes.{View,Create,Edit}` and `Accounting.TaxReports.{View,Export}` to your permission sync. Optional
config: `accounting.tax.rounding` (`ACCOUNTING_TAX_ROUNDING`), `accounting.tax.ppn_umum_kode_transaksi`
(`ACCOUNTING_TAX_PPN_KODE`). Reference: [docs/tax.md](docs/tax.md).

Breaking only if you already sent an item key named `tax_lines` to `journalByMapping()`: it was ignored, it is now
validated and stored (an invalid entry rejects the journal with a 422).

`JournalService::reverse()` takes an optional fourth argument (`['tax_document' => [...]]`, after G1's `$date`); a
subclass overriding `reverse()` must add it. Reversals now copy the original's tax lines (negated) into the
reversal masa.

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
