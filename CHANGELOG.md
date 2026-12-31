# Changelog

All notable changes to this project are documented here. The format is based on
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and this project adheres to
[Semantic Versioning](https://semver.org/).

## [5.4.0] - 2026-12-31

### Added
- Migration `2027_01_04_900001`: nullable `acc_bank_statement_lines.original_hash` + index (rerun-safe).
- Bank reconciliation corrections in open (including reopened) sessions: `BankReconciliationService::updateLine($id,
  $lineId, array)` (any of `date` inside the period, `description`, `amount` signed non-zero, `reference`, `balance`;
  the dedupe hash is recomputed as for an import, next free occurrence, and the first import hash is kept in the new
  `acc_bank_statement_lines.original_hash` so re-importing the original row stays skipped), `deleteLine($id, $lineId)` and
  `updateStatementBalance($id, array)` (`statement_closing_balance`, `statement_opening_balance`). Routes PUT / DELETE
  `bank-reconciliations/{id}/statement-lines/{lineId}` and PATCH `bank-reconciliations/{id}`, permission
  `Accounting.BankReconciliations.Update` (`permissions.bank_reconciliations.update`). Refusals 409 with
  `ACCOUNTING_BANK_RECONCILIATION_CLOSED`, `ACCOUNTING_BANK_STATEMENT_LINE_MATCHED` (unmatch first) or
  `ACCOUNTING_BANK_STATEMENT_LINE_ADJUSTED` (adjusting journal not reversed; once reversed the line is editable and a
  correction clears the link) (`BankStatementLineException`, a `SubledgerStateException`); zero amounts
  stay refused (422). Line corrections and deletions are written to `acc_audit_logs` (acting user). Upstreams
  toko-bengkel's editing of draft reconciliation rows.
- Saldo per Kategori Akun: `StatementService::categoryTree($start, $end, $filters = [], $includeZero = false)` and
  `GET statements/category-tree` (`end_date`, `start_date` default fiscal year start, `include_zero`, dimension filters,
  `format=csv|xlsx|pdf`; `accounting:export category-tree`): SAK sections aset / liabilitas / ekuitas / pendapatan /
  beban -> account categories -> subcategories -> accounts with rolled-up totals, from the statements' source
  (daily balances or posted + reversed lines), accounts classified by `account_type` like the statements; totals
  equal the Laporan Posisi Keuangan and the Laporan Laba Rugi (subtotal `laba_periode_berjalan`).
  Upstreams toko-bengkel's category balance screens.
- Strings `subledger.bank.line_*`, `subledger.messages.{line_updated,line_deleted,balance_updated}`,
  `reports.titles.category_tree`, `reports.category_tree.*`, `reports.koperasi.laba_periode_berjalan`, `reports.columns.category_id` (id/en).

### Changed
- `adjust()` after the line's earlier adjusting journal was reversed: posts a fresh journal (idempotency key
  `bank-reconciliation:<line id>:<n>` for the n-th attempt; the first keeps `bank-reconciliation:<line id>`) instead
  of returning the reversed journal unmatched or answering `IDEMPOTENCY_KEY_REUSED`; a reversed adjusting journal no
  longer blocks the line.

## [5.3.0] - 2026-12-31

### Added
- Buka kembali rekonsiliasi bank: `BankReconciliationService::reopen($id, ?string $reason, $userId = null)` and
  `POST bank-reconciliations/{id}/reopen` (permission `Accounting.BankReconciliations.Reopen`, `reason` required, max
  1000). Only the latest closed session of its account, and only while its period end is not in a closed fiscal month;
  refusals answer 409 with `ACCOUNTING_BANK_RECONCILIATION_NOT_CLOSED`, `..._NOT_LATEST` or `..._PERIOD_CLOSED`
  (`BankReconciliationReopenException`, a `SubledgerStateException`). Matches are kept; the frozen report,
  `closed_at` / `closed_by`, who, when and why go to the new per-tenant, append-only
  `acc_bank_reconciliation_reopen_histories` (`Subledger\BankReconciliationReopenHistory`, `reopenHistory($id)`);
  event `BankReconciliationReopened`. While a reopened session is open, `create()` refuses a later session of the
  account (409 `ACCOUNTING_BANK_RECONCILIATION_EARLIER_REOPENED`; merely open, never reopened earlier sessions still
  do not block); create and reopen lock the account's session rows. Upstreams toko-bengkel's reopen of completed reconciliation sessions.
- `Contracts\ReconcilableAccountPolicy` (`accountIds()`): bind to decide which accounts can be reconciled; the default
  `Support\Subledger\DefaultReconcilableAccountPolicy` keeps the 5.1 rule (roles or `cash` tag).
- `Accounting::actingAs($userKey, Closure)`: acting user for queued and system jobs, stored in `posted_by` (journal
  post, reverse, mapped and manual journals, closing journals), subledger `created_by` / `closed_by` and audit
  `user_id` instead of `auth()->id()`; max 36 characters; nested calls restore the outer key. `ClosingService`
  soft-close/close/reopen month and close year called with `$userId = null`, and closing runs without
  `requested_by` (API, `accounting:close-run` without `--user`), record the `actingAs()` key (null outside it, as before).
  `ClosingService::reopenYear()` now stamps its `$userId` (default: acting user) as `posted_by` of the reversals, and
  `BudgetService::approve()` without `$userId` records the acting user as `approved_by`.
- Strings `subledger.bank.reopen_*`, `subledger.messages.reopened` (id/en).

### Changed
- Index `acc_bank_match_lines_detail_index` on `acc_bank_match_lines.journal_entry_detail_id` (reconciliation reads
  look match lines up by journal line). Skipped when any index already starts with that column (an app's own, e.g.
  toko-bengkel's); rerun-safe, prefix-safe.

## [5.2.2] - 2026-12-31

### Fixed
- Migration `2026_12_25_000012` no longer fails (pgsql, strict MySQL) or truncates (non-strict MySQL) `posted_by` /
  `closed_by` holding values longer than 36 characters (legacy installs that stored user names): such a column is
  left wide with a warning (log + console); rerun the migration after shortening the values to narrow it. Rerunnable,
  prefix-safe.
- Migration `2027_01_02_700001` refuses an existing `acc_closing_runs` / `acc_closing_run_items` table that lacks the
  package's columns (e.g. a fork's own table) with an exception telling the operator to rename or drop it, instead of
  skipping it silently. Compatible existing tables are still kept.
- Closing runs: a tenant that cannot be identified (stancl/tenancy) or whose database connection fails is recorded as
  `closing_runs.errors.tenant_unavailable` ("Tenant :tenant is unavailable: ...", en/id) instead of
  "Unexpected error (ClassName)"; the driver message stays in the application log only.

## [5.2.1] - 2026-12-31

### Fixed
- Doctor `closing_runs`: a failed tenant in a closing run no longer warns forever once a later run closed (or skipped
  as already closed) the same tenant and period.
- `accounting:roles:map` strips the leading `'` that `accounting:roles:template` adds before cells starting with `=`,
  `+`, `-`, `@` (formula-injection guard), so the template round-trips for such account codes.
- Upgrade scenario test covers 5.1.2 → 5.2 (both 5.2 migrations apply on a 5.1.2 schema and re-run idempotently).

## [5.2.0] - 2026-12-31

### Added
- Tutup buku lintas tenant (closing runs, G7b, docs/closing-runs.md): `Services\ClosingRunService` (`create`, `start`,
  `retryFailed`, `cancel`), tables `acc_closing_runs` / `acc_closing_run_items` on the central connection
  (`closing_runs.connection`, else `tenancy.database.central_connection`; the shared database in column tenancy), one
  queued `Jobs\CloseTenantMonthJob` per tenant calling `ClosingService::closeMonth()` (scope `month_and_year` also
  `closeYear()`), item statuses pending/running/succeeded/failed/skipped with `attempts`, `last_error` and timings,
  one active run per period (unique key, 409 `ACCOUNTING_CLOSING_RUN_CONFLICT`), idempotent re-runs (already closed =
  skipped), events `ClosingRunStarted`, `ClosingRunCompleted`, `ClosingRunItemFailed`. CLI `accounting:close-run
  --period=YYYY-MM [--tenants=] [--retry-failed] [--close-year] [--cutoff=] [--sync]`; API `closing-runs` (central
  only; create/show/retry/cancel need access to every tenant of the run, the list shows only such runs); permissions `Accounting.ClosingRuns.{View,Create,Retry}`;
  doctor check `closing_runs` (warning for failed tenants). Upstreams the generic part of the toko-bengkel fork's
  `CloseTenantMonthJob` / closing runs.
- Closing runs enter tenants through G7a's `Contracts\TenantRunner` (`keys()` = tenants of a run without an explicit
  list, `run()`); one contract and one default binding for both workstreams.
- Riwayat buka kembali periode: `acc_period_reopen_histories` (who, when, why, the close it undid), written by
  `ClosingService::reopenMonthWithReason($year, $month, $userId = null, ?string $reason = null)` (`reopenMonth()` keeps
  its signature and delegates without a reason; no history when the table is not migrated yet); `reason` on
  `POST periods/{year}/{month}/reopen` and `accounting:close-month --reopen --reason=`; `GET periods/reopen-history`;
  `ClosingService::reopenHistory()`.
- `Contracts\JournalGuard`: app rules consulted inside the journal transaction before post (every posting), reverse,
  update and delete of drafts; tag guards with `JournalGuard::TAG`; `JournalGuardException` renders 409
  `ACCOUNTING_JOURNAL_GUARDED` with the guard's message. Replaces the fork's `BeforeApiHook` use for the
  reconciliation lock (E-030); no generic API mutation hooks.
- Strings in `lang/{id,en}/closing_runs.php` and `journal_guard.php`.
- Laporan gabungan antar-tenant (G7a, docs/consolidated-reports.md): `Services\ConsolidatedStatementService`
  (`financialPosition`, `profitOrLoss`, `trialBalance` across tenants with per-tenant columns and a total, rows matched
  by account code or role (`group_by`), comparative column, `forEachTenant()` for any report), `Services\ProfitLossSummaryService`
  (KPI per tenant: pendapatan, beban pokok, laba kotor, beban usaha, laba usaha, laba bersih, margins, MoM/YoY; detail;
  account breakdown). Contracts `TenantRunner` (defaults: stancl for connection tenancy, `TenantResolver::runAs` for
  column tenancy) and `ConsolidationScope` (default `accounting.consolidation.tenants` + `elgibor.tenant-access`,
  fail closed). A failing tenant is reported per tenant (`status: failed`, `complete: false`), never dropped. Optional
  per-tenant cache (`consolidation.cache_ttl`) flushed on `JournalPosted` / `JournalReversed`. Central routes
  `consolidated/{tenants,financial-position,profit-or-loss,trial-balance}`, `summary/{profit-or-loss,profit-or-loss/{tenant},account-breakdown}`
  (JSON, CSV, XLSX, PDF), permissions `Accounting.ConsolidatedReports.View` / `.Export`, lang `consolidation.php` (id/en).
  Labelled "Gabungan" (combined): simple aggregation without intra-group eliminations is not PSAK 110 consolidation.
  Combined trial-balance rows are keyed by account type + code (a legacy 4xx-equity chart never merges into another
  tenant's 4xx revenue) with `type_conflict` / `name_conflict` flags; the cache is also cleared on `Account` /
  `AccountRole` saves.
  *Combined cross-tenant statements and P&L KPIs, upstreamed (redesigned) from the toko-bengkel fork.*
- Bagan akun sendiri (bring your own chart, G7c, docs/coa.md, docs/adoption.md §1a): aplikasi yang memakai kode
  akunnya sendiri (Financia, toko-bengkel) kini bisa memasang paket tanpa bagan templat.
  - `accounting:install --chart=template|none` (default `template`, perilaku lama). `none`: config, migrasi, kode
    pajak, semua layanan templat dengan baris pemetaan berkunci peran (tanpa akun), hak akses, doctor; tanpa akun
    atau kategori templat. Doctor `roles_required` menjadi peringatan (`empty_chart`) selama bagan masih kosong,
    dengan petunjuk langkah berikutnya.
  - `accounting:coa:import {source} [--format=csv --update --dry-run --suggest-names --rename-legacy-terms --tenant=]`
    (`Services\ChartImportService`): CSV (`code, name, account_type, parent_code`, opsional `normal_balance`,
    `cash_flow_tag`, `is_monetary`, `active`, `category_code` dan atribut klasifikasi lain) atau kelas
    `Contracts\LegacyChartSource`. Validasi gagal-tertutup dengan laporan lengkap (kode ganda, jenis tidak dikenal,
    hierarki melingkar, induk hilang, jenis tidak sejalan dengan induk, akun bertransaksi yang akan menjadi header),
    upsert idempoten per kode dalam satu transaksi, kolom struktural akun yang sudah bertransaksi tidak pernah diubah
    (dilaporkan `locked`), log audit per akun. Istilah lama pada nama (Hutang, Laba Ditahan, Aktiva, Dibayar Dimuka,
    ...) dilaporkan sebagai peringatan dengan usulan nama SAK (`Support\Coa\LegacyTerms`); nama hanya diganti dengan
    `--rename-legacy-terms`.
  - `accounting:roles:map {csv} [--dry-run --tenant=]`: pemetaan peran massal (`role_key, account_code[, entity |
    branch]`), divalidasi semua dulu (peran dikenal, akun aktif dan detail, kelas akun sesuai peran), lalu semuanya
    atau tidak sama sekali; mencetak peran wajib yang belum dipetakan. `accounting:roles:template [--output=]`: CSV
    awal semua peran dengan kelas yang diharapkan, wajib/tidak dan deskripsi id/en.
  - CSV `,` atau `;` (Excel lokal Indonesia) dideteksi dari baris judul; sel CSV `roles:template` yang diawali `=`, `+`,
    `-`, `@` diberi awalan `'` (injeksi formula).
  - English: `install --chart=none`, `accounting:coa:import`, `accounting:roles:map`, `accounting:roles:template`
    adopt an existing chart with its own codes; see docs/coa.md "Bring your own chart".

### Changed
- `integration.install.legacy_coa` and the doctor `roles_required` hint also point to `accounting:coa:import` /
  `accounting:roles:map`. The doctor's `retained_earnings_fallback` check is skipped while the chart is empty.

## [5.1.2] - 2026-12-30

### Changed
- `accounting:install` pada database per tenant (stancl/tenancy, mode `connection`) tidak lagi menjalankan `migrate`
  pusat yang membuat tabel `acc_*` di database pusat. `tenants:migrate` dengan jalur migrasi paket dijalankan dengan
  `--tenants` / `--tenant=` (hanya tenant itu), atau setelah konfirmasi (bawaan ya) bila interaktif; dengan
  `--no-interaction` tanpa opsi itu perintahnya hanya dicetak. Kegagalan `tenants:migrate` menghentikan instalasi.
  Tanpa `--tenant=` doctor dilewati (database pusat tak punya tabel `acc_*`) dan `accounting:doctor --tenant=<id>`
  dicetak. Opsi baru `--central` (ikut memigrasi pusat) dan `--no-migrate`. With stancl the installer migrates the
  tenants (flag or confirmation) instead of the central database, stops when `tenants:migrate` fails, and skips the
  central doctor without `--tenant=`; new `--central` and `--no-migrate`.
- Konfigurasi baru `accounting.migrations.autoload` (env `ACCOUNTING_MIGRATIONS_AUTOLOAD`, bawaan `true`): `false`
  berhenti mendaftarkan migrasi paket di jalur `migrate` bawaan, sehingga `migrate` pusat tidak menampilkan migrasi
  `acc_*` sebagai pending. New config to stop autoloading the package migrations (default true, unchanged).

### Deprecated
- `ClosingService::journalTableRaw()` / `journalDetailTableRaw()` (protected, tidak dipakai lagi; nama mentah sudah ber-prefix,
  jangan diteruskan ke `wrapTable()`). No longer used internally; kept for subclasses.

### Fixed
- Prefix tabel koneksi (mis. `'prefix' => 'es_'`, stancl / Financia) kini dihormati oleh semua SQL mentah: kontrol
  subledger (`SubledgerReportService::controlDifferences()`, cek doctor `subledger_control` yang crash di tenant
  ber-prefix begitu peran AR/AP dipetakan), saldo buku rekonsiliasi bank (`BankReconciliationService::bookBalance()`),
  validasi/aktivitas tutup bulan (`ClosingService::closeMonth()`, sebelumnya prefix ganda) dan umur piutang/utang,
  laporan per tanggal (`SubledgerReportService::openAt()`, alias subquery). Raw SQL now honours the connection table
  prefix (subledger control check, bank reconciliation book balance, month close, aging / as-of reports). CI runs the
  full suite with `ACCOUNTING_TEST_PREFIX=es_` on SQLite, MySQL and PostgreSQL.
- Dokumentasi / docs: `docs/adoption.md` bagian "DB-per-tenant (stancl)" (hak `TRIGGER` + `SUPER` atau
  `log_bin_trust_function_creators=1` di MySQL dengan binlog, langkah pasang per tenant, dukungan prefix).

## [5.1.1] - 2026-12-30

### Fixed
- `accounting:install --skip-backfill` kini mencetak satu baris petunjuk cara menjalankan backfill pos terbuka nanti
  (`subledger.backfill.install_skipped_option`, id/en). With `--skip-backfill` the installer prints how to run the
  open-item backfill later.
- Dokumentasi / docs: tabel doctor di README memuat 18 pemeriksaan (`subledger_control`); AGENTS.md mencantumkan
  `exports.tenants.<tenant>` (identitas wajib pajak per tenant, gagal tertutup pada multi-tenant), opsi
  `accounting:install --skip-backfill` dan pengecualian 5.1 `BudgetConflictException`, `BudgetNotEditableException`,
  `FxRevaluationOutdatedException` (409), `ExchangeRateNotFoundException` (422); docs/exports.md menjelaskan sumber
  identitas wajib pajak di kepala laporan/XML (`exports.taxpayer` hanya satu perusahaan, `exports.tenants.<tenant>`
  pada multi-tenant, `entity_id` wajib bila `entities` diisi, disarankan mengikat `TaxExportDataProvider` sendiri);
  docs/fixed-assets.md, docs/fx.md dan UPGRADE.md kini sepakat: pada instalasi 5.0 `accounting:install` atau
  `accounting:coa:seed` menambah akun dan peran baru (insert-missing), pada bagan 4.x `accounting:coa:migrate`
  menambah akun selisih kurs, sedangkan peran aset takberwujud dipetakan sendiri. Docblock `$chunked` di
  `OpenItemService` dipindah ke `runBackfill()`.

## [5.1.0] - 2026-12-30

### Added
- Subbuku besar piutang/utang (G5b, gap S1): `acc_open_items` + `acc_open_item_allocations`. Setiap baris terposting
  pada akun peran `piutang_usaha` / `utang_usaha` (config `accounting.subledger.roles`) menjadi pos terbuka (mitra,
  no. dokumen, jatuh tempo); pelunasan otomatis berdasarkan no. dokumen atau `Accounting::openItems()->allocate()`
  (parsial, banyak-ke-banyak), jurnal balik membuka kembali pos yang dilunasi. Umur Piutang / Umur Utang (kelompok
  umur dapat diatur, default Belum Jatuh Tempo, 1-30, 31-60, 61-90, > 90 hari) dan Kartu Piutang / Kartu Utang
  (`Accounting::subledger()`, JSON + CSV), `accounting:open-items:backfill`, doctor `subledger_control` (warning).
  AR/AP open items, settlement, aging and statements of account from posted lines; posted lines stay untouched.
  Alokasi/pelepasan manual tidak pernah bertanggal di periode tertutup (digeser ke hari pertama yang terbuka); pos terbuka
  menyimpan `currency_code` + `amount_foreign` baris valas.
- Rekonsiliasi bank (G5b, gap S4): `acc_bank_reconciliations`, `acc_bank_statement_lines`, `acc_bank_matches`,
  `acc_bank_match_lines`; impor rekening koran CSV dengan profil (`accounting.bank_reconciliation.profiles`, desimal
  Indonesia `1.234.567,89`, debit/kredit atau jumlah bertanda, Windows-1252 dikonversi), dedupe hash (kemungkinan
  duplikat dilaporkan, `allow_duplicates`), pencocokan otomatis (jumlah + rentang
  tanggal + referensi) dan manual (1:1, 1:n, n:1), jurnal penyesuaian lewat peran (biaya administrasi bank,
  pendapatan bunga, PPh final atas bunga), Laporan Rekonsiliasi Bank, tutup sesi (pencocokan terkunci).
  `Accounting::bankReconciliation()`; docs/bank-reconciliation.md includes the toko-bengkel migration path.
- Permissions `Accounting.Receivables.View`, `Accounting.Payables.View`, `Accounting.OpenItems.Allocate`,
  `Accounting.BankReconciliations.{View,Create,Match,Close}`; error code `ACCOUNTING_SUBLEDGER_STATE` (409).
- Aset tetap dan aset takberwujud (G5a, [docs/fixed-assets.md](docs/fixed-assets.md)): kategori dan daftar aset
  (`acc_fixed_asset_categories`, `acc_fixed_assets`, diaudit), penyusutan komersial garis lurus / saldo menurun dan
  fiskal per kelompok PMK 72/2023 (`Enums\FiscalGroup`, termasuk masa manfaat bangunan permanen yang lebih panjang),
  dihitung dengan bcmath per bulan. Fixed assets with commercial and fiscal schedules.
- `accounting:depreciate --period=YYYY-MM [--entity= --branch= --dry-run --tenant=]`, `Accounting::fixedAssets()->depreciate()`
  and `POST fixed-assets/depreciate`: one journal per entity x branch through the roles, idempotent per asset x period
  (`acc_fixed_asset_depreciations`), refused in a closed period; reversing the journal frees the period.
- Pelepasan aset (`dispose()`, `POST fixed-assets/{id}/dispose`): sale / write-off with laba / rugi pelepasan aset tetap;
  reversing the disposal journal reactivates the asset. Accounts are fixed at the first posting (stored per asset and
  depreciation row); category account changes and depreciation reversals of disposed assets are refused (409).
- Daftar Aset Tetap (`GET fixed-assets/register`), Kartu Aset (`GET fixed-assets/{id}`) and the deferred-tax feed
  (commercial vs fiscal book value per asset; `annualDifferences()`); the fiscal reconciliation report adds
  `beda_waktu_aset_tetap` when assets exist (its totals are unchanged).
- Roles `aset_takberwujud`, `akumulasi_amortisasi` (optional, all templates); permissions
  `Accounting.FixedAssets.{View,Create,Edit,Delete,Depreciate,Dispose}`; config `fixed_assets.commercial_convention`.
  Run `php artisan migrate` and `php artisan accounting:install` (permissions, insert-missing role mappings).
- **Anggaran (budgets, G5c, gap S3)**: `acc_budgets` / `acc_budget_lines`, `Accounting::budgets()` (`BudgetService`):
  draft -> approved -> locked with versions, monthly lines per account x optional project / cost centre (`amounts` or
  `annual` spread evenly / by pattern), copy from a budget or prior-year actuals with % adjustment, CSV import/export,
  Laporan Anggaran vs Realisasi (month + YTD, variance amount and %, JSON + CSV). Routes `budgets*`, permissions
  `Accounting.Budgets.{View,Create,Edit,Approve,Delete}`. docs/budgets.md. Overlapping dimension lines on one account (e.g.
  (P1, C1) and (P1, -)) are refused with 422 so the report never counts the same actuals twice.
- **Kurs (exchange rates, G5c, C1)**: `acc_exchange_rates` (source `bi_jisdor`, `bi_kurs_transaksi`, `kmk_pajak`, `bank`,
  `manual`), `Accounting::exchangeRates()->rateFor($currency, $date, $source)` (nearest earlier rate of the same source,
  `accounting.fx.max_rate_age_days`), `convert()`, `taxBase()` (kurs pajak KMK, whole rupiah). Routes `exchange-rates*`,
  permissions `Accounting.ExchangeRates.{View,Create,Edit,Delete}`.
- **Selisih kurs (FX differences, G5c, C2)**: `accounting:fx-revalue --period= [--entity= --source= --dry-run --redo]` /
  `POST fx/revaluations` (`Accounting.Fx.Revalue`): month-end revaluation of monetary accounts (new nullable
  `acc_accounts.is_monetary`, else derived from `cash_flow_tag`) to the closing rate, one `FX_REVALUATION` journal per
  entity (x branch) through the new role `laba_rugi_selisih_kurs_belum_direalisasi`, auto-reversed on the first day of the next
  month, idempotent per month x entity x branch (`source_id` `YYYY-MM|entity|branch`), refuses closed months; `Accounting::fx()->settlementLines()` for realised
  differences through the new role `laba_rugi_selisih_kurs_direalisasi`. New template accounts 7110 / 7111 (all
  templates; `accounting:coa:migrate` inserts them on 4.x charts). Reserved source types `FX_REVALUATION`,
  `FX_REVALUATION_REVERSAL`. Per-currency scale (C3) deferred. docs/fx.md. A zero-foreign residual is cleared with a journal line
  in that currency with `amount_foreign` 0 and an explicit base `amount` (manual journals only, `journalManual` / API `details`
  `amount_foreign` `gte:0`; mapped postings still refuse 0).
- Ekspor XML Coretax (G5d, `docs/coretax.md`): e-Faktur Pajak Keluaran (`TaxInvoiceBulk`), e-Bupot Unifikasi BPPU
  (`BpuBulk`, PPh 22/23/4(2)/15), BP21 (`Bp21Bulk`) dan BPMP (`MmPayrollBulk`) satu masa dari `acc_journal_tax_lines`,
  mengikuti sampel dan XSD konverter DJP (dikutip dengan URL dan tanggal ambil; uji golden C14N + `schemaValidate`).
  `accounting:coretax:export {form} --masa=`, `GET tax/exports/coretax/{form}` (`Accounting.TaxReports.Export`),
  `Services\CoretaxExportService`. Fail closed: 422 berisi semua masalah per baris pajak; rupiah penuh; baris bernomor
  dan dibatalkan dilewati; NSFP tidak pernah dibuat. Data di luar buku besar lewat kontrak baru
  `Contracts\TaxExportDataProvider` (default membaca `accounting.exports`). BPNR (PPh 26) dan BPA1 ditunda.
  *Coretax import XML for e-Faktur, BPPU, BP21 and BPMP from the tax lines.*
- XLSX dan PDF laporan keuangan dan laporan pajak (G5d, `docs/exports.md`): `?format=xlsx|pdf` pada `statements/*` dan
  `tax/reports/*` (izin sama dengan CSV) dan `accounting:export {report}`; pustaka opsional (`suggest`)
  phpoffice/phpspreadsheet dan dompdf/dompdf (501 `EXPORT_LIBRARY_MISSING` bila tidak ada); kepala nama/NPWP/periode,
  format angka Indonesia (kurung untuk negatif), nomor halaman PDF, batas baris `exports.xlsx_max_rows` /
  `exports.pdf_max_rows` (422). *XLSX/PDF statements and tax reports.*
- Config `accounting.exports` (taxpayer, per-tenant `tenants`, coretax defaults, row caps); `TaxService::bracketRate()` is
  now public.

### Changed
- `StatementController`: the tabular builder behind CSV is now `table()` (shared with XLSX/PDF); the protected
  `csv()` stays as a deprecated wrapper for subclasses.
- `accounting:install` membuat pos terbuka hanya sampai `accounting.subledger.install_backfill_limit` jurnal (default
  5000; `--skip-backfill`), di atasnya menampilkan perintah backfill; `accounting:open-items:backfill` berjalan per
  bulan (memori tetap) dan punya `--summary`. Jurnal revaluasi kurs (`FX_REVALUATION`, `FX_REVALUATION_REVERSAL`)
  tidak menjadi pos terbuka dan dikeluarkan dari cek `subledger_control`. Posting tanpa baris akun subbuku besar
  hanya menambah satu kueri. UPGRADE.md 5.0 -> 5.1 lengkap (urutan migrate/install, config, source type cadangan).

## [5.0.1] - 2026-12-30

### Fixed
- `accounting:coa:migrate --map=`: path relatif yang tidak ada di aplikasi kini dicari di direktori paket, sehingga
  peta bawaan (`database/seeders/data/coa/legacy-4x-map.csv`, `legacy-4x-map-emkm.csv`) di UPGRADE.md langkah 5
  berjalan dari root aplikasi. A relative `--map` path missing in the app falls back to the package directory.
- `journalByMapping()`: baris pemetaan non-dinamis yang perannya belum dipetakan kini melaporkan peran yang belum
  dipetakan (`messages.journal.mapping_role_unmapped`, sama dengan `JournalServiceFake`) alih-alih pesan kunci dinamis
  yang memerlukan `account_id`. Non-dynamic lines with an unmapped role now name the role.
- Dokumentasi / docs: tabel doctor di README kini memuat 17 pemeriksaan (`closed_year_profit_loss`); docs/coa.md
  merujuk `accounting:doctor` (`roles_required`) untuk peran wajib; README menjelaskan tanggal default jurnal balik
  (`today`; jurnal dengan baris pajak: `original` selama periodenya terbuka, selain itu `next_open_period`);
  AGENTS.md menempatkan `roles.extra` dan `statements` sebagai kunci tingkat atas `accounting.*`, bukan di bawah `coa`.

## [5.0.0] - 2026-12-30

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
  --deep`; 17 checks with Indonesian messages and fix hints; exit 1 on errors); opening balances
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

### Fixed (release review)
- Opening balances dated on the cut-over day (the documented `--date=2026-01-01`) were reported as period activity:
  first-year Arus Kas started from zero cash with the capital under Pendanaan, Perubahan Ekuitas and Neraca Saldo
  opened at zero, and next year's comparatives inherited it. `OPENING_BALANCE` journals are now saldo awal in
  `cashFlow()` (both methods), `changesInEquity()`, `trialBalance()`, `generalLedger()` and the legacy
  `ReportService::cashFlow()` (`StatementService::openingTotals()`, `totals(..., excludeOpening: true)`).
- Year-end close with several entities posted one closing journal without `entity_id`: per-entity statements of the
  next year kept the P&L open and showed "Saldo Laba Tahun Sebelumnya (Belum Ditutup)". `closeYear()` now posts one
  YEAR_END_CLOSING journal per entity (and per branch when the branch dimension is enabled), stamped with it, into the
  `saldo_laba` account resolved for it (role overrides branch -> entity -> default), all in one transaction;
  `reopenYear()` reverses all of them (`ClosingService::closingJournals()`). New doctor check
  `closed_year_profit_loss` (error) flags revenue/expense balances left after a closed year.
- Hard-coded English messages: journal, closing and access errors and the persisted closing / reversal descriptions
  come from `lang/{id,en}` (Indonesian default; descriptions in `accounting.default_language` at posting time); a test
  fails when a literal message is thrown from `src/`.
- Reversing a journal with tax lines without a `date` defaulted to today (a January cancellation landed in December's
  masa); it now defaults to `original` while the period is open, else `next_open_period` (docs/tax.md).
- Doctor `fiscal_periods` ignores missing months without postings.
- Neraca Saldo leaves out accounts with no opening balance and no movement (e.g. P&L accounts closed earlier).
- Upgrading a 4.x chart left 17 tax roles unmapped and `STOCK_TRANSFER` without mapping lines; `accounting:install`
  now adds template lines to services that have none.
- 4.x seed category names "Kewajiban", "Kewajiban Lancar", "Kewajiban Jangka Panjang", "Harga Pokok Penjualan",
  "Beban Dibayar Dimuka" are renamed to the SAK terms by `accounting:coa:migrate` (only while unchanged; audited).
- A currency value with an exponent (`1e3`) in `exchange_rate` / `amount_foreign` returned an English (or 500) error;
  it now gets the localized currency message.
- Buku Besar / Jurnal Umum CSV export streamed only one page; it now streams every row, fetched page by page.
- docs/services.md: VAT services described as PPN 12% on DPP Nilai Lain 11/12 (was "11% output VAT").

### Added (release review)
- `JournalEntry::taxLines()` and `JournalEntryDetail::taxLines()` relations.
- `accounting:coa:migrate`: optional `name` / `current_name` map columns rename legacy accounts (audited, guarded by
  the current name); the shipped 4.x maps rename names 5.0 no longer uses (Hutang -> Utang, Laba Ditahan -> Saldo
  Laba, Harga Pokok Penjualan -> Beban Pokok Penjualan, Modal Pemilik -> Modal Disetor).
- `accounting:coa:migrate` inserts and maps the template accounts the `TAX_*` roles need on a 4.x chart
  (insert-missing, never on a code used by another account).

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
