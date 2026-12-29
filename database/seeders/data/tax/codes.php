<?php

/*
 * Indonesian tax codes (5.0 G3), seeded insert-missing into acc_tax_codes by TaxCodeSeeder (key: code + from).
 * Source of truth: compliance reference 2026-12-29 §3 (mechanics), §4 (Coretax codes), §6 (deadlines).
 * Confidence tags as in that reference: [P] primary, [S] secondary, [K] statutory domain knowledge.
 * Object codes: DJP converter templates BPPU v.3 / BP21 v.4 / BPMP v.3 / BPNR v.2 (g15-coretax-templates) [P].
 * Names: lang/{id,en}/tax.php `codes.<code>`.
 *
 * Row keys: code, type (TaxCode::TYPES), scheme, rate (percent; null = per transaction), dpp ([num, den] DPP
 * Nilai Lain), base (percent of gross, default 100), npwp (multiplier when the payee has no NPWP), object
 * (Coretax object code), kode (faktur kode transaksi), doc (document type), creditable (PPN Masukan), final,
 * role / role_input (account role keys, database/seeders/data/coa/roles.php), params, from, to, source.
 */

$ppn = ['type' => 'ppn', 'doc' => 'faktur', 'role' => 'ppn_keluaran', 'role_input' => 'ppn_masukan'];
$pph23 = ['type' => 'pph23', 'npwp' => 2, 'doc' => 'bupot_bppu', 'role' => 'utang_pph23', 'role_input' => 'pph23_dibayar_di_muka', 'from' => '2009-01-01', 'source' => 'UU PPh Ps. 23(1),(1a) [K]; object code DJP BPPU v.3 [P]'];
$pph42 = ['type' => 'pph4_2', 'final' => true, 'doc' => 'bupot_bppu', 'role' => 'utang_pph4_2', 'role_input' => 'beban_pph_final'];
$pph15 = ['type' => 'pph15', 'final' => true, 'doc' => 'bupot_bppu', 'role' => 'utang_pph15', 'role_input' => 'beban_pph_final', 'from' => '1996-01-01'];
$pph22 = ['type' => 'pph22', 'npwp' => 2, 'doc' => 'bupot_bppu', 'role' => 'utang_pph22', 'role_input' => 'pph22_dibayar_di_muka', 'from' => '2017-01-01'];
$pph26 = ['type' => 'pph26', 'rate' => 20, 'doc' => 'bupot_bpnr', 'role' => 'utang_pph26', 'from' => '2009-01-01', 'source' => 'UU PPh Ps. 26 [K]; treaty (P3B) rate via rate override + SKD/CoD facility_code; object code DJP BPNR v.2 [P]'];
$pph21 = ['type' => 'pph21', 'npwp' => 1.2, 'role' => 'utang_pph21', 'from' => '2024-01-01'];

// PP 58/2023 Lampiran (TER bulanan), effective 1 Jan 2024: [upper bound of monthly gross (inclusive), rate %];
// last bracket has no bound. Verified against https://peraturan.bpk.go.id/Download/332609/PP%20Nomor%2058%20Tahun%202023.pdf
$terA = [[5400000, '0'], [5650000, '0.25'], [5950000, '0.5'], [6300000, '0.75'], [6750000, '1'], [7500000, '1.25'], [8550000, '1.5'], [9650000, '1.75'], [10050000, '2'], [10350000, '2.25'], [10700000, '2.5'], [11050000, '3'], [11600000, '3.5'], [12500000, '4'], [13750000, '5'], [15100000, '6'], [16950000, '7'], [19750000, '8'], [24150000, '9'], [26450000, '10'], [28000000, '11'], [30050000, '12'], [32400000, '13'], [35400000, '14'], [39100000, '15'], [43850000, '16'], [47800000, '17'], [51400000, '18'], [56300000, '19'], [62200000, '20'], [68600000, '21'], [77500000, '22'], [89000000, '23'], [103000000, '24'], [125000000, '25'], [157000000, '26'], [206000000, '27'], [337000000, '28'], [454000000, '29'], [550000000, '30'], [695000000, '31'], [910000000, '32'], [1400000000, '33'], [null, '34']];
$terB = [[6200000, '0'], [6500000, '0.25'], [6850000, '0.5'], [7300000, '0.75'], [9200000, '1'], [10750000, '1.5'], [11250000, '2'], [11600000, '2.5'], [12600000, '3'], [13600000, '4'], [14950000, '5'], [16400000, '6'], [18450000, '7'], [21850000, '8'], [26000000, '9'], [27700000, '10'], [29350000, '11'], [31450000, '12'], [33950000, '13'], [37100000, '14'], [41100000, '15'], [45800000, '16'], [49500000, '17'], [53800000, '18'], [58500000, '19'], [64000000, '20'], [71000000, '21'], [80000000, '22'], [93000000, '23'], [109000000, '24'], [129000000, '25'], [163000000, '26'], [211000000, '27'], [374000000, '28'], [459000000, '29'], [555000000, '30'], [704000000, '31'], [957000000, '32'], [1405000000, '33'], [null, '34']];
$terC = [[6600000, '0'], [6950000, '0.25'], [7350000, '0.5'], [7800000, '0.75'], [8850000, '1'], [9800000, '1.25'], [10950000, '1.5'], [11200000, '1.75'], [12050000, '2'], [12950000, '3'], [14150000, '4'], [15550000, '5'], [17050000, '6'], [19500000, '7'], [22700000, '8'], [26600000, '9'], [28100000, '10'], [30100000, '11'], [32600000, '12'], [35400000, '13'], [38900000, '14'], [43000000, '15'], [47400000, '16'], [51200000, '17'], [55800000, '18'], [60400000, '19'], [66700000, '20'], [74500000, '21'], [83200000, '22'], [95600000, '23'], [110000000, '24'], [134000000, '25'], [169000000, '26'], [221000000, '27'], [390000000, '28'], [463000000, '29'], [561000000, '30'], [709000000, '31'], [965000000, '32'], [1419000000, '33'], [null, '34']];

// UU PPh Ps. 17(1)(a) as amended by UU HPP (from 2022): annual PKP brackets [upper bound, rate %] [K].
$pasal17 = [[60000000, '5'], [250000000, '15'], [500000000, '25'], [5000000000, '30'], [null, '35']];

return [
    // ---------------------------------------------------------------- PPN (UU PPN as amended by UU HPP)
    // Before 2025: 11% on the full price (UU HPP, 1 Apr 2022 - 31 Dec 2024) [K].
    ['code' => 'PPN_UMUM', 'scheme' => 'umum', 'rate' => 11, 'kode' => '01', 'creditable' => true, 'from' => '2022-04-01', 'to' => '2024-12-31', 'source' => 'UU PPN Ps. 7(1)(a) jo. UU HPP [K]'] + $ppn,
    // From 2025: 12% x DPP Nilai Lain 11/12 for non-luxury goods/services. Kode 04 per DJP converter practice;
    // the 01-vs-04 choice is unconfirmed (compliance §4.3, §9 item 6): override with config accounting.tax.ppn_umum_kode_transaksi.
    ['code' => 'PPN_UMUM', 'scheme' => 'umum', 'rate' => 12, 'dpp' => [11, 12], 'kode' => '04', 'creditable' => true, 'from' => '2025-01-01', 'source' => 'PMK 131/2024 [P]'] + $ppn,
    // Collectors (pemungut): the buyer withholds and remits the PPN; seller's receivable excludes it.
    ['code' => 'PPN_PEMUNGUT_PEMERINTAH', 'scheme' => 'umum', 'rate' => 12, 'dpp' => [11, 12], 'kode' => '02', 'creditable' => true, 'from' => '2025-01-01', 'source' => 'UU PPN Ps. 16A; PMK 131/2024 [S]'] + $ppn,
    ['code' => 'PPN_PEMUNGUT_LAINNYA', 'scheme' => 'umum', 'rate' => 12, 'dpp' => [11, 12], 'kode' => '03', 'creditable' => true, 'from' => '2025-01-01', 'source' => 'UU PPN Ps. 16A; UU KUP Ps. 32A [S]'] + $ppn,
    // Luxury (PPnBM objects): January 2025 transition at effective 11% (11/12), then 12% on the full price.
    ['code' => 'PPN_MEWAH', 'scheme' => 'mewah_penuh', 'rate' => 12, 'dpp' => [11, 12], 'kode' => '01', 'creditable' => true, 'from' => '2025-01-01', 'to' => '2025-01-31', 'source' => 'PMK 131/2024 Ps. 2-3 (transisi Januari 2025) [P]'] + $ppn,
    ['code' => 'PPN_MEWAH', 'scheme' => 'mewah_penuh', 'rate' => 12, 'kode' => '01', 'creditable' => true, 'from' => '2025-02-01', 'source' => 'PMK 131/2024 [P]'] + $ppn,
    // Own "nilai lain" bases (e.g. used vehicles, KMS): DPP ratio given per transaction (option dpp_ratio).
    ['code' => 'PPN_NILAI_LAIN_KHUSUS', 'scheme' => 'nilai_lain_khusus', 'rate' => 12, 'kode' => '04', 'creditable' => true, 'from' => '2025-01-01', 'source' => 'PMK 11/2025 (nilai lain, berlaku 4 Feb 2025) [S]'] + $ppn,
    // Besaran tertentu (fixed-percentage PPN, e.g. LPG, travel agents): rate given per transaction (option rate).
    ['code' => 'PPN_BESARAN_TERTENTU', 'scheme' => 'besaran_tertentu', 'rate' => null, 'kode' => '05', 'creditable' => true, 'from' => '2025-01-01', 'source' => 'PMK 11/2025 (besaran tertentu) [S]'] + $ppn,
    // Facilities: dibebaskan (08) = input VAT not creditable; tidak dipungut / DTP (07) = creditable. No PPN collected.
    ['code' => 'PPN_DIBEBASKAN', 'scheme' => 'dibebaskan', 'rate' => 12, 'dpp' => [11, 12], 'kode' => '08', 'creditable' => false, 'from' => '2025-01-01', 'source' => 'UU PPN Ps. 16B(3) [K]; kode 08 [P]'] + $ppn,
    ['code' => 'PPN_TIDAK_DIPUNGUT', 'scheme' => 'tidak_dipungut', 'rate' => 12, 'dpp' => [11, 12], 'kode' => '07', 'creditable' => true, 'from' => '2025-01-01', 'source' => 'UU PPN Ps. 16B [K]; kode 07 [P]'] + $ppn,
    ['code' => 'PPN_DTP', 'scheme' => 'dtp', 'rate' => 12, 'dpp' => [11, 12], 'kode' => '07', 'creditable' => true, 'from' => '2025-01-01', 'source' => 'PPN DTP PMK (rumah tapak/susun s.d. 31 Des 2027; nomor PMK belum diverifikasi) [S]'] + $ppn,

    // ---------------------------------------------------------------- PPnBM: rate per goods group (10%-200%, UU PPN Ps. 8 jo. UU HPP);
    // the group rates live in PP/PMK per goods type, so the rate is given per transaction.
    ['code' => 'PPNBM', 'type' => 'ppnbm', 'scheme' => 'tarif', 'rate' => null, 'doc' => 'faktur', 'role' => 'ppnbm_terutang', 'from' => '2009-01-01', 'source' => 'UU PPN Ps. 5, 8 jo. UU HPP [K]'],

    // ---------------------------------------------------------------- PPh 21 (PP 58/2023, PMK 168/2023)
    ['code' => 'PPH21_TER_A', 'scheme' => 'ter_bulanan', 'object' => '21-100-01', 'doc' => 'bupot_bpmp', 'params' => ['category' => 'A', 'ptkp' => ['TK/0', 'TK/1', 'K/0'], 'brackets' => $terA], 'source' => 'PP 58/2023 Lampiran; PMK 168/2023 [S/K]; UU PPh Ps. 21(5a) +20% [K]'] + $pph21,
    ['code' => 'PPH21_TER_B', 'scheme' => 'ter_bulanan', 'object' => '21-100-01', 'doc' => 'bupot_bpmp', 'params' => ['category' => 'B', 'ptkp' => ['TK/2', 'TK/3', 'K/1', 'K/2'], 'brackets' => $terB], 'source' => 'PP 58/2023 Lampiran; PMK 168/2023 [S/K]'] + $pph21,
    ['code' => 'PPH21_TER_C', 'scheme' => 'ter_bulanan', 'object' => '21-100-01', 'doc' => 'bupot_bpmp', 'params' => ['category' => 'C', 'ptkp' => ['K/3'], 'brackets' => $terC], 'source' => 'PP 58/2023 Lampiran; PMK 168/2023 [S/K]'] + $pph21,
    // Daily/weekly/piece-rate workers: 0% up to Rp450.000/day, 0.5% up to Rp2.500.000/day, above: Ps. 17 rates x 50% of the daily gross (PMK 168/2023 Ps. 12(2)(b), 16(2)(b)).
    ['code' => 'PPH21_TER_HARIAN', 'scheme' => 'ter_harian', 'object' => '21-100-24', 'doc' => 'bupot_bp21', 'params' => ['brackets' => [[450000, '0'], [2500000, '0.5']], 'above_object' => '21-100-30', 'above_base_percent' => 50], 'source' => 'PP 58/2023 Ps. 2; PMK 168/2023 [S]'] + $pph21,
    // Last masa (December or leaving month): annual Ps. 17 tax on PKP (rounded down to thousands) minus TER withheld.
    ['code' => 'PPH21_PASAL17', 'scheme' => 'pasal17', 'object' => '21-100-01', 'doc' => 'bupot_bpa1', 'params' => [
        'brackets' => $pasal17,
        // PTKP per year (PMK 101/2016, unchanged by UU HPP) [K]; HB (hidup berpisah) uses the TK amounts (assumption, verify).
        'ptkp' => ['base' => 54000000, 'married' => 4500000, 'dependent' => 4500000, 'max_dependents' => 3],
        // Biaya jabatan 5%, max Rp6.000.000/year (Rp500.000 per month worked) (PMK 250/2008) [K].
        'biaya_jabatan' => ['rate' => '5', 'monthly_max' => 500000],
    ], 'source' => 'UU PPh Ps. 17(1)(a), 17(4) jo. UU HPP; PMK 168/2023 Lampiran; PER-11/PJ/2025 Ps. 7(2) [S/K]'] + $pph21,
    // Non-employees (bukan pegawai): Ps. 17 rates on 50% of gross, per payment.
    ['code' => 'PPH21_BUKAN_PEGAWAI', 'scheme' => 'bukan_pegawai', 'base' => 50, 'object' => '21-100-07', 'doc' => 'bupot_bp21', 'params' => ['brackets' => $pasal17], 'source' => 'PMK 168/2023 [K]; object code DJP BP21 v.4 (21-100-07 tenaga ahli; use 21-100-18..23 per payee type) [P]'] + $pph21,

    // ---------------------------------------------------------------- PPh 22 (PMK 34/2017 jo. amendments) [K]
    // Imports are collected by customs (no BPPU object code); the importer books PPh 22 dibayar di muka.
    ['code' => 'PPH22_IMPOR_API', 'scheme' => 'tarif', 'rate' => 2.5, 'doc' => 'ssp', 'source' => 'PMK 34/2017 jo. perubahannya [K]'] + $pph22,
    ['code' => 'PPH22_IMPOR_NON_API', 'scheme' => 'tarif', 'rate' => 7.5, 'doc' => 'ssp', 'source' => 'PMK 34/2017 jo. perubahannya [K]'] + $pph22,
    ['code' => 'PPH22_BENDAHARA', 'scheme' => 'tarif', 'rate' => 1.5, 'object' => '22-910-01', 'source' => 'PMK 34/2017 [K]; object code DJP BPPU v.3 [P]'] + $pph22,
    ['code' => 'PPH22_BUMN', 'scheme' => 'tarif', 'rate' => 1.5, 'object' => '22-900-01', 'source' => 'PMK 34/2017 jo. perubahannya [K]; object code DJP BPPU v.3 [P]'] + $pph22,

    // ---------------------------------------------------------------- PPh 23: 15% / 2% of DPP excl. PPN, x2 without NPWP
    ['code' => 'PPH23_DIVIDEN', 'scheme' => 'tarif', 'rate' => 15, 'object' => '24-101-01'] + $pph23,
    ['code' => 'PPH23_BUNGA', 'scheme' => 'tarif', 'rate' => 15, 'object' => '24-102-01'] + $pph23,
    ['code' => 'PPH23_ROYALTI', 'scheme' => 'tarif', 'rate' => 15, 'object' => '24-103-01'] + $pph23,
    ['code' => 'PPH23_HADIAH', 'scheme' => 'tarif', 'rate' => 15, 'object' => '24-100-01'] + $pph23,
    ['code' => 'PPH23_SEWA_HARTA', 'scheme' => 'tarif', 'rate' => 2, 'object' => '24-100-02'] + $pph23,
    ['code' => 'PPH23_JASA_TEKNIK', 'scheme' => 'tarif', 'rate' => 2, 'object' => '24-104-01'] + $pph23,
    ['code' => 'PPH23_JASA_MANAJEMEN', 'scheme' => 'tarif', 'rate' => 2, 'object' => '24-104-02'] + $pph23,
    ['code' => 'PPH23_JASA_KONSULTAN', 'scheme' => 'tarif', 'rate' => 2, 'object' => '24-104-03'] + $pph23,
    ['code' => 'PPH23_JASA_LAIN', 'scheme' => 'tarif', 'rate' => 2, 'object' => null] + $pph23, // pick the 24-104-xx object of the service on the tax line

    // ---------------------------------------------------------------- PPh 4(2) final (no NPWP surcharge)
    ['code' => 'PPH42_SEWA_TANAH_BANGUNAN', 'scheme' => 'tarif', 'rate' => 10, 'object' => '28-403-02', 'from' => '2017-01-01', 'source' => 'PP 34/2017 [K]; object code DJP BPPU v.3 [P]'] + $pph42,
    ['code' => 'PPH42_KONSTRUKSI_KECIL', 'scheme' => 'tarif', 'rate' => 1.75, 'object' => '28-409-43', 'from' => '2022-02-21', 'source' => 'PP 9/2022 [K]; DJP BPPU v.3 [P]'] + $pph42,
    ['code' => 'PPH42_KONSTRUKSI_SERTIFIKAT', 'scheme' => 'tarif', 'rate' => 2.65, 'object' => '28-409-45', 'from' => '2022-02-21', 'source' => 'PP 9/2022 [K]; DJP BPPU v.3 [P]'] + $pph42,
    ['code' => 'PPH42_KONSTRUKSI_TANPA_SERTIFIKAT', 'scheme' => 'tarif', 'rate' => 4, 'object' => '28-409-44', 'from' => '2022-02-21', 'source' => 'PP 9/2022 [K]; DJP BPPU v.3 [P]'] + $pph42,
    ['code' => 'PPH42_KONSTRUKSI_TERINTEGRASI_SERTIFIKAT', 'scheme' => 'tarif', 'rate' => 2.65, 'object' => '28-409-25', 'from' => '2022-02-21', 'source' => 'PP 9/2022 [K]; DJP BPPU v.3 [P]'] + $pph42,
    ['code' => 'PPH42_KONSTRUKSI_TERINTEGRASI_TANPA_SERTIFIKAT', 'scheme' => 'tarif', 'rate' => 4, 'object' => '28-409-26', 'from' => '2022-02-21', 'source' => 'PP 9/2022 [K]; DJP BPPU v.3 [P]'] + $pph42,
    ['code' => 'PPH42_KONSULTAN_KONSTRUKSI_SERTIFIKAT', 'scheme' => 'tarif', 'rate' => 3.5, 'object' => '28-409-27', 'from' => '2022-02-21', 'source' => 'PP 9/2022 [K]; DJP BPPU v.3 [P]'] + $pph42,
    ['code' => 'PPH42_KONSULTAN_KONSTRUKSI_TANPA_SERTIFIKAT', 'scheme' => 'tarif', 'rate' => 6, 'object' => '28-409-28', 'from' => '2022-02-21', 'source' => 'PP 9/2022 [K]; DJP BPPU v.3 [P]'] + $pph42,
    ['code' => 'PPH42_BUNGA_DEPOSITO', 'scheme' => 'tarif', 'rate' => 20, 'object' => '28-404-01', 'from' => '2009-01-01', 'source' => 'PP 131/2000 jo. UU HPP [K]; DJP BPPU v.3 [P]'] + $pph42,
    ['code' => 'PPH42_PENGALIHAN_TANAH_BANGUNAN', 'scheme' => 'tarif', 'rate' => 2.5, 'object' => '28-402-01', 'from' => '2016-09-08', 'source' => 'PP 34/2016 [K]; DJP BPPU v.3 [P]'] + $pph42,
    ['code' => 'PPH42_DIVIDEN_OP', 'scheme' => 'tarif', 'rate' => 10, 'object' => '28-419-01', 'from' => '2021-11-02', 'source' => 'UU PPh Ps. 4(2) jo. UU HPP [K]; DJP BPPU v.3 [P]'] + $pph42,
    // PP 55/2022 jo. PP 20/2026: 0.5% of monthly gross turnover (<= Rp4,8 miliar/year), self-paid (BPSP) or withheld with
    // Surat Keterangan. TRANSITION UNCERTAIN: PP 20/2026 Pasal II details conflict between sources (compliance §3.3, §9 item 3);
    // eligibility (entity type, time limit) is NOT enforced here: the app decides whether the taxpayer may use it.
    ['code' => 'PPH42_UMKM', 'scheme' => 'tarif', 'rate' => 0.5, 'object' => '28-423-01', 'doc' => 'bupot_bpsp', 'from' => '2022-12-20', 'source' => 'PP 55/2022 jo. PP 20/2026 (berlaku 22 Apr 2026; ketentuan peralihan belum terverifikasi) [S]'] + $pph42,

    // ---------------------------------------------------------------- PPh 15 (deemed profit, final)
    ['code' => 'PPH15_PELAYARAN_DN', 'scheme' => 'tarif', 'rate' => 1.2, 'object' => '28-410-01', 'source' => 'KMK 416/1996 [K]; DJP BPPU v.3 [P]'] + $pph15,
    ['code' => 'PPH15_PELAYARAN_PENERBANGAN_LN', 'scheme' => 'tarif', 'rate' => 2.64, 'object' => '28-411-01', 'source' => 'KMK 417/1996 [K]; DJP BPPU v.3 [P]'] + $pph15,
    ['code' => 'PPH15_CHARTER_PENERBANGAN_DN', 'scheme' => 'tarif', 'rate' => 1.8, 'object' => null, 'source' => 'KMK 475/1996 [K]; object code not found in BPPU v.3 refs'] + $pph15,

    // ---------------------------------------------------------------- PPh 26 (non-residents)
    ['code' => 'PPH26_DIVIDEN', 'scheme' => 'tarif', 'object' => '27-101-01'] + $pph26,
    ['code' => 'PPH26_BUNGA', 'scheme' => 'tarif', 'object' => '27-102-01'] + $pph26,
    ['code' => 'PPH26_ROYALTI', 'scheme' => 'tarif', 'object' => '27-103-01'] + $pph26,
    ['code' => 'PPH26_SEWA_HARTA', 'scheme' => 'tarif', 'object' => '27-100-01'] + $pph26,
    ['code' => 'PPH26_JASA', 'scheme' => 'tarif', 'object' => '27-104-01'] + $pph26,

    // ---------------------------------------------------------------- PPh 25 instalment (own tax; amount from Accounting::tax()->pph25Installment())
    ['code' => 'PPH25', 'type' => 'pph25', 'scheme' => 'angsuran', 'rate' => null, 'doc' => 'ssp', 'role' => 'utang_pph25', 'role_input' => 'pph25_dibayar_di_muka', 'from' => '2009-01-01', 'source' => 'UU PPh Ps. 25 [K]; setor tanggal 15 (PMK 81/2024 Ps. 94(2)) [S]'],

    // ---------------------------------------------------------------- PPh Badan (corporate income tax)
    ['code' => 'PPH_BADAN', 'type' => 'pph_badan', 'scheme' => 'badan', 'rate' => 22, 'doc' => 'ssp', 'role' => 'utang_pph29', 'params' => [
        // Ps. 31E: 50% rate reduction on the PKP share for turnover up to Rp4,8 miliar, for turnover <= Rp50 miliar.
        'facility_31e' => ['turnover_limit' => 50000000000, 'facility_turnover' => 4800000000, 'reduction_percent' => 50],
    ], 'from' => '2022-01-01', 'source' => 'UU PPh Ps. 17(1)(b), 31E jo. UU HPP [K]'],
];
