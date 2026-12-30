<?php

// Display labels for the account attribute values (codes stay English).
return [
    'account_type' => [
        'asset' => 'Aset',
        'liability' => 'Liabilitas',
        'equity' => 'Ekuitas',
        'revenue' => 'Pendapatan',
        'other_income' => 'Pendapatan Lain-lain',
        'cost_of_revenue' => 'Beban Pokok Pendapatan',
        'operating_expense' => 'Beban Usaha',
        'other_expense' => 'Beban Lain-lain',
        'income_tax' => 'Beban Pajak Penghasilan',
    ],
    'normal_balance' => ['debit' => 'Debit', 'credit' => 'Kredit'],
    'current_class' => ['lancar' => 'Lancar', 'tidak_lancar' => 'Tidak Lancar'],
    'cash_flow_activity' => ['operating' => 'Aktivitas Operasi', 'investing' => 'Aktivitas Investasi', 'financing' => 'Aktivitas Pendanaan'],
    'expense_function' => [
        'cost_of_sales' => 'Beban Pokok Penjualan',
        'selling' => 'Beban Penjualan',
        'general_admin' => 'Beban Umum dan Administrasi',
        'other' => 'Beban Lain-lain',
        'finance' => 'Biaya Keuangan',
        'income_tax' => 'Beban Pajak Penghasilan',
    ],
    'expense_nature' => [
        'changes_in_inventories' => 'Perubahan Persediaan',
        'raw_materials' => 'Bahan Baku yang Digunakan',
        'employee_benefits' => 'Beban Imbalan Kerja',
        'depreciation' => 'Penyusutan',
        'amortisation' => 'Amortisasi',
        'impairment' => 'Penurunan Nilai',
        'rent' => 'Sewa',
        'utilities' => 'Utilitas',
        'marketing' => 'Pemasaran',
        'professional_fees' => 'Jasa Profesional',
        'taxes_levies' => 'Pajak dan Retribusi',
        'finance_costs' => 'Biaya Keuangan',
        'income_tax' => 'Pajak Penghasilan',
        'other' => 'Lainnya',
    ],
    'fiscal_treatment' => [
        'taxable' => 'Objek Pajak (Penghasilan Umum)',
        'final_income' => 'Penghasilan PPh Final (Koreksi Negatif)',
        'non_taxable_income' => 'Bukan Objek Pajak (Koreksi Negatif)',
        'deductible' => 'Dapat Dikurangkan',
        'non_deductible' => 'Tidak Dapat Dikurangkan (Koreksi Positif)',
        'timing' => 'Beda Waktu',
        'partial' => 'Sebagian Dapat Dikurangkan',
    ],
    'psak118_category' => [
        'operating' => 'Operasi',
        'investing' => 'Investasi',
        'financing' => 'Pendanaan',
        'income_tax' => 'Pajak Penghasilan',
        'discontinued' => 'Operasi Dihentikan',
    ],
    'sak_tier' => ['sak_indonesia' => 'SAK Indonesia', 'sak_ep' => 'SAK Entitas Privat', 'sak_emkm' => 'SAK EMKM'],
    'industry' => ['dagang' => 'Dagang', 'jasa' => 'Jasa', 'manufaktur' => 'Manufaktur'],
    'entity' => ['pt' => 'Perseroan Terbatas (PT)', 'cv' => 'Persekutuan Komanditer (CV)', 'ud' => 'Usaha Dagang / Perorangan (UD)', 'koperasi' => 'Koperasi'],

    // Ledger core (G1)
    'journal_status' => [
        'draft' => 'Draf',
        'posted' => 'Diposting',
        'reversed' => 'Dibalik',
    ],
    'period_status' => [
        'open' => 'Terbuka',
        'soft_closed' => 'Ditutup sementara',
        'closed' => 'Tutup buku',
    ],
    'reversal_date' => [
        'original' => 'Tanggal jurnal asal',
        'today' => 'Hari ini',
        'next_open_period' => 'Hari pertama periode terbuka berikutnya',
    ],
];
