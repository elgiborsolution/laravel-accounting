<?php

// 5.2 closing runs (tutup buku lintas tenant) and period reopen history. docs/closing-runs.md
return [
    'status' => [
        'pending' => 'Menunggu',
        'running' => 'Berjalan',
        'completed' => 'Selesai',
        'failed' => 'Selesai dengan kegagalan',
        'cancelled' => 'Dibatalkan',
    ],
    'item_status' => [
        'pending' => 'Menunggu',
        'running' => 'Berjalan',
        'succeeded' => 'Berhasil',
        'failed' => 'Gagal',
        'skipped' => 'Dilewati',
    ],
    'item' => [
        'already_closed' => 'Periode sudah tutup buku sebelumnya; tidak ada yang ditutup.',
        'cancelled' => 'Proses tutup buku dibatalkan sebelum tenant ini diproses.',
        'unexpected' => 'Terjadi kesalahan tak terduga (:error). Lihat log aplikasi.',
    ],
    'errors' => [
        'active' => 'Proses tutup buku periode :period masih berjalan. Tunggu sampai selesai atau batalkan dahulu.',
        'not_active' => 'Proses tutup buku ini berstatus :status dan tidak dapat diubah.',
        'nothing_to_retry' => 'Tidak ada tenant yang gagal untuk diulang pada proses tutup buku ini.',
        'no_run' => 'Belum ada proses tutup buku untuk periode :period.',
        'tenant_not_found' => 'Tenant :tenant tidak ditemukan.',
        'tenant_unavailable' => 'Tenant :tenant tidak tersedia: tenant tidak dikenali atau database-nya tidak dapat dihubungi (:error). Periksa tenant dan koneksi database-nya, lalu ulangi tenant yang gagal.',
        'tenant_invalid' => 'Kunci tenant wajib berupa teks, maksimal 64 karakter.',
        'no_tenants' => 'Tidak ada tenant yang dapat ditutup bukunya.',
        'period_invalid' => 'Periode tidak valid. Gunakan format YYYY-MM.',
        'date_invalid' => 'Tanggal tidak valid. Gunakan format YYYY-MM-DD.',
        'not_year_end' => 'Tutup tahun buku hanya dapat dijalankan pada bulan terakhir tahun buku (periode :period bukan bulan terakhir).',
        'cutoff_before_end' => 'Tanggal cut-off tidak boleh sebelum akhir periode (:date).',
    ],
    'responses' => [
        'listed' => 'Daftar proses tutup buku berhasil diambil.',
        'created' => 'Proses tutup buku berhasil dimulai.',
        'shown' => 'Proses tutup buku berhasil diambil.',
        'retried' => 'Tenant yang gagal sedang diproses ulang.',
        'cancelled' => 'Proses tutup buku dibatalkan.',
        'reopen_history' => 'Riwayat pembukaan kembali periode berhasil diambil.',
    ],
    'cli' => [
        'summary' => 'Proses tutup buku :id periode :period: :status',
        'tenant' => 'Tenant',
        'status' => 'Status',
        'attempts' => 'Percobaan',
        'error' => 'Kesalahan',
    ],
    'doctor' => [
        'title' => 'Proses tutup buku',
        'message' => ':count tenant gagal atau macet (berjalan terlalu lama) saat tutup buku: :list.',
        'hint' => 'Perbaiki penyebabnya, lalu jalankan php artisan accounting:close-run --period=YYYY-MM --retry-failed (atau POST closing-runs/{id}/retry).',
    ],
];
