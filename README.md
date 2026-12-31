# Laravel Accounting

`elgibor-solution/laravel-accounting` adalah mesin akuntansi berpasangan (*double-entry*) untuk Laravel 12 dan 13
(PHP ^8.3, `ext-bcmath`). Paket ini menyediakan bagan akun standar Indonesia, jurnal dari pemetaan layanan atau jurnal
manual, jurnal balik, tutup buku bulanan dan tahunan, laporan keuangan SAK, pajak Indonesia (PPN, PPh), saldo awal,
impor jurnal dari sistem lama, dan API JSON yang dijaga hak akses.

*A double-entry accounting engine for Laravel 12/13 with the Indonesian standard chart of accounts, mapped and manual
journals, reversals, month and year-end closing, SAK statements, Indonesian tax, opening balances, legacy journal
import and a permission-guarded JSON API. Money is bcmath decimal strings, never float.*

Further reading: [docs/coa.md](docs/coa.md) (chart of accounts, roles, statements), [docs/tax.md](docs/tax.md) (tax),
[docs/adoption.md](docs/adoption.md) (moving an existing app onto the package), [docs/fixed-assets.md](docs/fixed-assets.md) (aset tetap), [docs/reference.md](docs/reference.md)
(PHP API and HTTP samples), [docs/openapi.json](docs/openapi.json) (every route), [AGENTS.md](AGENTS.md) (rules for
coding agents), [UPGRADE.md](UPGRADE.md), [CHANGELOG.md](CHANGELOG.md).

## Quick start

```bash
composer require elgibor-solution/laravel-accounting
php artisan accounting:install      # asks industry, entity, SAK tier, tenancy; migrates, seeds, checks
php artisan accounting:doctor       # re-run any time: exit 1 = something to fix
```

Then post a sale from your app:

```php
use ESolution\LaravelAccounting\Facades\Accounting;

Accounting::journal()->journalByMapping([
    'service_code' => 'SALES_CREDIT',              // Penjualan kredit
    'trx_date' => '2026-03-10',
    'reference_no' => 'INV/2026/03/0001',
    'idempotency_key' => 'invoice:INV/2026/03/0001',
    'items' => [
        ['mapping_key' => 'sales_credit_ar_d', 'amount' => '1500000'],     // Piutang usaha (D)
        ['mapping_key' => 'sales_credit_sales_k', 'amount' => '1500000'],  // Pendapatan penjualan (K)
        ['mapping_key' => 'sales_credit_cogs_d', 'amount' => '900000'],    // Beban pokok penjualan (D)
        ['mapping_key' => 'sales_credit_inventory_k', 'amount' => '900000'], // Persediaan (K)
    ],
]);
// Every required mapping key of the service must be sent (0 is allowed and skipped): see GET services.
```

## Konsep (concepts)

| Istilah | English | Di paket ini |
|---|---|---|
| Bagan akun (CoA) | Chart of accounts | `acc_accounts` + kategori; template per industri (`dagang`, `jasa`, `manufaktur`), badan usaha (`pt`, `cv`, `ud`, `koperasi`) dan tingkat SAK (`sak_indonesia`, `sak_ep`, `sak_emkm`). See [docs/coa.md](docs/coa.md). |
| Peran akun | Account role | Stable key (`kas`, `piutang_usaha`, `ppn_keluaran`, `saldo_laba`, ...) pointing at an account. Code refers to roles, never to account codes. |
| Layanan | Service | A business event (`SALES_CREDIT`, `PURCHASE_CASH_VAT`, `TAX_SALES_PPN`, ...) with mapping lines (`mapping_key`, D/K, role). |
| Jurnal | Journal | Header + lines, always balanced (debit = kredit). Status `draft` -> `posted` -> `reversed`. |
| Jurnal balik | Reversal | The only way to correct a posted journal; posted journals are immutable. |
| Periode fiskal | Fiscal period | One month: `open`, `soft_closed` (only adjusting entries) or `closed`. |
| Tutup buku | Closing | Month close (snapshot) and year-end close (laba/rugi to `saldo_laba`). |
| Saldo awal | Opening balance | One journal per cut-over date, entity and branch (`accounting:opening-balance`). |
| Laporan keuangan | Statements | Laporan Posisi Keuangan, Laba Rugi dan PKL, Perubahan Ekuitas, Arus Kas, Neraca Saldo, Buku Besar, Jurnal Umum. |
| Baris pajak | Tax line | PPN/PPh data (DPP, tarif, NPWP, faktur/bupot) attached to a journal line. See [docs/tax.md](docs/tax.md). |
| Tenant | Tenant | `connection` mode: database per tenant (stancl/tenancy). `column` mode: one database, `tenant_id` on every row. |

## Installation

Requires PHP ^8.3 with `ext-bcmath`, Laravel 12 or 13 and `elgibor-solution/laravel-support` ^1.1 (installed with the
package).

```bash
composer require elgibor-solution/laravel-accounting
php artisan accounting:install
```

`accounting:install` is safe to re-run (it only adds what is missing) and does, in order:

1. Asks (or takes `--industry=`, `--entity=`, `--tier=`, `--tenancy=connection|column`, `--locale=id|en`; with
   `--no-interaction` it uses `config/accounting.php`) and prints the `.env` lines for the choices.
2. Publishes `config/accounting.php` (`--force` overwrites) and runs `migrate --force` (`--no-migrate` skips it).
   Migrations are auto-loaded (`accounting.migrations.autoload`, default true);
   `php artisan vendor:publish --tag=accounting-migrations` copies them only if you want them in your app.
3. **stancl/tenancy (database per tenant):** runs `tenants:migrate` with the package migrations with `--tenants` /
   `--tenant=` (only that tenant) or after a confirmation (`--no-interaction` alone only prints it), and skips the
   central `migrate` unless `--central` and the central doctor without `--tenant=` (since 5.1.2). Seed
   each tenant with `php artisan accounting:install --tenant=<id> --no-interaction` (or
   `accounting:coa:seed --tenant=<id>`).
4. Seeds the chart of accounts template, account roles, service catalog and tax codes (insert-missing only; a 4.x
   chart is left alone, see [UPGRADE.md](UPGRADE.md)). **Column mode:** pass `--tenant=<id>`; without it the seed is
   skipped with a hint, because nothing is ever written without a tenant. **Your own chart (5.2):** `--chart=none`
   seeds no template account or category, only tax codes and the services with role-keyed lines; then
   `accounting:coa:import` and `accounting:roles:map` (see [Bring your own chart](docs/coa.md#bring-your-own-chart-accountingcoaimport-52)).
5. With [laravel-authentication](https://github.com/elgiborsolution) installed, runs
   `authentication:sync-permissions` for every `Accounting.*` permission; otherwise prints the list to define as Gates.
6. Runs `accounting:doctor` and prints the next steps (Indonesian and English). The exit code is the doctor's.

Multi-tenant apps also define the `elgibor.tenant-access` Gate (see [Tenancy](#tenancy)).

## Configuration

Everything lives in [`config/accounting.php`](config/accounting.php); no env key is required.

| Key | Env | Default | Meaning |
|---|---|---|---|
| `table_prefix` | | `acc_` | Prefix of every table |
| `default_language` | `ACCOUNTING_DEFAULT_LANGUAGE` | `id` | Language of seeded names (`id`, `en`) |
| `max_per_page` | `ACCOUNTING_MAX_PER_PAGE` | 100 | Cap of `per_page` on `GET journals` |
| `master_data.use_shared_database`, `.connection` | `ACCOUNTING_USE_SHARED_DATABASE`, `ACCOUNTING_MASTER_CONNECTION` | false | Accounts, categories and services in one shared database (edits affect **all tenants**) |
| `journal.auto_post`, `.number_format` | | true, `JV/{YEAR}/{MONTH}/{SEQ}` | Post mapped journals at once; numbering (`{SEQ}` required) |
| `tenancy.mode` | `ACCOUNTING_TENANCY_MODE` | `connection` | `connection` or `column` |
| `migrations.autoload` | `ACCOUNTING_MIGRATIONS_AUTOLOAD` | `true` | Register the package migrations on the default `migrate` path; `false` for database per tenant (see [docs/adoption.md](docs/adoption.md)) |
| `dimensions.*` | | all on | `false` ignores that journal dimension |
| `currency.base` | `ACCOUNTING_BASE_CURRENCY` | `IDR` | Book currency |
| `daily_balances.dimensions` | | entity, branch | Dimensions kept in `acc_daily_balances` |
| `integrity.database_guards` | `ACCOUNTING_DATABASE_GUARDS` | true | MySQL/PostgreSQL CHECK + immutability triggers |
| `seeding.sync` | | false | 4.x flat seeders reset rows to package defaults |
| `fiscal.start_month` | | 1 | First month of the fiscal year |
| `coa.industry`, `.entity`, `.tier` | `ACCOUNTING_COA_INDUSTRY`, `_ENTITY`, `_TIER` | `dagang`, `pt`, `sak_ep` | Default template |
| `roles.extra` | | `[]` | App roles: `['my_role' => ['type' => 'asset', 'label' => '...']]` |
| `closing.retained_earnings_account` | `ACCOUNTING_RETAINED_EARNINGS_ACCOUNT` | null | Pure 4.x charts only (null = `3101`) |
| `closing.use_income_summary` | `ACCOUNTING_CLOSING_USE_INCOME_SUMMARY` | false | Year-end close through `ikhtisar_laba_rugi` |
| `tax.rounding`, `tax.ppn_umum_kode_transaksi` | `ACCOUNTING_TAX_ROUNDING`, `ACCOUNTING_TAX_PPN_KODE` | `half_up`, `04` | See [docs/tax.md](docs/tax.md) |
| `opening_balance.difference_role` | `ACCOUNTING_OPENING_BALANCE_DIFFERENCE_ROLE` | null | Role absorbing an unbalanced opening balance (e.g. `ekuitas_saldo_awal`); null refuses it |
| `legacy_sources` | | `[]` | Named database sources for `accounting:import-legacy` ([docs/adoption.md](docs/adoption.md)) |
| `fixed_assets.commercial_convention` | `ACCOUNTING_FIXED_ASSETS_CONVENTION` | `full_month` | First month of commercial depreciation: `full_month`, `next_month`, `mid_month` ([docs/fixed-assets.md](docs/fixed-assets.md)) |
| `statements.max_per_page` | `ACCOUNTING_STATEMENTS_MAX_PER_PAGE` | 500 | Cap for Buku Besar / Jurnal Umum |
| `routes.enabled`, `.prefix`, `.middleware`, `.authorize` | `ACCOUNTING_ROUTES_ENABLED`, `ACCOUNTING_ROUTES_AUTHORIZE` | true, `api/accounting`, `['api', 'auth:api']`, true | API routes; `authorize` adds `can:<permission>` |
| `permissions` | | see below | Ability name per route, renamable |
| `money.scale` | | 2 | bcmath scale (matches `decimal(18,2)`) |

- Routes disabled (`routes.enabled = false`): register your own inside `PackageRoutes::marker('accounting')`
  (laravel-support) so `{tenantId}` / `X-Tenant` are read.
- Tenancy and the response envelope are shared by every Elgibor package in `config/elgibor.php` (laravel-support):
  `ELGIBOR_TENANT_USER_ATTRIBUTE` (default `tenant_id`) and `ELGIBOR_RESPONSE_ENVELOPE` (default off = legacy bodies;
  on = `{status, message, data, errors}` plus `code` for domain errors and `meta` for lists).

## Permissions

Every route needs an authenticated user (`auth:api`) and the ability below (`can:` middleware). Names come from
`config('accounting.permissions')`; a missing or empty name denies the route (fail closed). With laravel-authentication
v2 they resolve through role permissions (`accounting:install` creates them); otherwise define Gates, e.g.
`Gate::define('Accounting.Journals.Reverse', fn ($user) => $user->isAccountant());`.

Paths are under `api/accounting/` and each one also exists under `api/accounting/{tenantId}/`, except the central
`closing-runs` routes (5.2).

| Method | Path | Permission | Purpose |
|---|---|---|---|
| GET | `categories`, `categories/{id}` | `Accounting.Categories.View` | Kategori akun: list / show |
| POST | `categories` | `Accounting.Categories.Create` | Create |
| PUT/PATCH | `categories/{id}`, PATCH `categories/{id}/toggle-status` | `Accounting.Categories.Edit` | Update / toggle |
| DELETE | `categories/{id}` | `Accounting.Categories.Delete` | Delete |
| GET | `accounts`, `accounts/{id}` | `Accounting.Accounts.View` | Akun: list / show |
| POST | `accounts` | `Accounting.Accounts.Create` | Create |
| PUT/PATCH | `accounts/{id}`, PATCH `accounts/{id}/toggle-status` | `Accounting.Accounts.Edit` | Update / toggle |
| DELETE | `accounts/{id}` | `Accounting.Accounts.Delete` | Delete (accounts with ledger history are deactivated) |
| GET | `services`, `services/{id}` | `Accounting.Services.View` | Layanan + pemetaan: list / show |
| POST | `services` | `Accounting.Services.Create` | Create |
| PUT/PATCH | `services/{id}`, PATCH `services/{id}/toggle-status` | `Accounting.Services.Edit` | Update / toggle |
| DELETE | `services/{id}` | `Accounting.Services.Delete` | Delete |
| GET | `journals`, `journals/{id}` | `Accounting.Journals.View` | Jurnal: list / show |
| POST | `journals` | `Accounting.Journals.Create` | Jurnal manual (draft with `post: false`) |
| POST | `journals/mapped` | `Accounting.Journals.Create` | Jurnal dari layanan, with tax lines |
| PUT/PATCH | `journals/{id}` | `Accounting.Journals.Edit` | Edit a draft |
| DELETE | `journals/{id}` | `Accounting.Journals.Delete` | Delete a draft |
| POST | `journals/{id}/post` | `Accounting.Journals.Post` | Post a draft |
| POST | `journals/{id}/reverse` | `Accounting.Journals.Reverse` | Jurnal balik |
| POST | `opening-balances` | `Accounting.OpeningBalances.Create` | Saldo awal (JSON `lines[]` or CSV `file`) |
| GET | `periods` | `Accounting.Periods.View` | Month statuses of a fiscal year |
| POST | `periods/{year}/{month}/close` | `Accounting.Periods.Close` | Tutup buku bulanan (`mode=soft` for a soft close) |
| POST | `periods/{year}/{month}/reopen` | `Accounting.Periods.Reopen` | Reopen a month (`reason` kept in the reopen history) |
| GET | `periods/reopen-history` | `Accounting.Periods.View` | Riwayat buka kembali periode (5.2) |
| POST | `periods/{year}/close-year` | `Accounting.Periods.CloseYear` | Tutup buku tahunan |
| POST | `periods/{year}/reopen-year` | `Accounting.Periods.ReopenYear` | Reverse the year-end close |
| (none) | posting into a soft-closed month | `Accounting.Periods.PostSoftClosed` | Adjusting entries |
| GET | `audit-logs` | `Accounting.AuditLogs.View` | Audit trail |
| GET | `statements`, `statements/{financial-position,profit-or-loss,changes-in-equity,cash-flow,trial-balance,general-ledger,general-journal,category-tree}` | `Accounting.Reports.View` | Laporan keuangan SAK, saldo per kategori akun (5.4) |
| GET | `statements/*?format=csv` | `Accounting.Reports.View` + `Accounting.Reports.Export` | CSV export |
| GET | `reports/{general-ledger,trial-balance,profit-loss,balance-sheet,cash-flow}` | `Accounting.Reports.View` | 4.x reports (deprecated) |
| GET | `account-roles` | `Accounting.Roles.View` | Roles, mappings, `missing_required` |
| PUT | `account-roles/{role}` | `Accounting.Roles.Edit` | Map a role (optionally per scope) |
| GET | `tax-codes`, `tax-codes/{id}` | `Accounting.TaxCodes.View` | Kode pajak |
| POST | `tax-codes` | `Accounting.TaxCodes.Create` | New code or new version |
| PUT/PATCH | `tax-codes/{id}` | `Accounting.TaxCodes.Edit` | Edit a code without tax lines |
| GET | `tax/reports/{ppn-masa,pph-masa,bupot,fiscal-reconciliation,calendar}` | `Accounting.TaxReports.View` (+ `Accounting.TaxReports.Export` for CSV) | Laporan pajak |
| GET | `receivables/{aging,statement,open-items}` | `Accounting.Receivables.View` (+ `Accounting.Reports.Export` for CSV) | Umur Piutang, Kartu Piutang, pos terbuka (5.1) |
| GET | `payables/{aging,statement,open-items}` | `Accounting.Payables.View` (+ `Accounting.Reports.Export` for CSV) | Umur Utang, Kartu Utang, pos terbuka (5.1) |
| POST, PATCH | `open-items/allocations`, `open-items/allocations/{id}/release`, PATCH `open-items/{id}` | `Accounting.OpenItems.Allocate` | Alokasi pelunasan, jatuh tempo / no. dokumen (5.1) |
| GET | `bank-reconciliations`, `bank-reconciliations/{id}`, `.../{id}/report` | `Accounting.BankReconciliations.View` | Rekonsiliasi bank, Laporan Rekonsiliasi Bank (5.1) |
| POST | `bank-reconciliations`, `.../{id}/statement-lines` | `Accounting.BankReconciliations.Create` | New session, import rekening koran (CSV profile or `lines[]`) |
| POST, DELETE | `.../{id}/auto-match`, `.../{id}/matches`, DELETE `.../{id}/matches/{matchId}` | `Accounting.BankReconciliations.Match` | Match / unmatch |
| POST | `.../{id}/adjustments` | `Accounting.BankReconciliations.Match` + `Accounting.Journals.Create` | Jurnal penyesuaian bank (through roles) |
| POST | `.../{id}/close` | `Accounting.BankReconciliations.Close` | Close a reconciled session |
| POST | `.../{id}/reopen` | `Accounting.BankReconciliations.Reopen` | Reopen the latest closed session (`reason` required, 5.3) |
| PATCH, PUT, DELETE | PATCH `.../{id}` (statement balance), PUT / DELETE `.../{id}/statement-lines/{lineId}` | `Accounting.BankReconciliations.Update` | Correct unmatched statement lines and saldo menurut bank of an open session (5.4) |
| GET | `fixed-asset-categories`, `fixed-asset-categories/{id}`, `fixed-assets`, `fixed-assets/{id}` (Kartu Aset), `fixed-assets/register` (Daftar Aset Tetap) | `Accounting.FixedAssets.View` | Aset tetap (5.1) |
| POST | `fixed-asset-categories`, `fixed-assets` | `Accounting.FixedAssets.Create` | Create |
| PUT/PATCH | `fixed-asset-categories/{id}`, `fixed-assets/{id}` | `Accounting.FixedAssets.Edit` | Update |
| DELETE | `fixed-asset-categories/{id}`, `fixed-assets/{id}` | `Accounting.FixedAssets.Delete` | Delete (unused only) |
| POST | `fixed-assets/depreciate` | `Accounting.FixedAssets.Depreciate` | Penyusutan bulanan |
| POST | `fixed-assets/{id}/dispose` | `Accounting.FixedAssets.Dispose` | Penjualan / penghapusan aset |
| GET | `budgets`, `budgets/{id}`, `budgets/{id}/report`, `budgets/{id}/export` | `Accounting.Budgets.View` | Anggaran, Laporan Anggaran vs Realisasi (5.1) |
| POST | `budgets`, `budgets/copy` | `Accounting.Budgets.Create` | New draft / copy from budget or actuals |
| PUT/PATCH | `budgets/{id}`, PUT `budgets/{id}/lines`, POST `budgets/{id}/import` | `Accounting.Budgets.Edit` | Edit a draft |
| POST | `budgets/{id}/approve`, `budgets/{id}/lock` | `Accounting.Budgets.Approve` | Setujui / kunci |
| DELETE | `budgets/{id}` | `Accounting.Budgets.Delete` | Delete a draft |
| GET | `exchange-rates`, `exchange-rates/lookup` | `Accounting.ExchangeRates.View` | Kurs (5.1) |
| POST / PUT/PATCH / DELETE | `exchange-rates`, `exchange-rates/{id}` | `Accounting.ExchangeRates.{Create,Edit,Delete}` | Maintain rates |
| POST | `fx/revaluations` | `Accounting.Fx.Revalue` | Revaluasi selisih kurs belum direalisasi |
| GET | `closing-runs`, `closing-runs/{id}` | `Accounting.ClosingRuns.View` | Tutup buku lintas tenant (5.2, central only) |
| POST | `closing-runs`, `closing-runs/{id}/cancel` | `Accounting.ClosingRuns.Create` | Start / cancel a closing run |
| POST | `closing-runs/{id}/retry` | `Accounting.ClosingRuns.Retry` | Retry failed tenants |
| GET | `consolidated/{tenants,financial-position,profit-or-loss,trial-balance}` (central only) | `Accounting.ConsolidatedReports.View` (+ `Accounting.ConsolidatedReports.Export` for CSV/XLSX/PDF) | Laporan gabungan antar-tenant (5.2) |
| GET | `summary/profit-or-loss`, `summary/profit-or-loss/{tenant}`, `summary/account-breakdown` (central only) | `Accounting.ConsolidatedReports.View` (+ `.Export`) | Ringkasan Laba Rugi per tenant, rincian akun (5.2) |

Request and response schemas: [docs/openapi.json](docs/openapi.json) (`x-permission` on every operation).

## Usage

The facade `ESolution\LaravelAccounting\Facades\Accounting` gives `journal()`, `coa()`, `mapping()`, `closing()`,
`roles()`, `statements()`, `tax()`, `taxPosting()`, `taxReports()`, `report()` (4.x), `service($code)` and `catalog()`.
Full PHP API: [docs/reference.md](docs/reference.md) and [AGENTS.md](AGENTS.md).

### Jurnal dari layanan (mapped journal)

Your app sends business amounts per `mapping_key`; the package picks the accounts through account roles. Mapped amounts
are >= 0 (zero lines are skipped) and the result must balance. Pass a stable `idempotency_key` per business event: a
retry returns the first journal and writes nothing; the same key with a different payload is 409
`IDEMPOTENCY_KEY_REUSED`.

**Penjualan kredit dengan PPN** (credit sale with PPN 12%, DPP Nilai Lain 11/12) over HTTP:

```http
POST /api/accounting/journals/mapped
Idempotency-Key: faktur:INV/2026/03/0001

{
  "service_code": "TAX_SALES_PPN",
  "trx_date": "2026-03-10",
  "reference_no": "INV/2026/03/0001",
  "description": "Penjualan ke PT Pembeli Jaya",
  "items": [
    {"mapping_key": "tax_sales_receivable_d", "amount": "1110000"},
    {"mapping_key": "tax_sales_revenue_k", "amount": "1000000",
     "tax_lines": [{"tax_code": "PPN_UMUM", "direction": "output", "dpp": "1000000", "dpp_nilai_lain": "916667",
                    "rate": "12", "amount": "110000", "counterparty_name": "PT Pembeli Jaya"}]},
    {"mapping_key": "tax_sales_ppn_k", "amount": "110000"}
  ]
}
```

Piutang usaha 1.110.000 (D), Pendapatan penjualan 1.000.000 (K), PPN Keluaran 110.000 (K); the tax line feeds the PPN
masa report. 201 on create, 200 on an idempotent repeat, 422 with `items.N.tax_lines.M.<field>` errors (for example an
invalid NPWP or masa). The same from PHP is `Accounting::taxPosting()->salesWithPpn([...])`, which computes the
amounts for you ([docs/tax.md](docs/tax.md)).

**Pembelian kredit** (stock bought on credit) from PHP:

```php
Accounting::journal()->journalByMapping([
    'service_code' => 'PURCHASE_CREDIT',
    'trx_date' => '2026-03-11',
    'reference_no' => 'PO/2026/03/0007',
    'branch_id' => 'JKT',
    'idempotency_key' => 'purchase:PO/2026/03/0007',
    'items' => [
        ['mapping_key' => 'purchase_credit_inventory_d', 'amount' => '2500000'],   // Persediaan (D)
        ['mapping_key' => 'purchase_credit_ap_k', 'amount' => '2500000'],          // Utang usaha (K)
    ],
]);
```

Service codes and their mapping keys: `GET services` or [docs/coa.md](docs/coa.md). Map or override a role (per entity,
branch, counterparty or product) with `PUT account-roles/{role}`.

### Jurnal manual (manual journal)

**Penyusutan bulanan** (monthly depreciation of office equipment):

```http
POST /api/accounting/journals

{
  "trx_date": "2026-03-31",
  "reference_no": "JU/2026/03/0012",
  "description": "Penyusutan peralatan kantor Maret",
  "details": [
    {"account_id": "<id akun 6206 Beban penyusutan>", "type": "D", "amount": "750000"},
    {"account_id": "<id akun 120204 Akumulasi penyusutan peralatan kantor>", "type": "K", "amount": "750000"}
  ]
}
```

At least two lines, each > 0, active postable accounts, balanced (`GET accounts` gives the ids; from PHP
`journalManual()` also takes `account_code`). `"post": false` saves a draft (`PUT`/`DELETE
journals/{id}` while draft, `POST journals/{id}/post` to post). Apps should prefer mapped journals: they use roles, not
codes.

### Jurnal balik (reversal)

`POST journals/{id}/reverse` with `reason` and optional `date` (`original`, `today`, `next_open_period` or
`Y-m-d`; default `today`, but a journal with tax lines defaults to `original` while its period is open, else
`next_open_period`) and `tax_document` (`{type: pembatalan|nota_retur, number, date}`) for tax lines. The original becomes
`reversed`; both stay in the ledger. A journal is reversed once; closing journals only through reopen-year.

### Lifecycle, approval and source types

- Acting user (5.3): `posted_by` (and `created_by` / `closed_by` of subledger rows, audit `user_id`) is `auth()->id()`;
  queued and system jobs set it with `Accounting::actingAs($userKey, fn () => ...)` (max 36 characters, nested calls
  restore the outer key, outside the callback `auth()->id()` again). Inside it, `ClosingService` month/year close and
  reopen called with `$userId = null` and closing runs without `requested_by` record that key too.
- Approval hook: bind `Contracts\JournalApprovalGate` (`allows(JournalEntry): bool`); `false` keeps new journals as
  drafts and `post` answers 409 `ACCOUNTING_JOURNAL_APPROVAL_PENDING`.
- `source_type` `YEAR_END_CLOSING`, `MANUAL_JOURNAL`, `OPENING_BALANCE` and `LEGACY_IMPORT` are reserved for the
  package: `journalByMapping()`, `journalManual()` and the HTTP endpoints refuse them (422; `MANUAL_JOURNAL` is the
  manual default). The fake refuses them too.

### Saldo awal (opening balances)

One opening journal per cut-over date, entity and branch:

```bash
php artisan accounting:opening-balance saldo-awal.csv --date=2026-01-01 [--entity= --branch= --tenant= --dry-run --replace]
```

```csv
account_code,debit,credit,description
110101,25000000,,Kas
110201,40000000,,Piutang usaha per 31 Des 2025
210101,,15000000,Utang usaha per 31 Des 2025
3101,,50000000,Modal disetor
```

Saldo awal adalah posisi **pada awal** tanggal cut-over: laporan yang periodenya memuat tanggal itu menampilkannya
sebagai saldo awal (kas awal Arus Kas, kolom saldo awal Neraca Saldo dan Buku Besar, saldo awal Perubahan Ekuitas),
tidak pernah sebagai mutasi periode. *The opening balance is the position at the start of the cut-over date; reports
whose period contains it show it as opening balance, never as period activity.*

- Amounts are plain digits with a dot for decimals (`1500000` or `1500000.50`); `150.000` (thousands separator) is
  refused, not read as 150. Comma-separated CSV only (a `;` file gets a hint). The date must be a real day.
- Every account must exist, be active and postable; errors are in Indonesian with the CSV line (`Baris 3: akun 9999
  tidak ditemukan.`).
- Debit must equal credit, unless `opening_balance.difference_role` names a role (e.g. `ekuitas_saldo_awal`) that takes
  the difference.
- The date's fiscal period must be open.
- Same file again = no-op. A different file for the same date/entity/branch = 409
  `ACCOUNTING_OPENING_BALANCE_CONFLICT`, unless `--replace` (the old journal is reversed on the same date, the new one
  posted).
- HTTP: `POST opening-balances` with `date`, `lines[]` (`account_code`, `debit`, `credit`, `description?`) or a CSV
  `file`, plus `entity_id?`, `branch_id?`, `replace?`, `dry_run?`. 201 created/replaced, 200 unchanged or dry run.

### Pindah dari sistem lama (legacy adoption)

`accounting:import-legacy` copies historical journals from an old ledger (CSV, a database table pair, or your own
`Contracts\LegacyJournalSource`), mapping old account codes to package accounts:

```bash
php artisan accounting:import-legacy financia --map=legacy-map.csv --from=2025-01-01 --to=2025-12-31 --dry-run
```

It posts balanced journals only (unbalanced and unmapped ones are reported), keys each journal by source name and
legacy id (a re-run resumes and skips what is there; a CSV needs a stable `--source-name=`, and ids already imported
under another source name are refused unless `--force`) and prints a per-period, per-account verification against the source. The
dual-write pattern, cut-over checklist and a worked Financia example: [docs/adoption.md](docs/adoption.md).

### Doctor

`php artisan accounting:doctor [--json] [--tenant=] [--deep]` checks the setup and exits 1 on errors (0 with warnings
only). In column mode without `--tenant` it checks every tenant that has data. Each finding has a code, a severity, an Indonesian message and a fix hint.

| Code | Checks |
|---|---|
| `schema` | Package tables exist (migrations ran) |
| `cache_tags` | Cache store supports tags (warning: statements are not cached) |
| `db_guards` | MySQL/PostgreSQL immutability triggers and CHECK installed |
| `permissions` | Every `Accounting.*` permission exists (laravel-authentication) |
| `tenancy` | Tenancy mode matches the schema (`tenant_id` columns; no stamped rows in connection mode) |
| `roles_required` | Required account roles are mapped (warning `empty_chart` while an `--chart=none` install has no accounts yet) |
| `mapped_accounts` | Mapping lines point at active, postable accounts of the right type |
| `services_unmapped` | Active services have mapping lines |
| `saldo_laba` | `saldo_laba` maps to an active equity account (year-end close) |
| `retained_earnings_fallback` | 4.x charts: fallback retained earnings account is valid |
| `account_attributes` | Detail accounts carry cash-flow and fiscal attributes |
| `fiscal_periods` | No month missing between fiscal periods |
| `unbalanced_periods` | Every journal balances (debit = kredit); hard-closed months only with `--deep` |
| `balance_drift` | Daily balances match journal lines (last 3 months, `--deep` = whole ledger); fix with `accounting:rebuild-balances` |
| `tax_codes` | Tax codes that should be effective today exist |
| `tax_services` | 4.x chart: `TAX_*` services exist and their roles are mapped (fix: `accounting:install`, then `accounting:coa:migrate`) |
| `closed_year_profit_loss` | No revenue/expense balance left after a closed fiscal year (fix: reopen that year with `reopen-year`, then close it again) |
| `subledger_control` | AR/AP open items add up to each subledger control account (warning only; fix: `accounting:open-items:backfill`) |
| `closing_runs` | No tenant left `failed` (or stuck `running`) in a closing run (warning only; fix the cause, then `accounting:close-run --retry-failed`) |

### Tutup buku (closing)

- Month: `POST periods/{year}/{month}/close` (hard; `{"mode": "soft"}` leaves adjusting entries to
  `Accounting.Periods.PostSoftClosed`), `POST .../reopen`; `php artisan accounting:close-month 2026 3 [--soft]
  [--reopen] [--tenant=]`. Invalid transitions: 409 `ACCOUNTING_PERIOD_STATE`.
- Year: `POST periods/{year}/close-year` / `reopen-year`; `php artisan accounting:close-year 2025 [--reopen]`. Needs all
  12 months closed; posts one `YEAR_END_CLOSING` journal per entity (and per branch when the branch dimension is on),
  stamped with its `entity_id` / `branch_id`, moving that entity's revenue and expense to the `saldo_laba` account
  resolved for it (role override branch -> entity -> default), all in one transaction. Reopen reverses all of them.
- Reopen history (5.2): every month reopen records who, when and why (`reason` on `POST .../reopen`,
  `accounting:close-month ... --reopen --reason=`); `GET periods/reopen-history`.
- Many tenants (5.2): `php artisan accounting:close-run --period=2026-12 [--tenants=a,b] [--close-year] [--sync]`,
  `--retry-failed`, or `POST closing-runs`: one queued job per tenant, per-tenant status, retries, one active run per
  period (409 `ACCOUNTING_CLOSING_RUN_CONFLICT`), events `ClosingRunStarted` / `ClosingRunItemFailed` /
  `ClosingRunCompleted`. Details: [docs/closing-runs.md](docs/closing-runs.md).
- App rules on journal changes (5.2): implement `Contracts\JournalGuard` (post, reverse, update/delete draft; called
  inside the transaction, throw `JournalGuardException` for 409) and tag it `JournalGuard::TAG`, e.g. a bank
  reconciliation lock ([docs/closing-runs.md#journalguard](docs/closing-runs.md#journalguard)).

### Laporan keuangan (statements)

```php
$s = Accounting::statements();
$s->financialPosition('2026-12-31');                  // Laporan Posisi Keuangan (vs 2025-12-31)
$s->profitOrLoss('2026-01-01', '2026-12-31');         // Laporan Laba Rugi dan PKL
$s->changesInEquity('2026-01-01', '2026-12-31');      // Laporan Perubahan Ekuitas
$s->cashFlow('2026-01-01', '2026-12-31', 'direct');   // Laporan Arus Kas (indirect by default)
$s->trialBalance('2026-01-01', '2026-12-31');         // Neraca Saldo
$s->generalLedger($accountId, '2026-01-01', '2026-12-31', page: 1, perPage: 100); // Buku Besar
$s->generalJournal('2026-01-01', '2026-01-31');       // Jurnal Umum
$s->categoryTree('2026-01-01', '2026-12-31');         // Saldo per Kategori Akun (5.4): category tree, rolled-up totals
```

Filters `entity_id`, `branch_id`, `project_id`, `cost_center_id`; JSON, CSV, XLSX or PDF over `GET statements/*`.
Details: [docs/coa.md](docs/coa.md). The 4.x `reports/*` endpoints keep their shape and are deprecated.

### Laporan gabungan antar-tenant (combined reports, 5.2)

```php
$c = app(\ESolution\LaravelAccounting\Services\ConsolidatedStatementService::class);
$c->profitOrLoss(['toko-a', 'toko-b'], '2026-01-01', '2026-01-31');   // per-tenant columns + total
$c->financialPosition($tenants, '2026-01-31', null, [], ['group_by' => 'role']);
app(\ESolution\LaravelAccounting\Services\ProfitLossSummaryService::class)->summary($tenants, '2026-01-01', '2026-01-31'); // KPI, MoM/YoY
```

Each tenant's own statement, run through `Contracts\TenantRunner` (stancl in connection mode, `TenantResolver::runAs`
in column mode) and added up by account code or role. Labelled **"Gabungan"**: no intra-group eliminations, so not
PSAK 110 consolidation. A failing tenant is listed with `status: failed` (`complete: false`), never dropped. HTTP routes
`consolidated/*`, `summary/*` see only the tenants of `Contracts\ConsolidationScope` (default
`accounting.consolidation.tenants` + the `elgibor.tenant-access` Gate; empty = 403). Optional cache invalidated on
posting. Details: [docs/consolidated-reports.md](docs/consolidated-reports.md).

### Ekspor XLSX, PDF dan XML Coretax (exports)

- `?format=xlsx|pdf` on `GET statements/*` and `GET tax/reports/*` (same permission as CSV), or
  `php artisan accounting:export profit-or-loss --format=pdf --param=start_date=2026-01-01 --param=end_date=2026-12-31`.
  Optional libraries: `composer require phpoffice/phpspreadsheet` (XLSX), `composer require dompdf/dompdf` (PDF); without
  them 501 `EXPORT_LIBRARY_MISSING`. Header with taxpayer name/NPWP (`accounting.exports.taxpayer`) and period,
  Indonesian number format, page numbers, row caps (422): [docs/exports.md](docs/exports.md).
- Coretax import XML of a masa from the tax lines: e-Faktur keluaran, e-Bupot BPPU, BP21, BPMP.
  `php artisan accounting:coretax:export efaktur --masa=2026-03` or
  `GET tax/exports/coretax/{efaktur|bppu|bp21|bpmp}?masa=2026-03` (`Accounting.TaxReports.Export`). Fail closed: 422
  lists every problem per tax line. Data outside the ledger (goods lines, PTKP, buyer address) comes from
  `Contracts\TaxExportDataProvider`: [docs/coretax.md](docs/coretax.md).

### Tenancy

- `connection` (default): database per tenant (stancl/tenancy) or a single database.
- `column`: one database, `tenant_id` on every row, stamped from laravel-support's `TenantResolver`, every query scoped,
  unique keys per tenant. No tenant = `TenantRequiredException` (403), never "all tenants". Jobs use
  `TenantResolver::runAs($tenant, fn () => ...)`; commands take `--tenant=`.
- HTTP: a tenant named by `{tenantId}` or `X-Tenant` is looked up (unknown = 404) and authorized through the
  `elgibor.tenant-access` Gate (receives the tenant key string) or the user's `ELGIBOR_TENANT_USER_ATTRIBUTE` (else 403).

```php
Gate::define('elgibor.tenant-access', fn ($user, string $tenantId) => $user->tenants()->whereKey($tenantId)->exists());
```

### Dimensions, currency and daily balances

- Headers carry `entity_id` and `branch_id`; lines carry `project_id`, `cost_center_id`, `counterparty_type` +
  `counterparty_id`, `currency_code`, `exchange_rate`, `amount_foreign` (book amount = `round(amount_foreign x rate, 2)`).
- `acc_daily_balances` is updated in the posting transaction; statements read it. After raw SQL writes or a change of
  `daily_balances.dimensions`: `php artisan accounting:rebuild-balances [--from= --to= --tenant=]`.

### Integrity and audit

- Posted journals and lines are immutable (model guards; MySQL/PostgreSQL triggers + CHECK). Query-builder mass writes
  bypass the model guards: never write ledger tables that way.
- Structural fields of accounts and categories in use are locked (409 `ACCOUNTING_STRUCTURE_LOCKED`).
- Master data, roles, periods and year closings are written to `acc_audit_logs` (append-only).

### Anggaran dan kurs (budgets and FX, 5.1)

- [docs/budgets.md](docs/budgets.md): `Accounting::budgets()` — draft -> approved -> locked with versions, monthly lines
  per account (x project / cost centre), copy from a budget or prior-year actuals, CSV, Laporan Anggaran vs Realisasi.
- [docs/fx.md](docs/fx.md): `Accounting::exchangeRates()->rateFor($currency, $date, $source)` (tax lines: `kmk_pajak`),
  `accounting:fx-revalue --period=YYYY-MM` (monetary accounts to the closing rate, role
  `laba_rugi_selisih_kurs_belum_direalisasi`, reversed on the first day of the next month; one pair per month x entity x
  branch, `source_id` `YYYY-MM|entity|branch`; `Accounting::fx()->revalue('YYYY-MM', ['entity_id'?, 'branch_id'?, 'source'?,
  'dry_run'?, 'redo'?])`), `Accounting::fx()->settlementLines()`
  (role `laba_rugi_selisih_kurs_direalisasi`).

### Chart of accounts and tax

- [docs/coa.md](docs/coa.md): templates, account attributes, roles, service lines, statements, `accounting:coa:seed`,
  `accounting:coa:migrate` (4.x charts), bring your own chart (5.2: `accounting:install --chart=none`,
  `accounting:coa:import`, `accounting:roles:template`, `accounting:roles:map`).
- [docs/tax.md](docs/tax.md): tax codes, tax lines, calculator (`Accounting::tax()`), posting templates
  (`Accounting::taxPosting()`), PPN/PPh reports (`Accounting::taxReports()`).

### Piutang, utang dan rekonsiliasi bank (5.1)

- [docs/subledger.md](docs/subledger.md): every posted line on a `piutang_usaha` / `utang_usaha` account (config
  `accounting.subledger.roles`) is an open item with counterparty, `document_ref` and due date; payments settle by
  document reference or `Accounting::openItems()->allocate()`, reversals reopen what they settled. Umur Piutang /
  Utang and Kartu Piutang / Utang via `Accounting::subledger()`. After upgrading run
  `php artisan accounting:open-items:backfill`.
- [docs/bank-reconciliation.md](docs/bank-reconciliation.md): `Accounting::bankReconciliation()` sessions, CSV import
  profiles (Indonesian `1.234.567,89`), auto/manual matching, adjusting journals through roles, Laporan Rekonsiliasi
  Bank, close.

### Aset tetap (fixed assets)

Since 5.1, `Accounting::fixedAssets()`: asset categories and register, commercial depreciation (garis lurus, saldo
menurun) and fiscal depreciation per PMK 72/2023 groups, a monthly run posting through the account roles
(`beban_penyusutan` / `akumulasi_penyusutan`, `beban_amortisasi` / `akumulasi_amortisasi`), idempotent per asset and
period, disposal with laba/rugi pelepasan aset tetap, Daftar Aset Tetap, Kartu Aset and the commercial vs fiscal book
value per asset (deferred-tax feed, beda waktu in the fiscal reconciliation).

```bash
php artisan accounting:depreciate --period=2026-03 --dry-run
```

Details: [docs/fixed-assets.md](docs/fixed-assets.md).

### Errors

Domain errors render as `{"status", "message", "code", "errors": null, "data": null}`:

| HTTP | `code` |
|---|---|
| 403 | `ACCOUNTING_TENANT_REQUIRED` |
| 409 | `ACCOUNTING_PERIOD_LOCKED`, `ACCOUNTING_PERIOD_STATE`, `JOURNAL_ALREADY_REVERSED`, `JOURNAL_NOT_REVERSIBLE`, `JOURNAL_DUPLICATE_IDEMPOTENCY_KEY`, `IDEMPOTENCY_KEY_REUSED`, `JOURNAL_IMMUTABLE`, `ACCOUNTING_JOURNAL_NOT_DRAFT`, `ACCOUNTING_JOURNAL_APPROVAL_PENDING`, `ACCOUNTING_STRUCTURE_LOCKED`, `ACCOUNTING_OPENING_BALANCE_CONFLICT`, `FISCAL_YEAR_CLOSED`, `FISCAL_YEAR_NOT_CLOSABLE`, `TAX_CODE_IN_USE`, `TAX_NETTING_OUTDATED`, `TAX_LINES_REQUIRED`, `FX_REVALUATION_OUTDATED`, `BUDGET_STATUS_INVALID`, `BUDGET_VERSION_CONFLICT`, `ACCOUNTING_SUBLEDGER_STATE`, `ACCOUNTING_BANK_RECONCILIATION_NOT_CLOSED`, `ACCOUNTING_BANK_RECONCILIATION_NOT_LATEST`, `ACCOUNTING_BANK_RECONCILIATION_PERIOD_CLOSED`, `ACCOUNTING_BANK_RECONCILIATION_EARLIER_REOPENED`, `ACCOUNTING_CLOSING_RUN_CONFLICT`, `ACCOUNTING_JOURNAL_GUARDED` |
| 422 | `JOURNAL_UNBALANCED`, `JOURNAL_INVALID_LINE`, `ACCOUNTING_INVALID_HIERARCHY`, `TAX_CODE_NOT_EFFECTIVE`, `EXCHANGE_RATE_NOT_FOUND`; validation errors keyed by field |
| 500 | `ACCOUNTING_MISCONFIGURED` (e.g. an unmapped role) |
| 501 | `EXPORT_LIBRARY_MISSING` (XLSX/PDF without phpoffice/phpspreadsheet or dompdf/dompdf) |

### Commands

`accounting:install`, `accounting:doctor`, `accounting:opening-balance`, `accounting:import-legacy`,
`accounting:coa:seed`, `accounting:coa:migrate`, `accounting:coa:import`, `accounting:roles:template`, `accounting:roles:map`,
`accounting:close-month`, `accounting:close-year`,
`accounting:rebuild-balances`, `accounting:open-items:backfill`, `accounting:depreciate`, `accounting:coretax:export`, `accounting:export`, `accounting:fx-revalue`. All take `--tenant=`, except
`accounting:close-run` (5.2, runs across tenants: `--tenants=`).

## Events

Dispatched after the transaction commits (never on rollback), namespace `ESolution\LaravelAccounting\Events`:

| Event | Payload |
|---|---|
| `JournalPosted` | `journal`, `tenantId` |
| `JournalReversed` | `original`, `reversal`, `tenantId` |
| `PeriodClosed` | `period`, `status` (soft or hard), `userId`, `tenantId` |
| `PeriodReopened` | `period`, `previousStatus`, `userId`, `tenantId` |
| `YearClosed` | `closing`, `tenantId` |
| `YearReopened` | `fiscalYear`, `reversal`, `tenantId` |
| `BankReconciliationReopened` | `reconciliation`, `history`, `userId`, `tenantId` (5.3) |
| `ClosingRunStarted`, `ClosingRunCompleted` | `run` (5.2, central) |
| `ClosingRunItemFailed` | `item`, `error` (5.2, central) |

No webhooks.

## Testing

### In your app

`Accounting::fake()` swaps the journal service for an in-memory one: nothing touches the database (no migrations
needed), but the posting rules still apply (unknown service or mapping key, negative amount, unmapped role, unbalanced
journal, reserved source type and idempotency all throw like the real service). Accounts come from the CoA template
(`Accounting::fake(['industry' => 'jasa'])`).

```php
use ESolution\LaravelAccounting\Facades\Accounting;
use ESolution\LaravelAccounting\Testing\RecordedJournal;

Accounting::fake();

$this->post('/invoices', [...]);   // your code calls Accounting::journal()->journalByMapping(...)

Accounting::assertJournalPosted('SALES_CREDIT', fn (RecordedJournal $j) => $j->amount('sales_credit_ar_d') === '1110000.00');
Accounting::assertJournalNotPosted('SALES_CASH');
Accounting::assertBalanced();                       // at least one journal, every journal balanced
Accounting::assertTaxLine(['tax_code' => 'PPN_UMUM', 'amount' => '110000.00'], 'TAX_SALES_PPN');
// Accounting::assertNothingPosted();
// Accounting::recorded('SALES_CREDIT') returns the RecordedJournal list; ->withService($code, $lines) adds an app service.
```

Against a real test database (RefreshDatabase loads the package migrations):

```php
use ESolution\LaravelAccounting\Testing\InteractsWithLedger;
use ESolution\LaravelAccounting\Testing\LedgerFactory;

class InvoiceTest extends TestCase
{
    use RefreshDatabase, InteractsWithLedger;

    public function test_invoice_posts_receivable(): void
    {
        $this->installLedger(['industry' => 'dagang']);                // template, roles, services, tax codes
        $this->post('/invoices', [...]);
        $this->assertLedgerBalanced();
        $this->assertAccountBalance('piutang_usaha', '1110000.00');   // role or code; debit minus credit
        $cash = LedgerFactory::account('kas');                         // Account model of a role
    }
}
```

Use the `array` cache store (or any store; tags are optional). To skip abilities in API tests set
`accounting.routes.authorize` false or define Gates.

### This package

```bash
composer install
composer test        # PHPUnit + Testbench, SQLite, real migrations
composer analyse     # PHPStan
```

Set `ACCOUNTING_TEST_DB=mysql|pgsql` and `DB_*` to run against a server, as CI does.

## Upgrading

5.0 adds the Indonesian CoA templates and account roles, the ledger core (drafts, dimensions, daily balances, column
tenancy, guards, events), tax, and the integration tools above. Upgrading from 4.x: [UPGRADE.md](UPGRADE.md) (one
procedure for 4.x to 5.0; older majors below it).
