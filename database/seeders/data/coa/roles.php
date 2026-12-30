<?php

/*
 * Account roles ("Pemetaan Akun"): stable role keys that tax engines, services and apps resolve to an account,
 * never by account code (compliance reference §2.3 "Implementation").
 *
 * - account: template account key, or a map keyed by industry (dagang|jasa|manufaktur) or entity
 *   (pt|cv|ud|koperasi). A role whose account is not in a resolved template is not part of that template
 *   (e.g. surplus_revaluasi under SAK EMKM).
 * - type: AccountType element the mapped account must have (asset|liability|equity|revenue|expense).
 * - required: the ledger is incomplete without it (listed by AccountRoleService::missingRequired()).
 * Labels: lang/{id,en}/roles.php.
 */

return [
    // Aset
    'kas' => ['account' => 'kas_besar', 'type' => 'asset', 'required' => true],
    'kas_kecil' => ['account' => 'kas_kecil', 'type' => 'asset'],
    'bank' => ['account' => 'bank_idr', 'type' => 'asset', 'required' => true],
    'piutang_usaha' => ['account' => 'piutang_usaha_pihak_ketiga', 'type' => 'asset', 'required' => true],
    'piutang_lain_lain' => ['account' => 'piutang_lain_lain', 'type' => 'asset'],
    'cadangan_kerugian_piutang' => ['account' => 'cadangan_kerugian_piutang', 'type' => 'asset'],
    'persediaan' => ['account' => ['dagang' => 'persediaan_barang_dagangan', 'jasa' => 'persediaan_bahan_habis_pakai', 'manufaktur' => 'persediaan_barang_jadi'], 'type' => 'asset', 'required' => true],
    'persediaan_dalam_perjalanan' => ['account' => 'persediaan_dalam_perjalanan', 'type' => 'asset'],
    'uang_muka_pembelian' => ['account' => 'uang_muka_pembelian', 'type' => 'asset'],
    'beban_dibayar_di_muka' => ['account' => 'beban_dibayar_di_muka_lainnya', 'type' => 'asset'],
    'ppn_masukan' => ['account' => 'ppn_masukan', 'type' => 'asset', 'required' => true],
    'ppn_masukan_belum_dikreditkan' => ['account' => 'ppn_masukan_belum_dikreditkan', 'type' => 'asset'],
    'ppn_lebih_bayar' => ['account' => 'ppn_lebih_bayar', 'type' => 'asset'],
    'pph22_dibayar_di_muka' => ['account' => 'pph22_dibayar_di_muka', 'type' => 'asset'],
    'pph23_dibayar_di_muka' => ['account' => 'pph23_dibayar_di_muka', 'type' => 'asset'],
    'pph25_dibayar_di_muka' => ['account' => 'pph25_dibayar_di_muka', 'type' => 'asset'],
    'pph24_dibayar_di_muka' => ['account' => 'pph24_dibayar_di_muka', 'type' => 'asset'],
    'pph_lebih_bayar' => ['account' => 'pph_lebih_bayar', 'type' => 'asset'],
    'pph_final_dibayar_di_muka' => ['account' => 'pph_final_dibayar_di_muka', 'type' => 'asset'],
    'akun_kliring' => ['account' => 'akun_kliring', 'type' => 'asset'],
    'aset_tetap' => ['account' => 'peralatan_kantor', 'type' => 'asset'],
    'akumulasi_penyusutan' => ['account' => 'akumulasi_penyusutan_peralatan_kantor', 'type' => 'asset'],
    // 5.1 fixed assets (intangibles); not required
    'aset_takberwujud' => ['account' => 'aset_takberwujud', 'type' => 'asset'],
    'akumulasi_amortisasi' => ['account' => 'akumulasi_amortisasi', 'type' => 'asset'],
    'aset_pajak_tangguhan' => ['account' => 'aset_pajak_tangguhan', 'type' => 'asset'],

    // Liabilitas
    'utang_usaha' => ['account' => 'utang_usaha_pihak_ketiga', 'type' => 'liability', 'required' => true],
    'utang_lain_lain' => ['account' => 'utang_lain_lain', 'type' => 'liability'],
    'uang_muka_pelanggan' => ['account' => 'uang_muka_pelanggan', 'type' => 'liability'],
    'beban_akrual' => ['account' => 'beban_akrual', 'type' => 'liability'],
    'ppn_keluaran' => ['account' => 'ppn_keluaran', 'type' => 'liability', 'required' => true],
    'ppn_kurang_bayar' => ['account' => 'ppn_kurang_bayar', 'type' => 'liability'],
    'ppnbm_terutang' => ['account' => 'ppnbm_terutang', 'type' => 'liability'],
    'ppn_dipungut_pemungut' => ['account' => 'ppn_dipungut_pemungut', 'type' => 'liability'],
    'utang_pph21' => ['account' => 'utang_pph21', 'type' => 'liability'],
    'utang_pph23' => ['account' => 'utang_pph23', 'type' => 'liability'],
    'utang_pph26' => ['account' => 'utang_pph26', 'type' => 'liability'],
    'utang_pph4_2' => ['account' => 'utang_pph4_2', 'type' => 'liability'],
    'utang_pph15' => ['account' => 'utang_pph15', 'type' => 'liability'],
    'utang_pph22' => ['account' => 'utang_pph22', 'type' => 'liability'],
    'utang_pph25' => ['account' => 'utang_pph25', 'type' => 'liability'],
    'utang_pph29' => ['account' => 'utang_pph29', 'type' => 'liability'],
    'utang_pajak_lainnya' => ['account' => 'utang_pajak_lainnya', 'type' => 'liability'],
    'utang_gaji' => ['account' => 'utang_gaji', 'type' => 'liability'],
    'utang_bpjs' => ['account' => 'utang_bpjs', 'type' => 'liability'],
    'utang_dividen' => ['account' => 'utang_dividen', 'type' => 'liability'],
    'liabilitas_pajak_tangguhan' => ['account' => 'liabilitas_pajak_tangguhan', 'type' => 'liability'],

    // Ekuitas
    'modal_disetor' => ['account' => ['pt' => 'modal_saham', 'cv' => 'modal_sekutu_komplementer', 'ud' => 'modal_pemilik', 'koperasi' => 'simpanan_pokok'], 'type' => 'equity'],
    'saldo_laba' => ['account' => ['pt' => 'saldo_laba_belum_dicadangkan', 'cv' => 'saldo_laba', 'ud' => 'saldo_laba', 'koperasi' => 'shu_belum_dibagi'], 'type' => 'equity', 'required' => true],
    'prive_dividen' => ['account' => ['pt' => 'dividen', 'cv' => 'prive_sekutu', 'ud' => 'prive'], 'type' => 'equity'],
    'ikhtisar_laba_rugi' => ['account' => 'ikhtisar_laba_rugi', 'type' => 'equity'],
    'ekuitas_saldo_awal' => ['account' => 'ekuitas_saldo_awal', 'type' => 'equity'],
    'surplus_revaluasi' => ['account' => 'surplus_revaluasi', 'type' => 'equity'],

    // Pendapatan dan beban
    'pendapatan_penjualan' => ['account' => ['dagang' => 'pendapatan_penjualan_barang', 'manufaktur' => 'pendapatan_penjualan_barang', 'jasa' => 'pendapatan_jasa'], 'type' => 'revenue', 'required' => true],
    'pendapatan_jasa' => ['account' => 'pendapatan_jasa', 'type' => 'revenue'],
    'retur_penjualan' => ['account' => ['dagang' => 'retur_penjualan', 'manufaktur' => 'retur_penjualan', 'jasa' => 'potongan_penjualan'], 'type' => 'revenue'],
    'potongan_penjualan' => ['account' => 'potongan_penjualan', 'type' => 'revenue'],
    'beban_pokok_penjualan' => ['account' => ['dagang' => 'beban_pokok_penjualan', 'manufaktur' => 'beban_pokok_penjualan', 'jasa' => 'beban_pokok_pendapatan_jasa'], 'type' => 'expense', 'required' => true],
    'penyesuaian_persediaan' => ['account' => 'penyesuaian_persediaan', 'type' => 'expense'],
    'beban_gaji' => ['account' => 'beban_gaji', 'type' => 'expense'],
    'beban_operasional' => ['account' => 'beban_umum_lainnya', 'type' => 'expense'],
    'beban_penyusutan' => ['account' => 'beban_penyusutan', 'type' => 'expense'],
    'beban_amortisasi' => ['account' => 'beban_amortisasi', 'type' => 'expense'],
    'beban_kerugian_piutang' => ['account' => 'beban_kerugian_penurunan_nilai_piutang', 'type' => 'expense'],
    'pendapatan_lain_lain' => ['account' => 'pendapatan_lain_lain', 'type' => 'revenue'],
    'pendapatan_bunga' => ['account' => 'pendapatan_bunga', 'type' => 'revenue'],
    'laba_selisih_kurs' => ['account' => 'laba_selisih_kurs', 'type' => 'revenue'],
    'rugi_selisih_kurs' => ['account' => 'rugi_selisih_kurs', 'type' => 'expense'],
    // 5.1 FX (PSAK 221): one account each, gain credit / loss debit (FxRevaluationService)
    'laba_rugi_selisih_kurs_direalisasi' => ['account' => 'laba_rugi_selisih_kurs_direalisasi', 'type' => 'revenue'],
    'laba_rugi_selisih_kurs_belum_direalisasi' => ['account' => 'laba_rugi_selisih_kurs_belum_direalisasi', 'type' => 'revenue'],
    'laba_pelepasan_aset_tetap' => ['account' => 'laba_pelepasan_aset_tetap', 'type' => 'revenue'],
    'rugi_pelepasan_aset_tetap' => ['account' => 'rugi_pelepasan_aset_tetap', 'type' => 'expense'],
    'beban_bunga' => ['account' => 'beban_bunga', 'type' => 'expense'],
    'beban_administrasi_bank' => ['account' => 'beban_administrasi_bank', 'type' => 'expense'],
    'beban_pph_final' => ['account' => 'beban_pph_final', 'type' => 'expense'],
    'selisih_pembulatan' => ['account' => 'selisih_pembulatan', 'type' => 'expense'],
    'beban_pajak_kini' => ['account' => 'beban_pajak_kini', 'type' => 'expense'],
    'beban_pajak_tangguhan' => ['account' => 'beban_pajak_tangguhan', 'type' => 'expense'],
];
