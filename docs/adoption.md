# Adopsi: memindahkan aplikasi yang sudah berjalan (adoption guide)

This guide is for an app that already keeps its own ledger (its own journal tables, its own reports) and wants to move
onto `elgibor-solution/laravel-accounting` without a big-bang rewrite. Example throughout: a Financia-shaped ERP with
`es_journals` / `es_journal_details`.

> **Financia note.** The package needs Laravel 12 or 13. Financia runs Laravel 11, so it must be upgraded to Laravel 12
> first; until then it can only feed the package from a separate Laravel 12 service (reading its database through a
> second connection), not install it in-process.

## 1. Rencana (plan)

1. Install the package next to the old ledger (`php artisan accounting:install`) and run `accounting:doctor` until it
   is clean.
2. Either **keep your own chart and codes** (5.2, [Bring your own chart](#1a-bagan-akun-sendiri-bring-your-own-chart-52)):
   `install --chart=none` → `accounting:coa:import` → `accounting:roles:map` → doctor, and `legacy-map.csv` becomes an
   identity map; or map the old chart to the template (`legacy-map.csv`, below) and add accounts the template lacks
   with `POST accounts`; or keep old codes with `accounting:coa:migrate` if the old chart is a 4.x package chart.
3. Choose the cut-over date (first day of a month or of the fiscal year).
4. Either import history (`accounting:import-legacy`) or start from an opening balance (`accounting:opening-balance`) at
   the cut-over date. History gives comparative statements; an opening balance is faster and enough when the old
   system stays readable for older years.
5. Dual-write for one or more closed months, compare, then cut over.

## 1a. Bagan akun sendiri (bring your own chart, 5.2)

The usual path for an app whose accountants know its codes (Financia, toko-bengkel): keep every code, no template
accounts. Per tenant (`--tenant=`; column tenancy needs it, stancl initializes the tenant):

```bash
# 1. config, migrations, tax codes, services with role-keyed mapping lines, permissions; no template accounts/categories
php artisan accounting:install --chart=none --no-interaction
#    doctor: roles_required is a warning ("bagan akun masih kosong") naming steps 2 and 3

# 2. import the chart (CSV or a LegacyChartSource class); read the report, fix the file, repeat until clean
php artisan accounting:coa:import bagan-akun.csv --dry-run --suggest-names
php artisan accounting:coa:import bagan-akun.csv            # re-runnable; --update to apply later changes

# 3. map the roles ("Pemetaan Akun")
php artisan accounting:roles:template --output=peran.csv    # every role, expected class, required, id/en description
php artisan accounting:roles:map peran.csv --dry-run
php artisan accounting:roles:map peran.csv                  # prints the required roles still unmapped

# 4. health check: exit 0 = 0 errors
php artisan accounting:doctor

# 5. opening balance at the cut-over date, or history with an identity map (legacy_code = account_code)
php artisan accounting:opening-balance saldo-awal.csv --date=2027-01-01
php artisan accounting:import-legacy financia --map=identity.csv --from=2026-01-01 --to=2026-12-31 --dry-run
```

```csv
code,name,account_type,parent_code,normal_balance,cash_flow_tag,current_class
100,Aset Lancar,aset,,,,lancar
100.001,Kas,aset,100,,cash,
100.003,Piutang Usaha,aset,100,,receivables,
150,Aset Tetap,aset,,,,tidak_lancar
150.001,Peralatan,aset,150,,fixed_assets,
150.009,Akumulasi Penyusutan Peralatan,aset,150,kredit,depreciation,
400,Modal,ekuitas,,,,
400.002,Saldo Laba,ekuitas,400,,retained_earnings,
500,Pendapatan,pendapatan,,,,
500.001,Penjualan,pendapatan,500,,revenue,
500.002,Retur Penjualan,pendapatan,500,debit,revenue,
```

`account_type` is always explicit (4xx can be equity). A normal balance opposite to the type's marks a contra account.
Accounts that already have postings keep their structure on `--update` (reported as `locked`). Legacy names (Hutang,
Laba Ditahan, Aktiva, Dibayar Dimuka, ...) are warnings with a suggested SAK name; they are renamed only with
`--rename-legacy-terms`. Full column reference and rules: [docs/coa.md](coa.md#bring-your-own-chart-accountingcoaimport-52).

A `LegacyChartSource` reading the app's own table (bind it, pass the class name as the source). `legacy_accounts` and its
columns are a generic example; read your real table and map its type column to `account_type`:

```php
final class AppChartSource implements \ESolution\LaravelAccounting\Contracts\LegacyChartSource
{
    public function accounts(): iterable
    {
        foreach (DB::connection('legacy')->table('legacy_accounts')->orderBy('code')->cursor() as $row) {
            yield [
                'code' => $row->code, 'name' => $row->name,
                'account_type' => $row->account_type,   // aset | liabilitas | ekuitas | pendapatan | beban | ...
                'parent_code' => $row->parent_code ?: null,
                'active' => (bool) $row->is_active,
            ];
        }
    }
}
```

## 2. Pemetaan akun (account map)

`legacy-map.csv`, one row per old code; `account_code` is the package account (must exist, be active and postable):

```csv
legacy_code,account_code
1-1100,110101
1-1200,110103
1-2000,110201
2-1000,210101
3-1000,3101
4-1000,4101
6-1000,6201
6-9000,6299
```

Errors name the line (key `map.3`, message `Baris 3: akun 9999 tidak ditemukan.`); nothing is imported until the map is valid.
Journals that use a code missing from the map are reported as unmapped and skipped.

### Bagan akun 4.x dan pajak (4.x chart and tax)

If the old chart is a laravel-accounting 4.x chart kept in place, the template seeder refuses it, so the tax posting
templates have no `TAX_*` services yet. `php artisan accounting:install --no-interaction` adds only those services
(no template accounts); then map the tax roles they use with `accounting:coa:migrate` (`roles` column of the CSV) or
`PUT account-roles/{role}`. `accounting:doctor` reports `tax_services` as a warning, with the missing services or
roles and this fix, until it is done. See UPGRADE.md step 6.

## 3. Sumber jurnal lama (legacy source)

`accounting:import-legacy {source}` takes one of:

- **A CSV file**, one row per line: `legacy_id, date, account_code, debit, credit`, optional `description`,
  `line_description`, `entity_id`, `branch_id`, `project_id`, `cost_center_id`, `counterparty_type`,
  `counterparty_id`. Rows with the same `legacy_id` form one journal. Dates are real `YYYY-MM-DD` days; amounts are
  plain digits with a dot for decimals (`1500000.50`, never `1.500.000`); comma-separated (save from Excel as "CSV
  UTF-8", not with `;`). A CSV source needs `--source-name=<stable id>` (e.g. `kasir-lama`), kept for every run:
  the name is part of each journal's idempotency key, so it must not follow the file name.
- **A named database source** in `config('accounting.legacy_sources')` (`QueryLegacyJournalSource`, reads in chunks):

  ```php
  'legacy_sources' => [
      'financia' => [
          'connection' => 'legacy',   // a connection in config/database.php pointing at the old database
          'journals' => ['table' => 'es_journals', 'id' => 'id', 'date' => 'trx_date', 'description' => 'description',
                         'entity_id' => 'perusahaan_id', 'branch_id' => 'cabang_id', 'soft_delete' => 'deleted_at'],
          'lines' => ['table' => 'es_journal_details', 'journal_id' => 'journals_id', 'account_code' => 'gl_account_code',
                      'debit' => 'total_debit', 'credit' => 'total_kredit', 'description' => 'description',
                      'project_id' => 'project_id', 'soft_delete' => 'deleted_at'],
      ],
  ],
  ```

  Soft-deleted rows are skipped when `soft_delete` names the column.
- **Your own class** implementing `ESolution\LaravelAccounting\Contracts\LegacyJournalSource` (`name()`, and
  `journals(?from, ?to)` yielding `Support\Legacy\LegacyJournal` ordered by date then id). Pass the class name as the
  source.

## 4. Impor (import)

```bash
php artisan accounting:import-legacy financia --map=legacy-map.csv --from=2025-01-01 --to=2025-12-31 --dry-run
php artisan accounting:import-legacy financia --map=legacy-map.csv --from=2025-01-01 --to=2025-12-31
```

- Each journal is posted as one manual journal (`source_type` `LEGACY_IMPORT`, `reference_no` = legacy id, dimensions
  kept) with idempotency key `legacy:{source}:{legacy id}`. A re-run, or a run after a crash, skips what is already
  there (`existing`) and continues: the import is resumable.
- Only balanced journals are posted. Unbalanced ones (debit != kredit), unmapped ones and those the ledger refuses
  (closed period, inactive account) are listed with the reason and skipped. A line with both debit and credit is netted.
- At the end it prints a verification per month and account: legacy debit/credit (mapped) against what the package
  holds for this source. Any mismatch, unbalanced, unmapped or failed journal makes the command exit 1. `--json` gives
  the full report.
- The months must be open; import history before closing them in the package.
- **Source name.** The idempotency key is `legacy:{source name}:{legacy id}`. A journal whose legacy id was already
  imported under another source name (a renamed CSV export, a second `--source-name`) is not posted: it is listed under
  `duplicates`, its month fails verification and the command exits 1. `--force` posts it anyway (still reported), for
  two old ledgers that really reuse the same ids.
- A journal with an unreadable amount is listed under `failed` and its month fails verification, even though nothing
  of it reached the totals.

```bash
php artisan accounting:import-legacy export-2025.csv --source-name=kasir-lama --map=legacy-map.csv --dry-run
```

## 5. Saldo awal (opening balance) instead of history

```bash
php artisan accounting:opening-balance saldo-awal.csv --date=2026-01-01 --entity=1 --branch=10 --dry-run
```

See the README (Saldo awal). Build the CSV from the old trial balance at the day before cut-over. Date it on the
cut-over day itself (the first day of the new books): statements treat an opening journal as the position at the start
of that day (kas awal, saldo awal), never as activity of the period. With history imported,
no opening balance is needed for the same dates.

## 6. Dual-write

Run both ledgers in parallel for at least one full month before switching reports:

1. In the old posting code, after the old journal is written, post the same business event to the package with
   `journalByMapping()` (or the tax posting templates) and a stable idempotency key, e.g. `financia:{es_journals.id}`.
   Do it after the old transaction commits (an `afterCommit` job), so a package error never blocks a sale, and retry on
   failure: the key makes retries safe.
2. Do not copy old journals row by row during dual-write; post business events, so the package's roles and service
   mappings are exercised.
3. Each day, compare the trial balance (`GET statements/trial-balance`) with the old one; differences point at an
   unmapped event or a wrong role mapping.
4. Fix mappings with `PUT account-roles/{role}`; correct wrong package journals by reversal (`POST journals/{id}/reverse`),
   never by editing.

## 7. Cut-over checklist

- [ ] `php artisan accounting:doctor` exits 0 (roles mapped, `saldo_laba` mapped, tax codes present, guards installed).
- [ ] Every old account code is in `legacy-map.csv`; the dry run reports no unmapped journals.
- [ ] History imported (or opening balance posted) and the verification report shows every month ok.
- [ ] Trial balance and Laporan Posisi Keuangan match the old system at the cut-over date.
- [ ] Dual-write ran a full month with matching trial balances.
- [ ] Permissions granted (`Accounting.*`; laravel-authentication `authentication:sync-permissions`).
- [ ] Old posting code switched off (or made read-only); the package is the only writer.
- [ ] Months before cut-over closed in the package (`accounting:close-month`), years closed (`accounting:close-year`).
- [ ] Reports and tax reports point at the package.

## 8. Contoh lengkap Financia (worked example)

```bash
# Laravel 12 service with a 'legacy' connection to the Financia database
php artisan accounting:install --industry=jasa --entity=pt --tier=sak_ep --tenancy=connection --no-interaction
php artisan accounting:doctor

# 1. account map from Financia's gl_account_code values
#    SELECT DISTINCT gl_account_code FROM es_journal_details WHERE deleted_at IS NULL;  -> legacy-map.csv

# 2. dry run for the year, read the report, fix the map
php artisan accounting:import-legacy financia --map=legacy-map.csv --from=2025-01-01 --to=2025-12-31 --dry-run

# 3. import (re-run until the report is clean; posted journals are skipped)
php artisan accounting:import-legacy financia --map=legacy-map.csv --from=2025-01-01 --to=2025-12-31

# 4. close the imported months and the year
for m in $(seq 1 12); do php artisan accounting:close-month 2025 $m; done
php artisan accounting:close-year 2025

# 5. dual-write from Financia for January 2026, compare trial balances, then cut over
```

Financia's `perusahaan_id` and `cabang_id` become `entity_id` and `branch_id`, and `project_id` stays a line dimension,
so statements can be filtered by company, branch and project. Unbalanced Financia journals in the report are data
errors in the old system: fix them there (or post a correcting journal in the package) before closing the month.

## 9. DB-per-tenant (stancl)

Aplikasi dengan satu database per tenant (stancl/tenancy, mis. Financia) memasang tabel `acc_*` di **setiap database
tenant**, tidak di database pusat (apps with one database per tenant install the `acc_*` tables in every tenant
database, never in the central one).

**Hak akses database (MySQL).** `database_guards` membuat trigger di setiap database tenant. User database tenant
perlu hak `TRIGGER`; pada MySQL dengan binary logging aktif juga `SUPER`, atau server diset
`log_bin_trust_function_creators=1` (tanpa itu `CREATE TRIGGER` gagal dengan error 1419). Periksa dengan
`php artisan accounting:doctor --tenant=<id>` (cek `guards`).

**Langkah pasang per tenant (per-tenant install):**

```bash
# config/accounting.php (atau .env): jangan daftarkan migrasi paket di jalur migrate pusat
ACCOUNTING_MIGRATIONS_AUTOLOAD=false

# migrasi di semua tenant (tenants:migrate dengan jalur migrasi paket), lalu isi data awal per tenant
php artisan accounting:install --tenancy=connection --tenants --no-interaction
php artisan accounting:install --tenancy=connection --tenant=<id> --no-interaction   # ulangi per tenant
```

- Sejak 5.1.2, bila stancl terdeteksi `accounting:install` menjalankan `tenants:migrate
  --path=vendor/elgibor-solution/laravel-accounting/database/migrations/accounting --realpath` dengan `--tenants`
  (semua tenant) atau `--tenant=` (hanya tenant itu), atau setelah konfirmasi bila interaktif (`--no-interaction`
  tanpa opsi itu hanya mencetak perintahnya); gagal = exit 1. `migrate` pusat **tidak** dijalankan (`--central` ikut
  memigrasi pusat, `--no-migrate` melewati semua migrasi), dan tanpa `--tenant=` doctor dilewati: jalankan
  `accounting:doctor --tenant=<id>`.
- Alternatif tanpa `accounting:install`: `php artisan tenants:migrate --path=vendor/elgibor-solution/laravel-accounting/database/migrations/accounting --realpath`,
  atau salin migrasinya ke folder migrasi tenant (`php artisan vendor:publish --tag=accounting-migrations`, lalu pindahkan
  `database/migrations/accounting/*` ke `database/migrations/tenant/`) agar ikut `tenants:migrate` biasa.
- Dengan `accounting.migrations.autoload=true` (bawaan, kompatibel mundur) `php artisan migrate` pusat tetap
  menampilkan migrasi `acc_*` sebagai pending; jangan jalankan di pusat, atau set `false`.

**Prefix tabel koneksi (connection table prefix).** Prefix koneksi database (mis. `'prefix' => 'es_'` di
`config/database.php`, gaya Financia) didukung sejak 5.1.2: tabel menjadi `es_acc_*` dan semua query, termasuk SQL
mentah, laporan, doctor dan trigger, memakai prefix itu. CI menjalankan seluruh suite dengan prefix `es_` di SQLite,
MySQL dan PostgreSQL.
