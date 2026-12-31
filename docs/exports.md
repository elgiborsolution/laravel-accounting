# Ekspor XLSX dan PDF (XLSX and PDF exports)

Versi 5.1 (G5d). Laporan keuangan SAK (`GET statements/*`, termasuk kolom pembanding) dan laporan pajak
(`GET tax/reports/*`) dapat diunduh sebagai XLSX atau PDF selain JSON/CSV. XML Coretax: [coretax.md](coretax.md).
*Statements and tax reports download as XLSX or PDF besides JSON/CSV.*

```http
GET api/accounting/statements/profit-or-loss?start_date=2026-01-01&end_date=2026-12-31&compare_start_date=2025-01-01&compare_end_date=2025-12-31&format=xlsx
GET api/accounting/tax/reports/ppn-masa?masa=2026-03&format=pdf
```

```bash
php artisan accounting:export profit-or-loss --format=pdf --param=start_date=2026-01-01 --param=end_date=2026-12-31 [--output= --tenant=]
```

- `format=xlsx|pdf` memakai parameter yang sama dengan JSON/CSV; izin sama dengan CSV (`Accounting.Reports.Export` /
  `Accounting.TaxReports.Export`). Perintah `accounting:export {report}` memanggil controller yang sama (laporan:
  `financial-position`, `profit-or-loss`, `changes-in-equity`, `cash-flow`, `trial-balance`, `general-ledger`,
  `general-journal`, `category-tree` (5.4), `ppn-masa`, `pph-masa`, `bupot`, `fiscal-reconciliation`, `calendar`; `--format=xlsx|pdf|csv`).
- **Pustaka opsional** (`suggest` di composer.json): `composer require phpoffice/phpspreadsheet` (XLSX) dan
  `composer require dompdf/dompdf` (PDF). Tanpa pustaka: 501 `EXPORT_LIBRARY_MISSING` dengan pesan terlokalisasi
  berisi perintah pemasangannya.
- **Kepala laporan:** judul laporan, nama dan NPWP wajib pajak (`TaxExportDataProvider::taxpayer()`, sama dengan
  kepala XML Coretax), periode (`Per <tanggal>`, `Periode <awal> s.d. <akhir>`,
  `Masa Pajak`, `Tahun`). PDF: nomor halaman "Halaman X dari Y", kepala kolom diulang tiap halaman, A4 (lanskap bila
  lebih dari 6 kolom). XLSX: baris kepala dibekukan dan diulang saat dicetak, nomor halaman di footer.
- **Sumber identitas wajib pajak** (default `ConfigTaxExportDataProvider`, gagal tertutup):
  - satu perusahaan: `accounting.exports.taxpayer` (env `ACCOUNTING_TAXPAYER_NAME`, `_NPWP`, `_NITKU`);
  - multi-tenant (tenancy kolom, atau tenant stancl aktif): hanya `accounting.exports.tenants.<tenant>` (bentuk sama);
    `taxpayer` global tidak pernah dipakai;
  - bila `entities` diisi: hanya `entities.<entity_id>`, jadi `entity_id` wajib (tanpa itu kepala tanpa nama/NPWP,
    XML Coretax 422 `taxpayer.npwp`).
  **Disarankan:** ikat `Contracts\TaxExportDataProvider` sendiri yang membaca master perusahaan/entitas
  ([coretax.md](coretax.md)). *Taxpayer: global config single-tenant only; multi-tenant reads `exports.tenants.<tenant>`;
  with entities, entity_id is required; bind your own provider in production.*
- **Angka:** XLSX menyimpan jumlah sebagai angka dengan format `#,##0.00;(#,##0.00)` (pemisah ribuan/desimal mengikuti
  locale pembaca: Excel berbahasa Indonesia menampilkan `1.234.567,50`, negatif dalam kurung). PDF mencetak notasi
  Indonesia `1.234.567,50` dan `(1.234.567,50)` untuk negatif (penyajian SAK). Teks ditulis sebagai teks eksplisit
  (tidak pernah dievaluasi sebagai rumus, nol di depan tetap).
- **Tata letak:** kolom mesin (`type`, `key`, `level`, `*_id`, `*_key`) tidak ditampilkan; `level` menjorokkan pos,
  baris judul/subtotal/total dicetak tebal. Kolom dan keterangan sama dengan CSV (`lang/*/reports.php`, `tax.php`).
- **Memori:** Buku Besar/Jurnal Umum dibaca per halaman `statements.max_per_page`. XLSX dan PDF dibangun di memori,
  jadi dibatasi `exports.xlsx_max_rows` (default 20.000, env `ACCOUNTING_EXPORT_XLSX_MAX_ROWS`) dan
  `exports.pdf_max_rows` (default 3.000, env `ACCOUNTING_EXPORT_PDF_MAX_ROWS`); di atas batas = 422 `format` dengan
  saran memakai CSV (yang di-stream tanpa batas) atau mempersempit periode/filter. Galat terjadi sebelum respons dikirim.
