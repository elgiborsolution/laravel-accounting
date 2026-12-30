<?php

return [
    'sources' => [
        'bi_jisdor' => 'Kurs JISDOR Bank Indonesia',
        'bi_kurs_transaksi' => 'Kurs Transaksi Bank Indonesia (kurs tengah)',
        'kmk_pajak' => 'Kurs Pajak (Keputusan Menteri Keuangan)',
        'bank' => 'Kurs Bank',
        'manual' => 'Kurs Manual',
    ],
    'errors' => [
        'period_closed' => 'Jurnal revaluasi tanggal :date tidak dapat diposting: :reason',
        'rate_missing' => 'Kurs :source untuk :currencies pada atau sebelum :date belum ada. Tambahkan kursnya lalu ulangi.',
        'outdated' => 'Jurnal revaluasi :journal sudah diposting dengan angka berbeda dari saldo dan kurs saat ini. Jalankan ulang dengan redo untuk membalik dan memposting ulang.',
        'period_invalid' => 'Periode harus berformat YYYY-MM.',
        'source_invalid' => 'Sumber kurs harus salah satu dari: :sources.',
        'positive' => ':field harus angka lebih besar dari 0.',
        'foreign_currency' => 'Mata uang harus kode ISO 4217 valuta asing (bukan mata uang buku).',
        'side' => 'side harus receivable (piutang) atau payable (utang).',
        'account_required' => 'Akun wajib diisi.',
        'duplicate' => 'Kurs untuk mata uang, sumber, dan tanggal ini sudah ada; ubah kurs yang ada.',
    ],
    'revaluation' => [
        'description' => 'Revaluasi selisih kurs belum direalisasi :period (kurs :source)',
        'line' => 'Revaluasi :currency :foreign x :rate',
        'role_line' => 'Laba (rugi) selisih kurs belum direalisasi',
        'reversal_description' => 'Jurnal balik otomatis revaluasi selisih kurs :journal',
        'redo_reason' => 'Revaluasi selisih kurs dihitung ulang',
    ],
    'settlement' => [
        'line' => 'Laba (rugi) selisih kurs direalisasi',
    ],
    'responses' => [
        'listed' => 'Daftar kurs berhasil diambil.',
        'shown' => 'Kurs berhasil diambil.',
        'created' => 'Kurs berhasil ditambahkan.',
        'updated' => 'Kurs berhasil diperbarui.',
        'deleted' => 'Kurs berhasil dihapus.',
        'revalued' => 'Revaluasi selisih kurs selesai.',
    ],
    'command' => [
        'residual' => 'Akun :account_code (:currency_code): saldo valuta asing nol tetapi sisa :booked dalam mata uang buku. Itu selisih kurs direalisasi (pelunasan tanpa settlementLines), tidak direvaluasi; bukukan sekali ke peran laba_rugi_selisih_kurs_direalisasi.',
        'none' => 'Tidak ada saldo valuta asing untuk direvaluasi.',
        'posted' => 'Entitas :entity, :period: jurnal revaluasi :journal dan jurnal balik :reversal diposting (selisih neto :net).',
        'unchanged' => 'Entitas :entity, :period: revaluasi :journal sudah diposting dengan angka yang sama.',
        'nothing' => 'Entitas :entity, :period: tidak ada selisih kurs.',
        'dry_run' => 'Entitas :entity, :period: uji coba, selisih neto :net. Tidak ada yang diposting.',
    ],
];
