# Pajak / Tax (5.0)

Bahasa Indonesia first, English summary in each section. Source of truth: the compliance reference
`knowledge-base/server/specs/2026-12-29-indonesia-accounting-tax-compliance-reference.md` (§3 mechanics, §4 Coretax,
§5 rounding, §6 calendar). Every seeded tax code cites its regulation in `acc_tax_codes.source`.

Paket ini adalah **penyusun (preparer)** data pajak: menghitung, menjurnal, dan menyimpan data faktur/bupot. Nomor
faktur (NSFP) dan nomor bupot diterbitkan DJP/Coretax, **disimpan, tidak pernah dibuat** oleh paket. Ekspor XML
Coretax menyusul di 5.1; datanya (§4 referensi) sudah tersimpan di `acc_journal_tax_lines`.

*The package prepares tax data: it computes, posts and stores faktur/bupot data. Faktur (NSFP) and bupot numbers come
from DJP/Coretax and are stored, never generated. Coretax XML export is 5.1; the fields it needs are stored already.*

## Konsep / Concepts

| Istilah | Arti | Where |
|---|---|---|
| Kode pajak (`acc_tax_codes`) | Tarif, skema, kode objek Coretax, kode transaksi faktur, peran akun; berlaku per tanggal (`effective_from`/`effective_to`) | `TaxCode::effective($code, $date)` |
| Baris pajak (`acc_journal_tax_lines`) | DPP, DPP Nilai Lain, tarif, jumlah, dapat dikreditkan, lawan transaksi (nama, NPWP 16, NIK, NITKU 22, negara), dokumen (jenis, nomor, tanggal, referensi), masa, masa pengkreditan, fasilitas, kode transaksi, kode objek | written by `journalByMapping()` from `items[].tax_lines` |
| Arah (`direction`) | `output` = kita memungut/memotong (PPN Keluaran, utang PPh); `input` = PPN Masukan atau PPh yang dipotong pihak lain (kredit pajak) | |
| Masa | `YYYY-MM`, default bulan tanggal jurnal. Keluaran/potongan tidak boleh sebelum masa transaksi; masukan maks. 3 masa dari masa transaksi | |
| Masa pengkreditan | PPN Masukan dapat dikreditkan pada masa faktur (tanggal faktur `document_date`, bila kosong masa baris) s.d. 3 masa sesudahnya (UU PPN Ps. 9(9)); di luar itu ditolak, juga saat tanggal faktur diisi kemudian. Faktur kode 07/08 tidak pernah dikreditkan (tidak ada PPN yang dibayar) | `credit_masa` |

**Versi kode pajak / versioning.** Kode yang sudah dipakai baris pajak tidak boleh diubah (409 `TAX_CODE_IN_USE`).
Buat versi baru: `POST tax-codes` dengan `code` sama dan `effective_from` lebih akhir; versi lama ditutup sehari
sebelumnya (ditolak bila versi lama sudah dipakai jurnal pada/sesudah tanggal itu). Versi bersambung tanpa celah atau
tumpang tindih, dan jenis pajak sama di semua versi. *A used code is never edited; post a new version. Versions are
contiguous (no gap, no overlap) and keep the same tax type.*

> **Tanggal default pembalikan jurnal pajak / default reversal date of tax journals (5.0).** Tanpa opsi `date`, jurnal
> yang memiliki baris pajak dibalik pada **tanggal aslinya** (`original`) bila periodenya masih terbuka, atau pada hari
> pertama **periode terbuka berikutnya** (`next_open_period`) bila periodenya sudah ditutup (sementara atau penuh) —
> bukan hari ini, agar pembatalan faktur Januari tidak jatuh ke masa Desember. Jurnal tanpa baris pajak tetap default
> `today`. Kirim `date` secara eksplisit (mis. `today` atau `2026-05-20`) untuk masa lain.
> *Without a `date` option, a journal with tax lines is reversed on its original date while its period is open,
> otherwise on the first day of the next open period; never "today", which would put a January cancellation into an
> unrelated masa. Journals without tax lines keep the `today` default. Pass `date` explicitly to choose another masa.*

**Pembalikan / reversal.** `JournalService::reverse($id, $alasan, $date, $options)` mencerminkan baris pajak pada jurnal balik
di masa pembalikan (= tanggal pembalikan, termasuk opsi `date` G1: `original`, `today`, `next_open_period`, tanggal) (masa yang sudah dilaporkan tidak berubah): default salinan negatif sebagai pembatalan
(`cancels_tax_line_id`, `reference_document_number` = nomor asli); dengan `tax_document` `{type: nota_retur, number,
date}` baris PPN/PPnBM faktur menjadi nota retur. Pembalikan dalam masa yang sama saling meniadakan. Membatalkan faktur yang sudah dilaporkan tetap memerlukan pembatalan
faktur di Coretax dan pembetulan SPT Masa PPN untuk masa aslinya; paket tidak membuat pembetulan itu. *Cancelling an
already-reported faktur still needs the cancellation in Coretax and an amended (pembetulan) SPT for the original masa.* HTTP:
`POST journals/{id}/reverse` menerima `tax_document`. *A reversal mirrors the tax lines in its own masa; a filed masa is
never restated.*

**Pembulatan / rounding.** DPP, DPP Nilai Lain, PPN, PPnBM, PPh dibulatkan ke rupiah penuh per dokumen
(`accounting.tax.rounding`: `half_up` default, `half_down`, `down`, `up`; PER-11/PJ/2025 Ps. 129; sumber berbeda soal
tepat Rp0,50, compliance §9 item 5). PKP tahunan dibulatkan ke bawah ribuan (UU PPh Ps. 17(4)). Semua bcmath.

**Validasi / validation** (pesan lang/id + lang/en): NPWP 16 digit (NPWP 15 digit lama dinormalisasi dengan awalan
`0`, §4.2), NIK 16, NITKU 22 dan diawali NPWP, nomor faktur 17 digit dengan 2 digit pertama = kode transaksi,
kode billing 15 digit, NTPN 16 karakter, masa `YYYY-MM`, negara ISO-3, kode objek `NN-NNN-NN` (wajib dari pemanggil
untuk kode tanpa kode objek: `PPH23_JASA_LAIN`, `PPH15_CHARTER_PENERBANGAN_DN`). Nomor/tanggal dokumen yang diisi
setelah posting divalidasi ulang di model. Baris pajak pada item bernilai nol ditolak (`JOURNAL_INVALID_LINE`).

**Tenancy, audit, guard database.** Kedua tabel memakai `tenant_id` (mode `column`: scope global, kunci unik
`(tenant_id, code, effective_from)`); seeding per tenant lewat `accounting:coa:seed --tenant=`. Perubahan kode pajak
(buat, versi baru, ubah) tercatat di `acc_audit_logs`. Di MySQL/PostgreSQL trigger menolak INSERT/UPDATE/DELETE baris
pajak jurnal *posted*, kecuali mengisi `document_number` / `document_date` yang masih NULL. *Both tables are
tenant-scoped; tax code changes are audited; database triggers freeze posted tax lines except the fill-once fields.*

## Kode pajak / Tax codes (seeded)

`TaxCodeSeeder` (dipanggil `AccountingSeeder`, insert-missing per `code` + `effective_from`). Nama: `lang/{id,en}/tax.php`.

| Kode | Jenis | Tarif | Catatan | Sumber |
|---|---|---|---|---|
| `PPN_UMUM` | PPN | 11% (1 Apr 2022 - 31 Des 2024, kode 01); 12% x DPP 11/12 (sejak 1 Jan 2025, kode 04) | kode 01/04 configurable `accounting.tax.ppn_umum_kode_transaksi` | UU HPP; PMK 131/2024 |
| `PPN_PEMUNGUT_PEMERINTAH` / `PPN_PEMUNGUT_LAINNYA` | PPN | 12% x 11/12, kode 02 / 03 | pembeli memungut; piutang tanpa PPN | UU PPN Ps. 16A |
| `PPN_MEWAH` | PPN | Jan 2025: 12% x 11/12; sejak 1 Feb 2025: 12% x harga penuh | dengan `ppnbm_rate` | PMK 131/2024 |
| `PPN_NILAI_LAIN_KHUSUS` | PPN | 12% x DPP rasio transaksi (`dpp_ratio`) | kode 04 | PMK 11/2025 |
| `PPN_BESARAN_TERTENTU` | PPN | persentase transaksi (`rate`) x harga | kode 05 | PMK 11/2025 |
| `PPN_DIBEBASKAN` | PPN | dilaporkan, tidak dipungut; PM tidak dapat dikreditkan | kode 08 | UU PPN Ps. 16B(3) |
| `PPN_TIDAK_DIPUNGUT`, `PPN_DTP` | PPN | dilaporkan, tidak dipungut; PM dapat dikreditkan | kode 07 + fasilitas | UU PPN Ps. 16B |
| `PPNBM` | PPnBM | per kelompok barang (10%-200%), `ppnbm_rate` per transaksi | atas DPP penuh | UU PPN Ps. 5, 8 |
| `PPH21_TER_A/B/C` | PPh 21 | TER bulanan PP 58/2023 (A: TK/0, TK/1, K/0; B: TK/2, TK/3, K/1, K/2; C: K/3) | tanpa NPWP +20%; 21-100-01 | PP 58/2023; PMK 168/2023 |
| `PPH21_TER_HARIAN` | PPh 21 | 0% s.d. Rp450.000/hari, 0,5% s.d. Rp2.500.000, di atasnya tarif Ps. 17 x 50% bruto harian | 21-100-24 / 21-100-30 | PMK 168/2023 |
| `PPH21_PASAL17` | PPh 21 | masa terakhir: Ps. 17 atas PKP setahun (dibulatkan ribuan) - TER Jan-Nov; PTKP, biaya jabatan 5% maks Rp6 jt | BPA1 | UU PPh Ps. 17 jo. UU HPP |
| `PPH21_BUKAN_PEGAWAI` | PPh 21 | Ps. 17 x 50% bruto per pembayaran | 21-100-07 | PMK 168/2023 |
| `PPH22_IMPOR_API` / `_NON_API` / `PPH22_BENDAHARA` / `PPH22_BUMN` | PPh 22 | 2,5% / 7,5% / 1,5% / 1,5% | tanpa NPWP x2 | PMK 34/2017 jo. |
| `PPH23_*` (dividen, bunga, royalti, hadiah 15%; sewa harta, jasa teknik/manajemen/konsultan/lain 2%) | PPh 23 | | tanpa NPWP x2; 24-1xx-xx; `JASA_LAIN`: kode objek dari pemanggil | UU PPh Ps. 23 |
| `PPH42_*` (sewa tanah/bangunan 10%, konstruksi 1,75/2,65/4%, konsultan konstruksi 3,5/6%, bunga deposito 20%, pengalihan tanah/bangunan 2,5%, dividen OP 10%, UMKM 0,5%) | PPh 4(2) final | | 28-4xx-xx | PP 34/2017, PP 9/2022, PP 34/2016, PP 55/2022 jo. PP 20/2026 |
| `PPH15_*` (pelayaran DN 1,2%, pelayaran/penerbangan LN 2,64%, carter penerbangan DN 1,8%) | PPh 15 | | carter: kode objek dari pemanggil | KMK 416/417/475 1996 |
| `PPH26_*` (dividen, bunga, royalti, sewa, jasa) | PPh 26 | 20%; tarif P3B via `rate` + `facility_code` (SKD) | 27-1xx-xx | UU PPh Ps. 26 |
| `PPH25` | PPh 25 | angsuran (jumlah dari `pph25Installment()`) | | UU PPh Ps. 25 |
| `PPH_BADAN` | PPh Badan | 22% + fasilitas Ps. 31E | | UU PPh Ps. 17(1)(b), 31E |

**PP 20/2026 (UMKM):** ketentuan peralihan belum terverifikasi (sumber berbeda); kelayakan wajib pajak tidak diperiksa
paket. *Eligibility for the 0.5% regime is not enforced; the transition rules conflict between sources.*

## Kalkulator / Calculator: `Accounting::tax()`

```php
$tax = Accounting::tax();
$tax->ppn('1000000', 'PPN_UMUM', '2026-03-10');
// ['dpp' => '1000000.00', 'dpp_nilai_lain' => '916667.00', 'rate' => '12', 'ppn' => '110000.00', 'kode_transaksi' => '04', 'total' => '1110000.00', ...]
$tax->withholding('PPH23_JASA_TEKNIK', '10000000', hasNpwp: false, date: '2026-03-10');   // amount 400000.00 (x2)
$tax->pph21Monthly('10000000', 'TK/0');                                                   // TER A 2% = 200000.00
$tax->pph21Daily('1000000');                                                              // 0,5% = 5000.00
$tax->pph21Annual(['gross' => '120000000', 'ptkp_status' => 'TK/0', 'withheld' => '2200000']); // last_masa_amount 800000.00
$tax->corporateIncomeTax(pkp: '1000000000', turnover: '10000000000');                      // 167200000.00 (Ps. 31E)
$tax->pph25Installment('120000000', '24000000');                                          // 8000000.00
$tax->deferredTax('1000000');                                                             // 220000.00
```

Semua input angka berupa string/int (bukan float), keluaran string desimal.

## Templat jurnal / Posting templates: `Accounting::taxPosting()`

Semua templat memposting lewat `JournalService::journalByMapping()` (layanan `TAX_*`, baris via peran akun), sehingga
keseimbangan, kunci periode, `idempotency_key` dan imutabilitas berlaku; baris pajak ditulis dalam transaksi yang sama.
Kunci umum: `trx_date`, `idempotency_key`, `reference_no`, `description`, `source_type`, `source_id`, `entity_id`,
`branch_id`, `counterparty` {name, npwp, nik, nitku, country, id_type}, `document_number`, `document_date`,
`facility_code`. Akun dinamis: `*_account_id`. Contoh angka = tes `tests/Feature/TaxPostingTest.php`.

| Metode | Jurnal (contoh) |
|---|---|
| `salesWithPpn(['price' => 1000000])` (§3.8) | Dr Piutang Usaha 1.110.000 / Cr Pendapatan 1.000.000 / Cr PPN Keluaran 110.000 |
| `salesWithPpn([... 'tax_code' => 'PPN_PEMUNGUT_PEMERINTAH'])` | Dr Piutang 1.000.000 / Dr PPN Dipungut oleh Pemungut 110.000 / Cr Pendapatan 1.000.000 / Cr PPN Keluaran 110.000 |
| `salesWithPpn([... 'tax_code' => 'PPN_DIBEBASKAN'])` | Dr Piutang 1.000.000 / Cr Pendapatan 1.000.000 (PPN 110.000 hanya di baris pajak, kode 08) |
| `salesWithPpn([... 'tax_code' => 'PPN_MEWAH', 'ppnbm_rate' => 20])` | Dr Piutang 1.320.000 / Cr Pendapatan 1.000.000 / Cr PPN Keluaran 120.000 / Cr PPnBM Terutang 200.000 |
| `salesReturn(['price' => 200000, 'reference_document_number' => '<faktur>'])` | Dr Retur Penjualan 200.000 / Dr PPN Keluaran 22.000 / Cr Piutang 222.000 (masa retur) |
| `purchaseWithPpn(['price' => 10000000, 'withholding' => ['tax_code' => 'PPH23_JASA_TEKNIK']])` (§3.8) | Dr Beban Jasa 10.000.000 / Dr PPN Masukan 1.100.000 / Cr Utang Usaha 10.900.000 / Cr Utang PPh 23 200.000 |
| `purchaseWithPpn([... 'creditable' => false])` | PPN dikapitalisasi/dibebankan ke akun biaya: Dr Beban 11.100.000 / Cr Utang Usaha |
| `purchaseReturn(['price' => 1000000, ...])` | Dr Utang Usaha 1.110.000 / Cr Persediaan 1.000.000 / Cr PPN Masukan 110.000 |
| `ppnNetting('2026-03')` (lihat catatan netting di bawah) | Dr PPN Keluaran (neto retur) / Cr PPN Masukan (dikreditkan masa ini) / Cr PPN Dipungut oleh Pemungut / Cr PPN Lebih Bayar (kompensasi) / Cr PPN Kurang Bayar; bila negatif Dr PPN Lebih Bayar. Angka neto negatif (pembalikan di masa berikutnya) dibalik sisinya. Tanggal akhir masa, idempoten per masa (dan `entity_id`) |
| `vendorPaymentWithholding(['amount' => 10000000, 'withholding' => ['tax_code' => 'PPH42_SEWA_TANAH_BANGUNAN', 'gross' => 10000000]])` (`gross` = DPP, wajib) | Dr Utang Usaha 10.000.000 / Cr Bank 9.000.000 / Cr Utang PPh 4(2) 1.000.000 |
| `customerPaymentWithholding(['amount' => 11100000, 'withholding' => ['tax_code' => 'PPH23_JASA_TEKNIK', 'gross' => 10000000]])` | Dr Bank 10.900.000 / Dr PPh 23 Dibayar di Muka 200.000 / Cr Piutang 11.100.000 (PPh final: Dr Beban PPh Final) |
| `payroll(['employees' => [...]])` | Dr Beban Gaji (bruto + BPJS pemberi kerja) / Cr Utang PPh 21 / Cr Utang BPJS / Cr Utang Gaji (neto); masa terakhir via `annual` (BPA1, bisa lebih potong: Dr Utang PPh 21); `dtp` = PPh 21 DTP dibayarkan ke pegawai |
| `pph25Installment(['amount' => 8000000])` | Dr PPh 25 Dibayar di Muka / Cr Bank |
| `currentIncomeTax(['year' => 2026, 'current_tax' => 30000000])` | Dr Beban Pajak Kini 30.000.000 / Cr PPh 22/23/24/25 Dibayar di Muka (saldo akhir tahun) / Cr Utang PPh 29 (atau Dr Klaim PPh Badan Lebih Bayar) |
| `deferredTax(['kind' => 'asset', 'temporary_difference' => 1000000])` | Dr Aset Pajak Tangguhan 220.000 / Cr Beban (Manfaat) Pajak Tangguhan 220.000 (tidak untuk SAK EMKM) |
| `attachDocument($taxLineId, $nomor, $tanggal)` | mengisi nomor faktur/bupot yang diterbitkan DJP setelah posting (sekali, bila masih kosong) |

**Netting dan PPh kini dihitung ulang setiap kali / settlements are always recomputed.** `ppnNetting` dan
`currentIncomeTax`: angka sama -> jurnal yang sudah diposting dikembalikan; angka berbeda (posting terlambat) -> 409
`TAX_NETTING_OUTDATED` dengan angka terposting, angka sekarang dan selisih per peran akun (field JSON `posted`,
`current`, `delta` pada body error, di kedua mode envelope); balik jurnal itu, lalu
jalankan ulang -> jurnal baru dengan kunci `...:v2`, `:v3`. Kompensasi lebih bayar dan kredit PPh dihitung tanpa semua
jurnal keluarga kunci itu (semua versi dan pembaliknya, apa pun tanggal pembalikannya). Netting PPN per NPWP (`entity_id`); `branch_id` ditolak (422).
*Same figures return the posted journal; different figures are a 409 with the delta; after reversing, the period is
re-settled under a versioned key.*

**Draf / drafts.** `journalManual()` dan `updateDraft()` menerima `details.*.tax_lines`. `updateDraft()` pada draf yang
punya baris pajak wajib mengirim ulang `tax_lines` (array kosong untuk menghapus), selain itu 409 `TAX_LINES_REQUIRED`;
`deleteDraft()` ikut menghapus baris pajaknya.

Catatan: PPnBM tidak ikut dikompensasikan pada `ppnNetting` (disetor terpisah). Pada pemungut (02/03) hanya PPN
yang ke akun kliring; PPnBM tetap di piutang. Penjualan harga termasuk PPN belum didukung (hitung DPP dulu).

## Laporan / Reports: `Accounting::taxReports()` dan HTTP

| Endpoint (`GET`, prefix `api/accounting`) | Metode | Isi |
|---|---|---|
| `tax/reports/ppn-masa?masa=` | `ppnMasa()` / `ppnSummary()` | Rekapitulasi PPN Masa per bagian x kode transaksi + kompensasi (kurang/lebih bayar sebelum kompensasi masa lalu) |
| `tax/reports/pph-masa?masa=&direction=output\|input` | `pphMasa()` | Rekap PPh potput per jenis x kode objek |
| `tax/reports/bupot?masa=&tax_type=` | `bupotRegister()` | Daftar bukti potong |
| `tax/reports/fiscal-reconciliation?year=` | `fiscalReconciliation()` | Rekonsiliasi fiskal dari `fiscal_treatment` akun (koreksi positif/negatif; beda waktu/sebagian ditandai `needs_review`); PKP sebelum kompensasi kerugian |
| `tax/reports/calendar?year=` | `calendar()` | Batas waktu: PPh 21/26 dan Unifikasi setor 15 / lapor 20 bulan berikutnya (setor 10 sebelum 2025, PMK 242/2014); PPh 25 setor 15; PPN setor + lapor akhir bulan berikutnya; e-Faktur unggah 20; SPT Tahunan Badan + PPh 29 akhir bulan ke-4 setelah tahun buku; SPT Tahunan OP 31 Maret; BPA1 sebulan setelah masa terakhir. Sabtu/Minggu digeser ke Senin; **hari libur nasional tidak diterapkan** (`holiday_shift_applied: false`) |
| `tax-codes` (GET/POST), `tax-codes/{id}` (GET/PUT) | | CRUD kode pajak, `?date=` = versi berlaku |

Laporan membaca baris pajak semua jurnal *posted*, termasuk jurnal balik (baris cerminannya ada di masa pembalikan).
Filter `entity_id` / `branch_id` (kolom jurnal G1; `ppnNetting($masa, ['entity_id' => ...])` per entitas, kunci
idempotensi `tax:ppn-netting:<masa>:<entity>`). Label mengikuti
`accounting.default_language`, sama dengan header CSV. `format=csv` (perlu `Accounting.TaxReports.Export`): UTF-8 BOM,
header berbahasa Indonesia (`lang/id/tax.php` `columns`), Rekap PPN diakhiri ringkasan kompensasi, sel teks diamankan
dari formula injection.

## Sumber / Sources

PMK 131/2024, PMK 11/2025, PMK 81/2024 Ps. 94, PER-11/PJ/2025 Ps. 37, 44, 129, PER-12/PJ/2026, PP 58/2023, PMK
168/2023, PMK 105/2025, UU PPh Ps. 4(2), 15, 17, 21, 22, 23, 25, 26, 29, 31E (jo. UU HPP), UU PPN Ps. 9, 16A, 16B,
PP 34/2016, PP 34/2017, PP 9/2022, PP 55/2022 jo. PP 20/2026, PSAK 212, DJP Coretax converter templates (BPPU v.3,
BP21 v.4, BPMP v.3, BPNR v.2, Faktur v1.6.1). Details and confidence tags: compliance reference.

**Belum terverifikasi / not confirmed (configurable or flagged):** kode 01 vs 04 untuk penjualan 11/12; pembulatan
tepat Rp0,50; PTKP status HB (diperlakukan seperti TK); peralihan PP 20/2026; tarif PPnBM per kelompok (diisi per
transaksi); kode objek `PPH23_JASA_LAIN` dan carter penerbangan DN (diisi pemanggil); daftar hari libur. Tabel TER,
TER harian (di atas Rp2.500.000: Ps. 17 x 50% bruto), PTKP dan biaya jabatan sudah diverifikasi terhadap
[PP 58/2023](https://peraturan.bpk.go.id/Download/332609/PP%20Nomor%2058%20Tahun%202023.pdf) / PMK 168/2023.
