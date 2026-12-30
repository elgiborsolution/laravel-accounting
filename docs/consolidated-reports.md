# Laporan gabungan antar-tenant (combined cross-tenant reports)

Versi 5.2 (G7a). Menjalankan laporan SAK setiap tenant lalu menjumlahkannya: **Laporan Posisi Keuangan Gabungan**,
**Laporan Laba Rugi (dan Penghasilan Komprehensif Lain) Gabungan**, **Neraca Saldo Gabungan**, **Ringkasan Laba Rugi
per Tenant** (KPI, margin, MoM/YoY) dan **Rincian Akun per Tenant**. Menggantikan `TenantReportRunner`,
`ConsolidatedReportService` dan `ProfitLossSummaryService` dari cabang fork `chore/package-stabilization`.
*Runs each tenant's own SAK statement and adds them up, with one column per tenant and a total.*

## Penamaan: "Gabungan", bukan "Konsolidasian" (naming decision)

Laporan keuangan **konsolidasian** (PSAK 110, IFRS 10) menyajikan entitas induk dan entitas anak sebagai satu entitas
ekonomi: transaksi dan saldo antarentitas (penjualan/pembelian antarperusahaan, piutang/utang antarperusahaan,
dividen intragrup, laba belum direalisasi dalam persediaan) **dieliminasi**, investasi induk dieliminasi terhadap
ekuitas anak, dan kepentingan nonpengendali disajikan terpisah. Paket ini **tidak** melakukan semua itu: ia
menjumlahkan laporan setiap tenant apa adanya. Menyebut hasilnya "konsolidasian" akan menyesatkan pembaca (angka
pendapatan dan aset tergelembung oleh transaksi antar-outlet). Karena itu:

- judul yang dibaca pengguna memakai **"Gabungan"** (*combined*): "Laporan Posisi Keuangan Gabungan", dst.;
- setiap respons membawa `basis: "aggregation"`, `eliminations: false` dan `note` ("Penjumlahan laporan tiap tenant
  tanpa eliminasi transaksi dan saldo antarentitas; bukan laporan keuangan konsolidasian menurut PSAK 110."), yang
  juga dicetak di kepala XLSX/PDF;
- pengenal kode (rute `consolidated/*`, izin `Accounting.ConsolidatedReports.*`, kunci `statement:
  consolidated_*`, kelas `ConsolidatedStatementService`) tetap bahasa Inggris sesuai aturan penamaan paket dan
  kesinambungan dengan fork; dokumentasi ini yang menjelaskan maknanya.

Bila tenant adalah cabang/outlet satu badan hukum (satu NPWP), penjumlahan tanpa eliminasi wajar sejauh tidak ada
transaksi antar-outlet; bila ada (mutasi stok antar-outlet sebagai penjualan, rekening koran antar-kantor), saldo
itu harus nol bersih atau dieliminasi sendiri oleh aplikasi sebelum laporan dipakai sebagai laporan badan hukum.
Eliminasi dan kepentingan nonpengendali **di luar cakupan** 5.2.

## API PHP

```php
use ESolution\LaravelAccounting\Services\ConsolidatedStatementService;
use ESolution\LaravelAccounting\Services\ProfitLossSummaryService;

$combined = app(ConsolidatedStatementService::class);
$combined->financialPosition(['toko-a', 'toko-b'], '2026-01-31', $compareAsOf = null, $filters = [], ['group_by' => 'code', 'tier' => null]);
$combined->profitOrLoss($tenants, '2026-01-01', '2026-01-31', $compareStart = null, $compareEnd = null, $filters, $options);
$combined->trialBalance($tenants, '2026-01-01', '2026-01-31', $filters, $options);
$combined->forEachTenant($tenants, fn () => Accounting::statements()->cashFlow(...)); // any report, per tenant
$combined->forget('toko-a');                                                           // drop cached results

$summary = app(ProfitLossSummaryService::class);
$summary->summary($tenants, '2026-01-01', '2026-01-31', $filters, $options);   // KPI per tenant + total
$summary->detail('toko-a', '2026-01-01', '2026-01-31');                        // one tenant + its Laporan Laba Rugi
$summary->accountBreakdown($tenants, '4101', '2026-01-01', '2026-01-31');      // one account per tenant
```

Layanan menerima daftar tenant **eksplisit** dan tidak memeriksa izin (dipanggil dari job, perintah atau controller
aplikasi yang sudah memeriksa). Rute HTTP paket memeriksa izin dan `ConsolidationScope`.
*The services take an explicit tenant list and do no authorization; the package routes do.*

### Menjalankan per tenant: `Contracts\TenantRunner`

| Mode | Default | Cara kerja |
|---|---|---|
| `tenancy.mode = connection` | `Support\Consolidation\StanclTenantRunner` | mencari tenant `config('tenancy.tenant_model')::find($key)`, `tenancy()->initialize()`, menjalankan callback di dalam `TenantResolver::runAs($key)`, lalu memulihkan tenant sebelumnya (atau `end()`) dan koneksi default, juga saat gagal. `keys()` = semua kunci model tenant. Tanpa stancl: 500 `ACCOUNTING_MISCONFIGURED`. |
| `tenancy.mode = column` | `Support\Consolidation\ColumnTenantRunner` | `TenantResolver::runAs($key)`; tenant tanpa bagan akun ditolak. `keys()` = `consolidation.tenant_keys`, bila kosong semua `tenant_id` yang punya bagan akun. |

Ikat implementasi sendiri bila tenant disimpan di tempat lain: `$this->app->bind(TenantRunner::class, MyRunner::class)`
(`keys(): list<string>`, `run(string $key, Closure $callback): mixed`, wajib memulihkan konteks sebelumnya).

### Siapa boleh melihat tenant mana: `Contracts\ConsolidationScope`

Default `Support\Consolidation\ConfigConsolidationScope`, **gagal tertutup**:

- `accounting.consolidation.tenants`: daftar kunci tenant, atau `'*'` = semua `TenantRunner::keys()`; kosong (default)
  = tidak ada (rute menjawab 403);
- setiap kunci juga harus lolos `TenantResolver::allows($user, $key)` (Gate `elgibor.tenant-access`, atau tenant milik
  pengguna); tanpa pengguna = tidak ada.

Aturan per pengguna (mis. manajer area hanya melihat outlet areanya): ikat `ConsolidationScope` sendiri
(`allowedTenants(?Authenticatable $user): list<string>`, urutan = urutan kolom laporan). Parameter `tenants[]`
mempersempit daftar; tenant di luar cakupan = 403 (tidak pernah dibuang diam-diam).

### Pencocokan baris antar-tenant (`group_by`)

- `code` (default): akun dengan kode sama digabung; label dari tenant pertama. Bila nama akun berbeda antar-tenant:
  `name_conflict: true` dan `names` (tenant => nama); setiap baris akun membawa `name_conflict`.
- `role`: akun yang dipetakan ke peran yang sama (`acc_account_roles`, cakupan default) digabung walau kodenya
  berbeda; label = nama peran, `codes` = kode per tenant; akun tanpa peran kembali ke kode. Akun dengan beberapa
  peran memakai peran wajib (`AccountRoleService::requiredRoles()`) lebih dulu, lalu yang pertama menurut abjad.

Baris akun dikelompokkan di dalam pos statement-nya (aset lancar, beban usaha, ...), karena klasifikasi berasal dari
atribut akun (`account_type`, `current_class`, ...), bukan kode. **Total pos tidak bergantung pada pencocokan**: total
gabungan adalah jumlah total laporan setiap tenant (`tenant_totals`). Neraca Saldo Gabungan menjumlahkan saldo awal
dan saldo akhir secara bersih per akun (debit dikurangi kredit) lalu menyajikannya di sisi saldonya; mutasi
dijumlahkan apa adanya. Kunci barisnya **jenis akun (`account_type`) + kode/peran**: bagan lama (mis. Elgibor, 4xx =
ekuitas) yang digabung dengan tenant bernomor 5.x (4xxx = pendapatan) tidak pernah melebur; kode yang sama dengan
jenis berbeda tampil sebagai baris terpisah dengan `type_conflict: true` (periksa dan selaraskan bagan akun, mis.
`accounting:coa:migrate`). Baris juga membawa `name_conflict` / `names`.

### Bentuk respons

```json
{
  "statement": "consolidated_profit_or_loss",
  "title": "Laporan Laba Rugi dan Penghasilan Komprehensif Lain Gabungan",
  "basis": "aggregation", "eliminations": false, "note": "...", "group_by": "code",
  "tenants": [{"tenant": "toko-a", "status": "succeeded"}, {"tenant": "toko-x", "status": "failed", "error": "Tenant [toko-x] tidak ditemukan."}],
  "complete": false,
  "tier": "sak_ep", "currency": "IDR", "columns": {"current": {...}, "comparative": {...}}, "filters": {},
  "rows": [{"type": "account", "code": "4101", "label": "Penjualan Barang", "level": 1,
            "amounts": {"current": "3000.00", "comparative": "1200.00"},
            "tenants": {"toko-a": {"current": "500.00", "comparative": "200.00"}}}],
  "totals": {"total_pendapatan": {"current": "3000.00", "comparative": "1200.00"}},
  "tenant_totals": {"toko-a": {...}},
  "checks": {"is_balanced": {"current": true, "comparative": true}}
}
```

**Kegagalan sebagian:** tenant yang gagal (tidak ditemukan, skema tertinggal, galat basis data) tercatat di `tenants`
dengan `status: failed` dan `error` (pesan domain apa adanya; galat tak terduga dilaporkan ke `report()` dan diganti
pesan umum agar detail internal tidak bocor); tenant lain tetap dihitung, `complete: false`, dan total hanya mencakup
tenant yang berhasil. Ekspor CSV/XLSX/PDF laporan tidak lengkap ditolak (422 `tenants`) kecuali `allow_partial=1`.

### Ringkasan Laba Rugi (KPI)

Dari total Laporan Laba Rugi setiap tenant (klasifikasi `account_type`, retur/diskon penjualan sudah mengurangi
pendapatan): `pendapatan`, `beban_pokok`, `laba_kotor`, `beban_usaha`, `laba_usaha`, `laba_bersih` (= laba tahun
berjalan), `margin_laba_kotor`, `margin_laba_usaha`, `margin_laba_bersih` (persen dari pendapatan, 2 desimal, null bila
pendapatan nol). Kolom `current`, `previous` (MoM: jumlah bulan penuh yang sama tepat sebelumnya bila periode
dimulai tanggal 1 dan berakhir di akhir bulan, selain itu jumlah hari yang sama), `last_year` (YoY: periode sama tahun
lalu; akhir bulan tetap akhir bulan), `mom` dan `yoy` (`delta`, `percent` terhadap nilai absolut pembanding; margin hanya
`delta` dalam poin persen). `total` dihitung dari jumlah tenant (margin dari jumlah, bukan rata-rata margin).
Tidak perlu `profit_loss_summary.account_mappings` / `category_mappings` seperti di fork: kode akun tidak dipakai.

**Rincian akun:** per tenant `opening_balance`, `debit`, `credit`, `net` (debit - kredit), `closing_balance` dari Buku
Besar akun itu (termasuk sub-akun; jurnal saldo awal masuk saldo awal, bukan mutasi). Tenant tanpa akun itu = failed.
Saldo diberi tanda menurut saldo normal tiap tenant: bila saldo normal berbeda antar-tenant, `checks.
normal_balance_consistent = false` dan total saldo `null`.

## HTTP

Rute pusat saja (tidak ada varian `{tenantId}/`); middleware `accounting.routes.middleware` + izin:

| Method | Path | Ability | Purpose |
|---|---|---|---|
| GET | `consolidated/tenants` | `Accounting.ConsolidatedReports.View` | Tenant yang boleh digabung pengguna ini |
| GET | `consolidated/financial-position?as_of=&compare_as_of=` | `Accounting.ConsolidatedReports.View` | Laporan Posisi Keuangan Gabungan |
| GET | `consolidated/profit-or-loss?start_date=&end_date=&compare_start_date=&compare_end_date=` | `Accounting.ConsolidatedReports.View` | Laporan Laba Rugi Gabungan |
| GET | `consolidated/trial-balance?start_date=&end_date=` | `Accounting.ConsolidatedReports.View` | Neraca Saldo Gabungan |
| GET | `summary/profit-or-loss?start_date=&end_date=` | `Accounting.ConsolidatedReports.View` | Ringkasan Laba Rugi per tenant |
| GET | `summary/profit-or-loss/{tenant}?start_date=&end_date=` | `Accounting.ConsolidatedReports.View` | Ringkasan + Laporan Laba Rugi satu tenant (JSON) |
| GET | `summary/account-breakdown?account_code=&start_date=&end_date=` | `Accounting.ConsolidatedReports.View` | Rincian akun per tenant |

Parameter bersama: `tenants[]` (opsional, maks `consolidation.max_tenants`), `group_by=code|role`, `tier`, filter
dimensi `entity_id`, `branch_id`, `project_id`, `cost_center_id` (diterapkan di setiap tenant), `format=json|csv|xlsx|pdf`
(CSV/XLSX/PDF juga memerlukan `Accounting.ConsolidatedReports.Export`), `allow_partial`. Kolom ekspor: satu kolom per
tenant (`Tenant - <kunci> - Periode Berjalan`) dan `Jumlah Gabungan`; bila ada baris dengan `type_conflict` /
`name_conflict`, kolom **Catatan** menjelaskannya per baris (mis. "Jenis akun dengan kode/peran ini berbeda
antar-tenant (baris dipisah)"), di CSV, XLSX dan PDF.

## Konfigurasi, cache dan skala

```php
'consolidation' => [
    'tenants' => [],          // or ['toko-a', 'toko-b'] or '*'
    'tenant_keys' => [],      // column tenancy: tenants of '*'
    'max_tenants' => 100,     // per request (422 above); env ACCOUNTING_CONSOLIDATION_MAX_TENANTS
    'cache_ttl' => null,      // seconds; env ACCOUNTING_CONSOLIDATION_CACHE_TTL
],
```

- Tenant diproses berurutan dalam satu permintaan; setiap tenant membaca `acc_daily_balances`, jadi biaya per tenant
  kira-kira satu laporan biasa (mode koneksi menambah inisialisasi tenant + koneksi basis data). Ringkasan Laba Rugi
  membaca tiga periode per tenant (berjalan, sebelumnya, tahun lalu), masing-masing sekali.
- **Batas realistis:** ukur di staging. Patokan kasar: puluhan sampai ratusan milidetik per tenant, jadi 100 tenant
  bisa 10-30 detik, melewati batas umum PHP-FPM / proxy (30-60 detik, `max_execution_time`). Untuk permintaan HTTP
  sinkron jaga `max_tenants` sekitar 20-50 (default 100 adalah batas keras, bukan saran) atau naikkan batas waktu rute
  ini secara sadar. Untuk ratusan tenant: aktifkan cache dan/atau panggil layanan dari job antrean aplikasi lalu
  simpan hasilnya (paket tidak menyediakan job antrean di 5.2).
- **Cache** (opsional, `cache_ttl` > 0, hanya store dengan tag seperti redis/memcached/array): hasil per tenant per
  laporan dan parameter, tag `accounting_consolidated` + `accounting_consolidated_tenant_<kunci>`. Dihapus otomatis
  saat tenant itu memposting atau membalik jurnal (`JournalPosted` / `JournalReversed`, setelah commit), atau secara
  eksplisit `ConsolidatedStatementService::forget($tenant)` (null = semua). Menyimpan/menghapus `Account` (nama,
  kode, jenis) atau `AccountRole` (pemetaan peran) lewat model juga menghapus cache tenant itu (tanpa tenant: semua).
  **Tetap basi** sampai `cache_ttl` habis atau `forget()` dipanggil: perubahan langsung ke basis data (impor SQL,
  `DB::table()`, `accounting:rebuild-balances`, pemulihan cadangan), perubahan kategori atau konfigurasi
  (`default_language`, `fiscal.start_month`, `coa.tier`), dan perubahan di tenant lain yang tidak memicu event di
  konteks tenant tersebut. Panggil `forget()` setelah pekerjaan seperti itu. Opsi `['cache' => false]` melewati cache.

## Memetakan pemanggilan fork (toko-bengkel)

| Fork (`chore/package-stabilization`) | 5.2 |
|---|---|
| `TenantReportRunner::run($tenantIds, $report)` / `runReports()` | `ConsolidatedStatementService::forEachTenant($tenants, $report)` (hasil `results[tenant]`, plus `tenants` status; tidak melempar saat satu tenant gagal) |
| `TenantReportRunner::allTenantIds()` / `resolveTenants()` | `app(TenantRunner::class)->keys()`; validasi akses lewat `ConsolidationScope` |
| `ConsolidatedReportService::profitLoss / profitLossRange` | `ConsolidatedStatementService::profitOrLoss($tenants, $start, $end, $compareStart, $compareEnd)` |
| `ConsolidatedReportService::balanceSheet` | `ConsolidatedStatementService::financialPosition($tenants, $asOf)` |
| `ProfitLossSummaryService::summarize / summarizeRange`, `ConsolidatedReportService::profitLossSummary*` | `ProfitLossSummaryService::summary($tenants, $start, $end)` (`rows` per tenant, `total` gabungan) |
| KPI (`ProfitLossSummaryCalculator`, `net_sales`, `gross_profit`, `operating_profit`, `net_profit`) | `pendapatan` (sudah neto retur/diskon), `laba_kotor`, `laba_usaha`, `laba_bersih` + margin, MoM/YoY |
| `GeneralLedgerService` account breakdown per outlet | `ProfitLossSummaryService::accountBreakdown($tenants, $code, $start, $end)` |
| `balanceSheetSummary*`, `balanceSheetProfitDetail*`, snapshot/central read source (`acc_reporting_*`) | tidak di-upstream: hitung dari `financialPosition()` per bulan di aplikasi; tabel pelaporan pusat tetap milik aplikasi |
