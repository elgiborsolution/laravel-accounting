<?php

/*
 * Indonesian standard chart of accounts (Bagan Akun Standar), 5.0 templates.
 *
 * Source: compliance reference 2026-12-29 §2.3 (trading + service, SAK EP / SAK Indonesia, PKP), with the
 * §2.1 class order 1-9 and §2.2 terminology. Names live in lang/{id,en}/coa.php under the row `key`.
 *
 * One row set serves every template: a row is included when the requested industry / entity / tier is in its
 * `industries` / `entities` / `tiers` list (absent = all). Account attributes not given on a row are inherited
 * from the parent account, then from the category `defaults` (the template data is explicit; nothing is derived
 * from the code's first digit). An account with included children becomes a non-postable header.
 *
 * Row keys: code, key, parent (category or account code), type (AccountType), contra, current_class,
 * activity (cash_flow_activity), tag (cash_flow_tag), function (expense_function), nature (expense_nature),
 * oci_recycle, fiscal (fiscal_treatment), fiscal_line, psak118 (psak118_category).
 */

$emkmExcluded = ['sak_indonesia', 'sak_ep'];
$goods = ['dagang', 'manufaktur'];

return [
    'categories' => [
        ['code' => '1', 'key' => 'aset', 'type' => 'asset', 'parent' => null, 'defaults' => ['account_type' => 'asset']],
        ['code' => '11', 'key' => 'aset_lancar', 'type' => 'asset', 'parent' => '1', 'defaults' => ['account_type' => 'asset', 'current_class' => 'lancar', 'cash_flow_tag' => 'other_current_assets']],
        ['code' => '12', 'key' => 'aset_tidak_lancar', 'type' => 'asset', 'parent' => '1', 'defaults' => ['account_type' => 'asset', 'current_class' => 'tidak_lancar', 'cash_flow_tag' => 'other_investing']],
        ['code' => '2', 'key' => 'liabilitas', 'type' => 'liability', 'parent' => null, 'defaults' => ['account_type' => 'liability']],
        ['code' => '21', 'key' => 'liabilitas_jangka_pendek', 'type' => 'liability', 'parent' => '2', 'defaults' => ['account_type' => 'liability', 'current_class' => 'lancar', 'cash_flow_tag' => 'other_current_liabilities']],
        ['code' => '22', 'key' => 'liabilitas_jangka_panjang', 'type' => 'liability', 'parent' => '2', 'defaults' => ['account_type' => 'liability', 'current_class' => 'tidak_lancar', 'cash_flow_tag' => 'borrowings']],
        ['code' => '3', 'key' => 'ekuitas', 'type' => 'equity', 'parent' => null, 'defaults' => ['account_type' => 'equity', 'cash_flow_tag' => 'equity']],
        ['code' => '4', 'key' => 'pendapatan', 'type' => 'revenue', 'parent' => null, 'defaults' => ['account_type' => 'revenue', 'cash_flow_tag' => 'revenue', 'fiscal_line' => 'peredaran_usaha', 'psak118_category' => 'operating']],
        ['code' => '5', 'key' => 'beban_pokok_pendapatan', 'type' => 'expense', 'parent' => null, 'defaults' => ['account_type' => 'cost_of_revenue', 'cash_flow_tag' => 'cost_of_revenue', 'expense_function' => 'cost_of_sales', 'expense_nature' => 'changes_in_inventories', 'fiscal_line' => 'harga_pokok_penjualan', 'psak118_category' => 'operating']],
        ['code' => '6', 'key' => 'beban_usaha', 'type' => 'expense', 'parent' => null, 'defaults' => ['account_type' => 'operating_expense', 'cash_flow_tag' => 'operating_expense', 'expense_function' => 'general_admin', 'expense_nature' => 'other', 'fiscal_line' => 'biaya_usaha_lainnya', 'psak118_category' => 'operating']],
        ['code' => '61', 'key' => 'beban_penjualan', 'type' => 'expense', 'parent' => '6', 'defaults' => ['account_type' => 'operating_expense', 'cash_flow_tag' => 'operating_expense', 'expense_function' => 'selling', 'expense_nature' => 'other', 'fiscal_line' => 'biaya_usaha_lainnya', 'psak118_category' => 'operating']],
        ['code' => '62', 'key' => 'beban_umum_dan_administrasi', 'type' => 'expense', 'parent' => '6', 'defaults' => ['account_type' => 'operating_expense', 'cash_flow_tag' => 'operating_expense', 'expense_function' => 'general_admin', 'expense_nature' => 'other', 'fiscal_line' => 'biaya_usaha_lainnya', 'psak118_category' => 'operating']],
        ['code' => '7', 'key' => 'pendapatan_lain_lain_kelompok', 'type' => 'revenue', 'parent' => null, 'defaults' => ['account_type' => 'other_income', 'cash_flow_tag' => 'other_income', 'fiscal_line' => 'penghasilan_dari_luar_usaha', 'psak118_category' => 'operating']],
        ['code' => '8', 'key' => 'beban_lain_lain_kelompok', 'type' => 'expense', 'parent' => null, 'defaults' => ['account_type' => 'other_expense', 'cash_flow_tag' => 'other_expense', 'expense_function' => 'other', 'expense_nature' => 'other', 'fiscal_line' => 'biaya_dari_luar_usaha', 'psak118_category' => 'operating']],
        ['code' => '9', 'key' => 'beban_pajak_penghasilan', 'type' => 'expense', 'parent' => null, 'defaults' => ['account_type' => 'income_tax', 'cash_flow_tag' => 'income_tax', 'expense_function' => 'income_tax', 'expense_nature' => 'income_tax', 'fiscal_treatment' => 'non_deductible', 'fiscal_line' => 'pajak_penghasilan', 'psak118_category' => 'income_tax']],
    ],

    'accounts' => [
        // 11 Aset lancar
        ['code' => '1101', 'key' => 'kas_dan_setara_kas', 'parent' => '11', 'tag' => 'cash'],
        ['code' => '110101', 'key' => 'kas_besar', 'parent' => '1101'],
        ['code' => '110102', 'key' => 'kas_kecil', 'parent' => '1101'],
        ['code' => '110103', 'key' => 'bank_idr', 'parent' => '1101'],
        ['code' => '110104', 'key' => 'bank_valas', 'parent' => '1101'],
        ['code' => '110105', 'key' => 'deposito_berjangka', 'parent' => '1101'],
        ['code' => '1102', 'key' => 'piutang_usaha', 'parent' => '11', 'tag' => 'receivables'],
        ['code' => '110201', 'key' => 'piutang_usaha_pihak_ketiga', 'parent' => '1102'],
        ['code' => '110202', 'key' => 'piutang_usaha_pihak_berelasi', 'parent' => '1102'],
        ['code' => '110209', 'key' => 'cadangan_kerugian_piutang', 'parent' => '1102', 'contra' => true, 'tag' => 'impairment'],
        ['code' => '1103', 'key' => 'piutang_lain_lain', 'parent' => '11', 'tag' => 'other_current_assets'],
        ['code' => '1104', 'key' => 'persediaan', 'parent' => '11', 'tag' => 'inventories'],
        ['code' => '110401', 'key' => 'persediaan_barang_dagangan', 'parent' => '1104', 'industries' => ['dagang']],
        ['code' => '110402', 'key' => 'persediaan_dalam_perjalanan', 'parent' => '1104', 'industries' => $goods],
        ['code' => '110403', 'key' => 'persediaan_bahan_habis_pakai', 'parent' => '1104', 'industries' => ['jasa']],
        ['code' => '110404', 'key' => 'persediaan_bahan_baku', 'parent' => '1104', 'industries' => ['manufaktur']],
        ['code' => '110405', 'key' => 'persediaan_bahan_penolong', 'parent' => '1104', 'industries' => ['manufaktur']],
        ['code' => '110406', 'key' => 'persediaan_barang_dalam_proses', 'parent' => '1104', 'industries' => ['manufaktur']],
        ['code' => '110407', 'key' => 'persediaan_barang_jadi', 'parent' => '1104', 'industries' => ['manufaktur']],
        ['code' => '110409', 'key' => 'cadangan_penurunan_nilai_persediaan', 'parent' => '1104', 'contra' => true, 'industries' => $goods],
        ['code' => '1105', 'key' => 'uang_muka_pembelian', 'parent' => '11', 'tag' => 'advances_to_suppliers'],
        ['code' => '1106', 'key' => 'beban_dibayar_di_muka', 'parent' => '11', 'tag' => 'prepayments'],
        ['code' => '110601', 'key' => 'sewa_dibayar_di_muka', 'parent' => '1106'],
        ['code' => '110602', 'key' => 'asuransi_dibayar_di_muka', 'parent' => '1106'],
        ['code' => '110609', 'key' => 'beban_dibayar_di_muka_lainnya', 'parent' => '1106'],
        ['code' => '1107', 'key' => 'pajak_dibayar_di_muka', 'parent' => '11', 'tag' => 'taxes'],
        ['code' => '110701', 'key' => 'ppn_masukan', 'parent' => '1107', 'tag' => 'vat'],
        ['code' => '110702', 'key' => 'ppn_masukan_belum_dikreditkan', 'parent' => '1107', 'tag' => 'vat'],
        ['code' => '110703', 'key' => 'ppn_lebih_bayar', 'parent' => '1107', 'tag' => 'vat'],
        ['code' => '110704', 'key' => 'pph22_dibayar_di_muka', 'parent' => '1107'],
        ['code' => '110705', 'key' => 'pph23_dibayar_di_muka', 'parent' => '1107'],
        ['code' => '110706', 'key' => 'pph25_dibayar_di_muka', 'parent' => '1107'],
        ['code' => '110707', 'key' => 'pph24_dibayar_di_muka', 'parent' => '1107'],
        ['code' => '110708', 'key' => 'pph_final_dibayar_di_muka', 'parent' => '1107'],
        ['code' => '110709', 'key' => 'pph_lebih_bayar', 'parent' => '1107'],
        ['code' => '1108', 'key' => 'aset_kontrak', 'parent' => '11', 'tag' => 'receivables', 'tiers' => ['sak_indonesia']],
        ['code' => '1109', 'key' => 'akun_kliring', 'parent' => '11', 'tag' => 'other_current_assets'],

        // 12 Aset tidak lancar
        ['code' => '1201', 'key' => 'aset_tetap', 'parent' => '12', 'tag' => 'fixed_assets'],
        ['code' => '120101', 'key' => 'tanah', 'parent' => '1201'],
        ['code' => '120102', 'key' => 'bangunan', 'parent' => '1201'],
        ['code' => '120103', 'key' => 'kendaraan', 'parent' => '1201'],
        ['code' => '120104', 'key' => 'peralatan_kantor', 'parent' => '1201'],
        ['code' => '120105', 'key' => 'mesin_dan_peralatan', 'parent' => '1201'],
        ['code' => '120106', 'key' => 'aset_dalam_penyelesaian', 'parent' => '1201'],
        ['code' => '1202', 'key' => 'akumulasi_penyusutan_aset_tetap', 'parent' => '12', 'contra' => true, 'tag' => 'depreciation'],
        ['code' => '120202', 'key' => 'akumulasi_penyusutan_bangunan', 'parent' => '1202'],
        ['code' => '120203', 'key' => 'akumulasi_penyusutan_kendaraan', 'parent' => '1202'],
        ['code' => '120204', 'key' => 'akumulasi_penyusutan_peralatan_kantor', 'parent' => '1202'],
        ['code' => '120205', 'key' => 'akumulasi_penyusutan_mesin', 'parent' => '1202'],
        ['code' => '1203', 'key' => 'aset_hak_guna', 'parent' => '12', 'tag' => 'fixed_assets', 'tiers' => ['sak_indonesia']],
        ['code' => '1204', 'key' => 'akumulasi_penyusutan_aset_hak_guna', 'parent' => '12', 'contra' => true, 'tag' => 'depreciation', 'tiers' => ['sak_indonesia']],
        ['code' => '1205', 'key' => 'aset_takberwujud', 'parent' => '12', 'tag' => 'intangible_assets'],
        ['code' => '1206', 'key' => 'akumulasi_amortisasi', 'parent' => '12', 'contra' => true, 'tag' => 'amortisation'],
        ['code' => '1207', 'key' => 'properti_investasi', 'parent' => '12', 'tag' => 'investments'],
        ['code' => '1208', 'key' => 'investasi_entitas_asosiasi', 'parent' => '12', 'tag' => 'investments', 'tiers' => $emkmExcluded],
        ['code' => '1209', 'key' => 'aset_pajak_tangguhan', 'parent' => '12', 'tag' => 'deferred_tax', 'tiers' => $emkmExcluded],
        ['code' => '1210', 'key' => 'uang_jaminan', 'parent' => '12', 'tag' => 'deposits'],

        // 21 Liabilitas jangka pendek
        ['code' => '2101', 'key' => 'utang_usaha', 'parent' => '21', 'tag' => 'payables'],
        ['code' => '210101', 'key' => 'utang_usaha_pihak_ketiga', 'parent' => '2101'],
        ['code' => '210102', 'key' => 'utang_usaha_pihak_berelasi', 'parent' => '2101'],
        ['code' => '2102', 'key' => 'utang_lain_lain', 'parent' => '21'],
        ['code' => '2103', 'key' => 'uang_muka_pelanggan', 'parent' => '21', 'tag' => 'contract_liabilities'],
        ['code' => '2104', 'key' => 'beban_akrual', 'parent' => '21', 'tag' => 'accruals'],
        ['code' => '2105', 'key' => 'utang_pajak', 'parent' => '21', 'tag' => 'taxes'],
        ['code' => '210501', 'key' => 'ppn_keluaran', 'parent' => '2105', 'tag' => 'vat'],
        ['code' => '210502', 'key' => 'ppn_kurang_bayar', 'parent' => '2105', 'tag' => 'vat'],
        ['code' => '210503', 'key' => 'ppnbm_terutang', 'parent' => '2105', 'tag' => 'vat'],
        ['code' => '210504', 'key' => 'utang_pph21', 'parent' => '2105'],
        ['code' => '210505', 'key' => 'utang_pph23', 'parent' => '2105'],
        ['code' => '210506', 'key' => 'utang_pph26', 'parent' => '2105'],
        ['code' => '210507', 'key' => 'utang_pph4_2', 'parent' => '2105'],
        ['code' => '210508', 'key' => 'utang_pph15', 'parent' => '2105'],
        ['code' => '210509', 'key' => 'utang_pph22', 'parent' => '2105'],
        ['code' => '210510', 'key' => 'utang_pph25', 'parent' => '2105'],
        ['code' => '210511', 'key' => 'utang_pph29', 'parent' => '2105'],
        ['code' => '210512', 'key' => 'ppn_dipungut_pemungut', 'parent' => '2105', 'tag' => 'vat'],
        ['code' => '210599', 'key' => 'utang_pajak_lainnya', 'parent' => '2105'],
        ['code' => '2106', 'key' => 'utang_gaji', 'parent' => '21', 'tag' => 'employee_benefits'],
        ['code' => '2107', 'key' => 'utang_bpjs', 'parent' => '21', 'tag' => 'employee_benefits'],
        ['code' => '2108', 'key' => 'utang_bank_jangka_pendek', 'parent' => '21', 'tag' => 'borrowings'],
        ['code' => '2109', 'key' => 'liabilitas_sewa_jangka_pendek', 'parent' => '21', 'tag' => 'lease_liabilities', 'tiers' => ['sak_indonesia']],
        ['code' => '2110', 'key' => 'utang_dividen', 'parent' => '21', 'tag' => 'dividends', 'entities' => ['pt']],

        // 22 Liabilitas jangka panjang
        ['code' => '2201', 'key' => 'utang_bank_jangka_panjang', 'parent' => '22', 'tag' => 'borrowings'],
        ['code' => '2202', 'key' => 'liabilitas_sewa_jangka_panjang', 'parent' => '22', 'tag' => 'lease_liabilities', 'tiers' => ['sak_indonesia']],
        ['code' => '2203', 'key' => 'liabilitas_imbalan_kerja', 'parent' => '22', 'tag' => 'employee_benefits'],
        ['code' => '2204', 'key' => 'liabilitas_pajak_tangguhan', 'parent' => '22', 'tag' => 'deferred_tax', 'tiers' => $emkmExcluded],

        // 3 Ekuitas: the capital section differs per entity type (PT / CV / UD / koperasi)
        ['code' => '3101', 'key' => 'modal_saham', 'parent' => '3', 'entities' => ['pt']],
        ['code' => '3102', 'key' => 'tambahan_modal_disetor', 'parent' => '3', 'entities' => ['pt']],
        ['code' => '3103', 'key' => 'saldo_laba_dicadangkan', 'parent' => '3', 'tag' => 'retained_earnings', 'entities' => ['pt']],
        ['code' => '3104', 'key' => 'saldo_laba_belum_dicadangkan', 'parent' => '3', 'tag' => 'retained_earnings', 'entities' => ['pt']],
        ['code' => '3107', 'key' => 'dividen', 'parent' => '3', 'tag' => 'dividends', 'contra' => true, 'entities' => ['pt']],

        ['code' => '3101', 'key' => 'modal_sekutu_komplementer', 'parent' => '3', 'entities' => ['cv']],
        ['code' => '3102', 'key' => 'modal_sekutu_komanditer', 'parent' => '3', 'entities' => ['cv']],
        ['code' => '3107', 'key' => 'prive_sekutu', 'parent' => '3', 'tag' => 'dividends', 'contra' => true, 'entities' => ['cv']],

        ['code' => '3101', 'key' => 'modal_pemilik', 'parent' => '3', 'entities' => ['ud']],
        ['code' => '3107', 'key' => 'prive', 'parent' => '3', 'tag' => 'dividends', 'contra' => true, 'entities' => ['ud']],

        ['code' => '3104', 'key' => 'saldo_laba', 'parent' => '3', 'tag' => 'retained_earnings', 'entities' => ['cv', 'ud']],

        ['code' => '3101', 'key' => 'simpanan_pokok', 'parent' => '3', 'entities' => ['koperasi']],
        ['code' => '3102', 'key' => 'simpanan_wajib', 'parent' => '3', 'entities' => ['koperasi']],
        ['code' => '3103', 'key' => 'dana_cadangan', 'parent' => '3', 'tag' => 'retained_earnings', 'entities' => ['koperasi']],
        ['code' => '3104', 'key' => 'shu_belum_dibagi', 'parent' => '3', 'tag' => 'retained_earnings', 'entities' => ['koperasi']],
        ['code' => '3105', 'key' => 'hibah', 'parent' => '3', 'entities' => ['koperasi']],

        ['code' => '3106', 'key' => 'penghasilan_komprehensif_lain', 'parent' => '3', 'tag' => 'oci', 'tiers' => $emkmExcluded],
        ['code' => '310601', 'key' => 'surplus_revaluasi', 'parent' => '3106', 'oci_recycle' => false, 'activity' => 'investing'],
        ['code' => '310602', 'key' => 'pengukuran_kembali_imbalan_pasti', 'parent' => '3106', 'oci_recycle' => false, 'activity' => 'operating'],
        ['code' => '310603', 'key' => 'selisih_kurs_penjabaran', 'parent' => '3106', 'oci_recycle' => true, 'activity' => 'operating'],
        ['code' => '3108', 'key' => 'ekuitas_saldo_awal', 'parent' => '3'],
        ['code' => '3199', 'key' => 'ikhtisar_laba_rugi', 'parent' => '3', 'tag' => 'retained_earnings'],

        // 4 Pendapatan (contra accounts reduce revenue: net sales)
        ['code' => '4101', 'key' => 'pendapatan_penjualan_barang', 'parent' => '4', 'industries' => $goods],
        ['code' => '4102', 'key' => 'pendapatan_jasa', 'parent' => '4'],
        ['code' => '4103', 'key' => 'retur_penjualan', 'parent' => '4', 'contra' => true, 'industries' => $goods],
        ['code' => '4104', 'key' => 'potongan_penjualan', 'parent' => '4', 'contra' => true],

        // 5 Beban pokok pendapatan
        ['code' => '5101', 'key' => 'beban_pokok_penjualan', 'parent' => '5', 'industries' => $goods],
        ['code' => '5102', 'key' => 'beban_pokok_pendapatan_jasa', 'parent' => '5'],
        ['code' => '5103', 'key' => 'penyesuaian_persediaan', 'parent' => '5'],
        ['code' => '5110', 'key' => 'biaya_produksi', 'parent' => '5', 'industries' => ['manufaktur']],
        ['code' => '511001', 'key' => 'pemakaian_bahan_baku', 'parent' => '5110', 'nature' => 'raw_materials'],
        ['code' => '511002', 'key' => 'tenaga_kerja_langsung', 'parent' => '5110', 'nature' => 'employee_benefits', 'tag' => 'employee_expense'],
        ['code' => '511003', 'key' => 'overhead_pabrik', 'parent' => '5110'],

        // 61 Beban penjualan
        ['code' => '6101', 'key' => 'beban_iklan_dan_promosi', 'parent' => '61', 'nature' => 'marketing'],
        ['code' => '6102', 'key' => 'beban_komisi_penjualan', 'parent' => '61', 'nature' => 'employee_benefits', 'tag' => 'employee_expense'],
        ['code' => '6103', 'key' => 'beban_pengiriman', 'parent' => '61'],

        // 62 Beban umum dan administrasi
        ['code' => '6201', 'key' => 'beban_gaji', 'parent' => '62', 'nature' => 'employee_benefits', 'tag' => 'employee_expense'],
        ['code' => '6202', 'key' => 'beban_pph21_ditanggung', 'parent' => '62', 'nature' => 'employee_benefits', 'tag' => 'employee_expense', 'fiscal' => 'partial'],
        ['code' => '6203', 'key' => 'beban_imbalan_kerja', 'parent' => '62', 'nature' => 'employee_benefits', 'tag' => 'employee_expense', 'fiscal' => 'timing'],
        ['code' => '6204', 'key' => 'beban_sewa', 'parent' => '62', 'nature' => 'rent'],
        ['code' => '6205', 'key' => 'beban_listrik_air_telepon', 'parent' => '62', 'nature' => 'utilities'],
        ['code' => '6206', 'key' => 'beban_penyusutan', 'parent' => '62', 'nature' => 'depreciation', 'tag' => 'depreciation', 'fiscal' => 'timing'],
        ['code' => '6207', 'key' => 'beban_amortisasi', 'parent' => '62', 'nature' => 'amortisation', 'tag' => 'amortisation', 'fiscal' => 'timing'],
        ['code' => '6208', 'key' => 'beban_kerugian_penurunan_nilai_piutang', 'parent' => '62', 'nature' => 'impairment', 'tag' => 'impairment', 'fiscal' => 'timing'],
        ['code' => '6209', 'key' => 'beban_jamuan', 'parent' => '62', 'fiscal' => 'partial'],
        ['code' => '6210', 'key' => 'beban_sumbangan', 'parent' => '62', 'fiscal' => 'non_deductible'],
        ['code' => '6211', 'key' => 'beban_natura', 'parent' => '62', 'nature' => 'employee_benefits', 'tag' => 'employee_expense', 'fiscal' => 'partial'],
        ['code' => '6212', 'key' => 'beban_pajak_dan_retribusi', 'parent' => '62', 'nature' => 'taxes_levies', 'tag' => 'taxes'],
        ['code' => '6213', 'key' => 'beban_denda_pajak', 'parent' => '62', 'nature' => 'taxes_levies', 'tag' => 'taxes', 'fiscal' => 'non_deductible'],
        ['code' => '6214', 'key' => 'beban_perlengkapan', 'parent' => '62'],
        ['code' => '6215', 'key' => 'beban_transportasi', 'parent' => '62'],
        ['code' => '6216', 'key' => 'beban_jasa_profesional', 'parent' => '62', 'nature' => 'professional_fees'],
        ['code' => '6299', 'key' => 'beban_umum_lainnya', 'parent' => '62'],

        // 7 Pendapatan lain-lain
        ['code' => '7101', 'key' => 'pendapatan_bunga', 'parent' => '7', 'tag' => 'interest_income', 'fiscal' => 'final_income', 'psak118' => 'investing'],
        ['code' => '7102', 'key' => 'laba_selisih_kurs', 'parent' => '7', 'tag' => 'fx'],
        ['code' => '7103', 'key' => 'laba_pelepasan_aset_tetap', 'parent' => '7', 'tag' => 'fixed_assets'],
        ['code' => '7104', 'key' => 'pendapatan_sewa', 'parent' => '7', 'fiscal' => 'final_income', 'psak118' => 'investing'],
        ['code' => '7105', 'key' => 'pendapatan_lain_lain', 'parent' => '7'],
        // 5.1 FX: net gain (credit) or loss (debit) per account (PSAK 221)
        ['code' => '7110', 'key' => 'laba_rugi_selisih_kurs_direalisasi', 'parent' => '7', 'tag' => 'fx'],
        ['code' => '7111', 'key' => 'laba_rugi_selisih_kurs_belum_direalisasi', 'parent' => '7', 'tag' => 'fx'],

        // 8 Beban lain-lain (PPh final is presented here, outside income tax expense: compliance §3.9)
        ['code' => '8101', 'key' => 'beban_bunga', 'parent' => '8', 'function' => 'finance', 'nature' => 'finance_costs', 'tag' => 'interest_expense', 'psak118' => 'financing'],
        ['code' => '8102', 'key' => 'rugi_selisih_kurs', 'parent' => '8', 'tag' => 'fx'],
        ['code' => '8103', 'key' => 'beban_administrasi_bank', 'parent' => '8'],
        ['code' => '8104', 'key' => 'rugi_pelepasan_aset_tetap', 'parent' => '8', 'tag' => 'fixed_assets'],
        ['code' => '8105', 'key' => 'beban_pph_final', 'parent' => '8', 'nature' => 'taxes_levies', 'tag' => 'taxes', 'fiscal' => 'non_deductible'],
        ['code' => '8106', 'key' => 'selisih_pembulatan', 'parent' => '8'],
        ['code' => '8199', 'key' => 'beban_lain_lain', 'parent' => '8'],

        // 9 Beban pajak penghasilan
        ['code' => '9101', 'key' => 'beban_pajak_kini', 'parent' => '9'],
        ['code' => '9102', 'key' => 'beban_pajak_tangguhan', 'parent' => '9', 'tag' => 'deferred_tax', 'tiers' => $emkmExcluded],
    ],
];
