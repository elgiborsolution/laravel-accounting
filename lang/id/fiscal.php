<?php

/*
 * Fiscal mapping labels (rekonsiliasi fiskal / SPT Tahunan PPh Badan). These follow the tax-law wording
 * ("biaya", "harga pokok penjualan") on purpose: this file is the fiscal-label allow-list of the naming rule.
 * The line keys are descriptive, not the official PER-11/PJ/2025 line codes (unverified; compliance §3.6).
 */
return [
    'lines' => [
        'peredaran_usaha' => 'Peredaran Usaha',
        'harga_pokok_penjualan' => 'Harga Pokok Penjualan',
        'biaya_usaha_lainnya' => 'Biaya Usaha Lainnya',
        'penghasilan_dari_luar_usaha' => 'Penghasilan dari Luar Usaha',
        'biaya_dari_luar_usaha' => 'Biaya dari Luar Usaha',
        'penghasilan_final' => 'Penghasilan yang Dikenakan PPh Final dan yang Tidak Termasuk Objek Pajak',
        'pajak_penghasilan' => 'Pajak Penghasilan (Bukan Biaya yang Dapat Dikurangkan)',
    ],
];
