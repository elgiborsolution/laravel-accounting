# Ekspor XML Coretax (Coretax XML export)

Versi 5.1 (G5d). Paket menyusun file **impor XML Coretax** satu masa pajak dari baris pajak jurnal terposting
(`acc_journal_tax_lines`) dan kode pajak (`acc_tax_codes`). Paket hanya **menyiapkan** file: unggah, persetujuan,
NSFP, dan nomor bukti potong tetap dilakukan/diterbitkan oleh Coretax (PMK 81/2024; PER-11/PJ/2025).
*The package prepares Coretax import XML for one masa from posted tax lines. Upload, approval, the faktur number
(NSFP) and bupot numbers stay with Coretax.*

| Formulir | Isi | Root XML | Baris pajak yang diekspor |
|---|---|---|---|
| `efaktur` | Faktur Pajak Keluaran | `TaxInvoiceBulk` | `tax_type` ppn (+ ppnbm), `direction` output, `document_type` faktur |
| `bppu` | Bupot Unifikasi | `BpuBulk` | PPh 22, 23, 4(2), 15; output; `document_type` kosong atau `bupot_bppu` (bukan SSP/billing) |
| `bp21` | Bupot PPh 21 selain pegawai tetap | `Bp21Bulk` | PPh 21; output; `document_type` `bupot_bp21` |
| `bpmp` | Bupot PPh 21 bulanan pegawai tetap | `MmPayrollBulk` | PPh 21; output; `document_type` `bupot_bpmp` (penggajian `taxPosting()->payroll()`) |

Semua formulir: hanya jurnal `posted`/`reversed`, baris pada `masa` yang diminta, tanpa baris salinan pembatalan dan
tanpa baris yang sudah dibatalkan (jurnal dibalik): pembatalan dilakukan di Coretax. Baris yang **sudah bernomor**
(`document_number` terisi: NSFP/nomor bupot dari Coretax lewat `attachDocument()`) dilewati kecuali
`include_numbered`, agar ekspor ulang tidak mengunggah dokumen yang sama dua kali.

## Pemakaian (usage)

```bash
php artisan accounting:coretax:export efaktur --masa=2026-03 [--entity= --branch= --include-numbered --part= --output= --tenant=]
```

```http
GET api/accounting/tax/exports/coretax/{efaktur|bppu|bp21|bpmp}?masa=2026-03[&entity_id=&branch_id=&include_numbered=1&part=1]
```

- Izin: `Accounting.TaxReports.Export` (`accounting.permissions.tax_reports.export`, dipakai juga untuk CSV laporan pajak).
- Respons: `application/xml; charset=UTF-8`, nama file `coretax-<form>-<masa>[-<part>].xml`, header
  `X-Coretax-Records` / `X-Coretax-Skipped`.
- PHP: `app(\ESolution\LaravelAccounting\Services\CoretaxExportService::class)->export($form, $masa, $options)` ->
  `{xml, form, masa, filename, records, skipped, parts}`.
- e-Faktur: maksimal 1.000 faktur per file (sumber sekunder, lihat Sumber); lebih dari itu = 422 sampai `part` diisi.

## Validasi (fail closed)

Semua masalah semua baris dikumpulkan lalu dilempar sebagai satu 422 (`errors["lines.<id baris pajak>"]`, pesan
diawali nomor jurnal dan kode pajak); tidak ada file yang dibuat bila satu baris gagal. Diperiksa antara lain:
NPWP pelapor (16 digit) dan NITKU pelapor (22 digit, diawali NPWP); NPWP/NIK lawan transaksi 16 digit, NITKU 22 digit;
kode objek pajak `NN-NNN-NN`; kode transaksi 01-10; `TD.005xx` / `TD.011xx` wajib untuk kode 07/08; satuan `UM.xxxx`;
kode barang 6 digit; `Document` = `TaxInvoice` memerlukan nomor faktur valid (17 digit Coretax, atau 16 digit
e-Faktur lama seperti sampel resmi BPPU DJP; catatan lembar DATA konverter BPPU v.3/BP21 v.4); enumerasi (Jenis ID pembeli, fasilitas, jenis dokumen referensi, PTKP, opsi pembayaran IP);
**rupiah penuh** (DPP, PPN, PPnBM, bruto bersen = galat, tidak dibulatkan di sini); DPP/bruto > 0; tanggal pemotongan
tidak sebelum masa; teks UTF-8 tanpa karakter kontrol (karakter XML di-escape oleh XMLWriter). Urutan rekaman
deterministik (tanggal dokumen, tanggal transaksi, nomor jurnal, lalu NPWP/NIK, kode objek, jenis pajak, DPP, id): data yang sama = file yang sama.

## Data di luar buku besar: `TaxExportDataProvider`

Beberapa kolom Coretax tidak disimpan di baris pajak (rincian barang faktur, alamat pembeli, PTKP, jabatan). Paket
memintanya dari `Contracts\TaxExportDataProvider` (default `Support\Exports\ConfigTaxExportDataProvider`, membaca
`accounting.exports`). Ikat implementasi sendiri untuk mengambilnya dari data penjualan / penggajian:

```php
$this->app->singleton(\ESolution\LaravelAccounting\Contracts\TaxExportDataProvider::class, MyTaxExportData::class);
```

- `taxpayer(?string $entityId)`: `name`, `npwp` (15 digit lama diberi awalan 0), `nitku` (default `npwp` + `000000`).
  **Disarankan:** ikat penyedia yang membaca master perusahaan/entitas aplikasi (NPWP salah = melapor atas nama
  perusahaan lain). Default `ConfigTaxExportDataProvider` gagal tertutup:
  - satu perusahaan: `accounting.exports.taxpayer` (env `ACCOUNTING_TAXPAYER_NAME`, `_NPWP`, `_NITKU`);
  - multi-tenant (tenancy kolom, atau tenant stancl aktif): hanya `accounting.exports.tenants.<tenant>`; `taxpayer`
    global tidak pernah dipakai;
  - bila `entities` diisi: hanya `entities.<entity_id>` dan `entity_id` wajib (tidak pernah jatuh ke NPWP induk).
  Tanpa identitas: 422 `taxpayer.npwp` (XML) dan kepala XLSX/PDF tanpa nama/NPWP.
- `lineDetails(JournalTaxLine $line, string $form)`: kunci di bawah; nilai dari penyedia menang atas nilai turunan.
  Default: `accounting.exports.coretax.defaults.<form>` (sama untuk semua baris; bawaan `document` =
  `CommercialInvoice` untuk bppu/bp21, sebuah asumsi yang bisa diubah).

### e-Faktur: pemetaan (mapping)

Satu jurnal = satu faktur; setiap baris PPN = satu `GoodService` (atau `items` dari penyedia); baris PPnBM pada baris
jurnal yang sama mengisi `STLGRate`/`STLG`. Semua baris PPN satu jurnal harus sama pembeli, kode, dan tanggalnya.

| Elemen | Sumber |
|---|---|
| `TIN` | NPWP pelapor |
| `TaxInvoiceDate` | `document_date`, else tanggal jurnal |
| `TaxInvoiceOpt` | `Normal` (satu-satunya nilai di template DJP; faktur pengganti tidak diekspor) |
| `TrxCode` | `kode_transaksi` |
| `AddInfo` | `add_info` (TD.005xx; wajib 07/08) |
| `CustomDoc`, `CustomDocMonthYear` | `custom_doc`, `custom_doc_month_year` (MMYYYY) |
| `RefDesc` | `ref_desc`, else `reference_no` jurnal |
| `FacilityStamp` | `facility_stamp`, else `facility_code` baris (07/08; TD.011xx) |
| `SellerIDTKU` | NITKU pelapor |
| `BuyerTin` | `counterparty_npwp` bila Jenis ID `TIN`, else `0000000000000000` |
| `BuyerDocument` | `counterparty_id_type` (`TIN`, `National ID`, `Passport`, `Other ID`), else TIN/National ID dari NPWP/NIK |
| `BuyerCountry` | `counterparty_country`, else `IDN` |
| `BuyerDocumentNumber` | kosong untuk TIN; `buyer_document_number`, else NIK (National ID); wajib selain TIN |
| `BuyerName` | `buyer_name`, else `counterparty_name`; wajib untuk National ID / Other ID |
| `BuyerAdress` (ejaan DJP) | `buyer_address`; wajib selain TIN |
| `BuyerEmail` | `buyer_email` |
| `BuyerIDTKU` | TIN: `counterparty_nitku`, else NPWP + `000000`; selain TIN: `000000` |
| `Opt`, `Code`, `Name`, `Unit` | `opt` (A barang / B jasa), `code` (default `000000`), `name` (else keterangan baris/jurnal), `unit` (`UM.xxxx`) |
| `Price`, `Qty`, `TotalDiscount` | tanpa `items`: DPP, 1, 0 |
| `TaxBase`, `OtherTaxBase` | `dpp`, `dpp_nilai_lain` (else DPP) |
| `VATRate`, `VAT` | `rate`, `amount` baris PPN |
| `STLGRate`, `STLG` | baris PPnBM (else 0) |

`items[]` (bila ada): `{opt, code?, name, unit, price, qty, discount?, tax_base, other_tax_base?, vat_rate?, vat,
stlg_rate?, stlg?}`; jumlah `tax_base`, `vat`, `stlg` wajib sama dengan baris pajak (422 bila tidak). Bila baris
punya `dpp_nilai_lain` (mis. 11/12), setiap item wajib `other_tax_base`, jumlahnya = `dpp_nilai_lain`, dan PPN tiap
item = `other_tax_base` x `vat_rate` dengan selisih pembulatan maksimal Rp1 (total PPN tetap harus persis).

### e-Bupot BPPU / BP21 / BPMP: pemetaan

| Elemen | Sumber |
|---|---|
| `TaxPeriodMonth`, `TaxPeriodYear` | `masa` (bulan tanpa nol di depan, seperti sampel DJP) |
| `CounterpartTin` | `counterparty_npwp`, else `counterparty_nik` (BPMP: NIK dulu) |
| `IDPlaceOfBusinessActivityOfIncomeRecipient` | `counterparty_nitku`, else TIN + `000000` |
| `TaxCertificate` | `tax_certificate`, else `facility_code`, else `N/A`; enumerasi XSD per formulir |
| `TaxObjectCode` | `coretax_object_code` baris (dari kode pajak atau pemanggil) |
| `TaxBase` (BPPU) / `Gross` | `dpp`; BP21: `gross`, else `dpp` x 100 / `deemed` (buku besar menyimpan DPP = bruto x persentase norma) |
| `Deemed` (BP21) | `deemed`, else `base_percent` kode pajak (50 untuk bukan pegawai, else 100) |
| `Rate` | `rate`, else tarif baris, else (TER) tarif lapisan TER kode pajak untuk DPP |
| `Document`, `DocumentNumber`, `DocumentDate` | `document`; `document_number`, else `reference_document_number`, else `reference_no` jurnal; `document_date`, else tanggal jurnal |
| `IDPlaceOfBusinessActivity` | NITKU pelapor |
| `GovTreasurerOpt`, `SP2DNumber` (BPPU) | `gov_treasurer_opt` (default `N/A`), `sp2d_number` (wajib bila `Direct`) |
| `StatusTaxExemption` (BP21, BPMP) | `ptkp_status` (wajib; BP21 tanpa HB/*) |
| `CounterpartOpt`, `CounterpartPassport`, `Position` (BPMP) | `counterpart_opt` (else Resident bila negara kosong/IDN), `passport` (wajib Foreign), `position` (wajib) |
| `WithholdingDate` | `withholding_date`, else `document_date` baris (tanggal bupot), else tanggal jurnal |

Elemen kosong ditulis `<Tag/>` di e-Faktur (seperti sampel DJP) dan `<Tag xsi:nil="true"/>` di e-Bupot (elemen
`nillable` di XSD konverter). Semua elemen selalu ditulis, berurutan sesuai skema.

## Sumber (sources), diambil 2026-12-30

Halaman indeks DJP: <https://pajak.go.id/id/kenali-coretax/spt-tahunan/template-xml> (EN:
<https://pajak.go.id/en/get-to-know-coretax/annual-tax-return/xml-template>). Alamat lama
`https://www.pajak.go.id/reformdjp/coretax/template-xml-dan-converter-excel-ke-xml` dan `.../en/node/112031` kini 404.

| File DJP | URL | sha256 | Dipakai untuk |
|---|---|---|---|
| Sample Faktur PK Template v.1.4 (zip, XML) | <https://pajak.go.id/media/sample-faktur-pk-template-v-1-4-xml-9f784a6c> | zip `a71d6c00…2b9beb`; XML `113f4407…576f0e` | Elemen, urutan, atribut root, gaya `<Tag/>` e-Faktur; golden `tests/Fixtures/coretax/efaktur-djp-sample-v1.4.xml` (byte-identik) |
| BPPU Excel to XML v.3 | <https://pajak.go.id/media/bppu-excel-to-xml-v-3-51841003> | `b5981336…429089` | XSD tertanam (`bppu-djp-embedded.xsd`), REF (fasilitas, jenis dokumen, kode objek) |
| BP21 Excel to XML v.4 | <https://pajak.go.id/media/bp21-excel-to-xml-v-4-7c6bca5f> | `511bec3d…840cf` | XSD tertanam (`bp21-djp-embedded.xsd`), REF, baris contoh 1-3 (golden `bp21-djp-converter-v4-rows.xml`) |
| BPMP Excel to XML v.3 | <https://pajak.go.id/media/bpmp-excel-to-xml-v-3-0d913cdb> | `2170302c…2b09` | XSD tertanam (`bpmp-djp-embedded.xsd`), baris contoh 1-2 (golden `bpmp-djp-converter-v3-rows.xml`) |
| BPA1 Excel to XML | <https://pajak.go.id/media/bpa1-excel-to-xml-182c0d0f> | `db04e44a…ff4284` | XSD A1 (dasar keputusan menunda BPA1) |
| Sampel resmi BPPU (`BpuBulk`, 4 rekaman) | dari paket konverter DJP, salinan di `knowledge-base/server/specs/g15-coretax-templates/BPPU_sample_official.xml` (diekstrak 2026-11-18; sudah C14N-cocok di Financia MR !1330) | `bd52881b…5635e5` | Golden `bppu-djp-sample.xml` |

Lainnya: kode transaksi dan Jenis ID pembeli dari REF template Faktur v1.6.1 (via `coretax-object-codes-refs.js`,
knowledge-base); NSFP diterbitkan Coretax: PER-11/PJ/2025 Ps. 37 (referensi kepatuhan §4.3); batas 1.000 faktur per
unggahan: DDTC (sekunder, referensi kepatuhan §4.1).

## Memori (memory)

Semua baris pajak satu masa (formulir dan filter yang diminta) dimuat sekaligus beserta jurnal, baris jurnal, dan
kode pajaknya, lalu XML dibangun di memori. Untuk ribuan baris per masa ini cukup; e-Faktur juga dibagi per 1.000
faktur (`part`). Masa yang sangat besar: ekspor per `entity_id`/`branch_id`.

## Uji (tests)

`tests/Feature/CoretaxExportTest.php`: data diposting lewat buku besar lalu diekspor; hasilnya dibandingkan dengan
golden setelah C14N (e-Faktur = sampel DJP v1.4, BPPU = sampel resmi DJP, BP21/BPMP = baris contoh lembar DATA
konverter DJP yang ditulis berurutan sesuai XSD-nya karena DJP tidak menerbitkan sampel XML BP21/BPMP). Output BPPU,
BP21, BPMP juga divalidasi `schemaValidate()` terhadap XSD tertanam konverter DJP. Juga: escape XML, deterministik,
baris bernomor/dibatalkan dilewati, 422 per baris, sen ditolak, izin, API dan perintah.

## Belum terverifikasi (not verified)

- **XSD e-Faktur** (`TaxInvoice.xsd`) tidak diterbitkan di halaman DJP; struktur mengikuti sampel v1.4 + kolom template
  v1.6.1. Template v1.6.x tidak menambah elemen dibanding sampel v1.4 (menurut konverter knowledge-base), tetapi
  tidak ada XSD untuk memastikannya.
- **Jenis Dok. Referensi**: XSD tertanam BPPU v.3/BP21 v.4 hanya memuat 9 nilai (dengan ejaan `Announchment`,
  `DeedofEngangement`, `DeedofGeneralMeetingStakeholder`, plus `BankAccountNumber`), sedangkan lembar REF dan baris
  contoh DJP memakai 14 nilai (`Announcement`, `DeedOfEngagement`, `DeedOfGeneral`, `Other`, ...). Paket menerima
  daftar REF, yang juga menjadi daftar pilihan (data validation `REF!$F$19:$F$32`, 14 nilai) kolom "Jenis Dok.
  Referensi" lembar DATA konverter BPPU v.3 dan dipakai baris contoh BP21 v.4; nilai yang hanya ada di XSD ditolak. Nilai mana yang diterima Coretax
  saat impor belum diuji.
- Sampel e-Faktur DJP memakai `BuyerCountry` `IND` (kode India di daftar negara DJP) untuk pembeli ber-NPWP
  Indonesia; paket memakai `counterparty_country` apa adanya dan default `IDN`.
- Apakah Coretax menolak elemen opsional yang dihilangkan (paket selalu menulisnya kosong, seperti sampel).
- `Rate` PPh 21 harian di atas Rp2.500.000 (objek 21-100-30/31, REF deemed 50): buku besar menyimpan tarif efektif atas
  bruto, diekspor dengan `Deemed` 100; bila Coretax mengharuskan deemed 50 untuk objek itu, isi `deemed`/`rate` dari
  penyedia data.
- Tarif tanpa NPWP (PPh 23 x2, PPh 21 +20%): penerima tanpa NPWP/NIK tidak dapat diekspor (CounterpartTin wajib), jadi
  tarif kenaikan tidak pernah dikirim; perilaku Coretax untuk kasus itu di luar cakupan.
- Batas 1.000 faktur per file berasal dari sumber sekunder.

## Ditunda (deferred)

- **BPNR (PPh 26)**: memerlukan alamat, tanggal/tempat lahir, paspor/KITAS penerima, bukan bagian dari BPPU
  (kode objek 27-xxx tidak ada di REF BPPU). Baris `bupot_bpnr` tidak diekspor.
- **BPA1 (tahunan pegawai tetap)**: XSD A1 memerlukan komponen tahunan (gaji, tunjangan PPh, natura, THR/bonus, iuran
  pensiun, zakat, masa kerja, status pemotongan) yang tidak disimpan di baris pajak (penggajian Desember hanya
  menyimpan bruto setahun dan PPh terutang). Ditunda sampai ada sumber data komponen.
- BPSP / BPCY / DDBU, faktur pengganti, retur (nota retur keluaran/masukan, `sample-retur-faktur-pm`), dokumen lain,
  pengkreditan faktur masukan massal.
