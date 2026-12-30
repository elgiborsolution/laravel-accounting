<?php

// Install, doctor, opening balances and legacy import (5.0 G4).
return [
    'csv' => [
        'unreadable' => 'File :file tidak dapat dibaca.',
        'missing_columns' => 'File :file tidak memiliki kolom wajib: :columns.',
        'semicolon' => 'File :file memakai pemisah titik koma (;). Simpan ulang sebagai CSV dengan pemisah koma (,), atau ubah pemisah daftar di pengaturan regional.',
        'thousands' => 'Baris :line: jumlah :value tidak valid (pemisah ribuan, minus, atau bukan angka). Tulis angka polos dengan titik untuk desimal (contoh 1500000 atau 1500000.50).',
    ],

    'opening_balance' => [
        'date_invalid' => 'Tanggal cut-over wajib berformat YYYY-MM-DD.',
        'account_missing' => 'Baris :line: kode akun wajib diisi.',
        'account_unknown' => 'Baris :line: akun :code tidak ditemukan.',
        'account_inactive' => 'Baris :line: akun :code tidak aktif.',
        'account_not_postable' => 'Baris :line: akun :code adalah akun header (tidak dapat diposting).',
        'amount_invalid' => 'Baris :line: debit dan kredit harus angka polos >= 0 tanpa pemisah ribuan, titik untuk desimal (contoh 1500000 atau 1500000.50).',
        'both_sides' => 'Baris :line: isi debit atau kredit saja, tidak keduanya.',
        'empty' => 'Tidak ada baris saldo awal yang bernilai.',
        'unbalanced' => 'Saldo awal tidak seimbang (selisih :difference). Perbaiki file, atau setel accounting.opening_balance.difference_role (mis. ekuitas_saldo_awal) agar selisih dibukukan ke akun tersebut.',
        'period_closed' => 'Tanggal cut-over :date berada di periode yang sudah ditutup. Buka kembali periodenya atau pilih tanggal lain.',
        'conflict' => 'Saldo awal per :date untuk entitas/cabang ini sudah diposting (jurnal :journal) dengan isi berbeda. Pakai --replace (HTTP: replace=true) untuk membalik jurnal lama dan memposting yang baru.',
        'description' => 'Saldo awal per :date',
        'replace_reason' => 'Diganti oleh impor saldo awal yang baru',
        'difference_line' => 'Selisih saldo awal',
        'result' => [
            'created' => 'Saldo awal diposting: jurnal :journal (debit :debit, kredit :credit, :lines baris).',
            'replaced' => 'Saldo awal lama dibalik dan saldo awal baru diposting: jurnal :journal.',
            'unchanged' => 'Saldo awal yang sama sudah diposting (jurnal :journal); tidak ada perubahan.',
            'dry_run' => 'Uji coba: :lines baris valid (debit :debit, kredit :credit, selisih :difference). Tidak ada yang ditulis.',
        ],
    ],

    'legacy' => [
        'source_name_required' => 'Sumber CSV wajib diberi --source-name=<id tetap, maks 40 karakter> (bukan nama file: file yang diganti namanya tidak boleh terimpor ulang).',
        'duplicate' => 'ID legacy :id sudah diimpor dari sumber :source.',
        'duplicates' => ':count jurnal legacy sudah diimpor dengan nama sumber lain (tidak diposting kecuali --force).',
        'csv_row_invalid' => 'Baris :line: legacy_id dan date (YYYY-MM-DD) wajib diisi.',
        'source_config' => 'Sumber legacy :source: konfigurasi :key wajib diisi.',
        'source_unknown' => 'Sumber legacy :source tidak dikenal: berikan file .csv, nama di accounting.legacy_sources, atau kelas yang mengimplementasikan LegacyJournalSource.',
        'map_required' => 'Opsi --map=akun.csv wajib diisi (kolom legacy_code, account_code).',
        'map_row_incomplete' => 'Baris :line: legacy_code dan account_code wajib diisi.',
        'map_duplicate' => 'Baris :line: kode legacy :code dipetakan ke lebih dari satu akun.',
        'amount_invalid' => 'Jumlah tidak valid pada akun legacy :code.',
        'description' => 'Impor jurnal legacy :id',
        'summary' => 'Sumber :source: :imported diimpor, :existing sudah ada (dilewati), :unbalanced tidak seimbang, :unmapped akun belum dipetakan, :failed gagal.',
        'summary_dry_run' => 'Uji coba sumber :source: :imported akan diimpor, :existing sudah ada, :unbalanced tidak seimbang, :unmapped akun belum dipetakan, :failed gagal. Tidak ada yang ditulis.',
        'resume' => 'Terakhir diimpor: :id (:date). Jalankan ulang perintah yang sama untuk melanjutkan; jurnal yang sudah diimpor dilewati.',
        'verification_ok' => 'Verifikasi per periode: semua periode cocok dengan buku besar legacy.',
        'verification_failed' => 'Verifikasi per periode: :count periode berbeda dari buku besar legacy (lihat tabel).',
    ],

    'install' => [
        'template_created' => 'Template :template: dibuat :created.',
        'tax_codes_created' => 'Kode pajak: :count dibuat.',
        'tax_services_created' => 'Layanan pajak: dibuat :created.',
        'choose_industry' => 'Jenis usaha (industry)',
        'choose_entity' => 'Bentuk badan usaha (entity)',
        'choose_tier' => 'Standar akuntansi (tier)',
        'choose_tenancy' => 'Mode tenancy',
        'env_hint' => 'Simpan pilihan ini di .env agar dipakai seterusnya:',
        'stancl' => 'Database per tenant (stancl/tenancy): jalankan migrasi akuntansi di setiap tenant:',
        'tenants_migrate' => 'Database per tenant: menjalankan migrasi akuntansi di setiap tenant (tenants:migrate); database pusat dilewati (pakai --central untuk ikut memigrasi).',
        'run_tenants_migrate' => 'Jalankan tenants:migrate sekarang?',
        'tenants_migrate_failed' => 'tenants:migrate gagal (kode keluar :code); instalasi dihentikan.',
        'doctor_per_tenant' => 'Database per tenant: doctor dilewati di database pusat. Periksa setiap tenant:',
        'column_needs_tenant' => 'Mode column: data awal (bagan akun, peran akun, kode pajak) diisi per tenant. Jalankan untuk setiap tenant:',
        'legacy_coa' => 'Bagan akun tanpa template terdeteksi; template tidak dipasang. Bagan 4.x: lihat UPGRADE.md (accounting:coa:migrate). Bagan milik aplikasi: accounting:coa:import + accounting:roles:map (docs/adoption.md).',
        'permissions_synced' => 'Hak akses disinkronkan lewat authentication:sync-permissions.',
        'permissions_manual' => 'laravel-authentication tidak terpasang: definisikan Gate untuk hak akses berikut:',
        'next_steps' => 'Langkah berikutnya / Next steps:',
        'step_opening' => 'Impor saldo awal / opening balances: php artisan accounting:opening-balance saldo-awal.csv --date=YYYY-MM-DD',
        'step_post' => 'Posting transaksi lewat service/template: Accounting::journal()->journalByMapping([...]) atau POST api/accounting/journals/mapped',
        'step_doctor' => 'Periksa kesehatan buku besar / health check: php artisan accounting:doctor',
        'step_docs' => 'Dokumentasi: README.md, docs/coa.md, docs/tax.md, docs/adoption.md',
    ],

    'doctor' => [
        'tenant_header' => 'Tenant :tenant:',
        'ok' => 'OK',
        'summary' => ':errors galat, :warnings peringatan.',
        'schema' => [
            'title' => 'Tabel akuntansi',
            'message' => 'Tabel belum ada: :tables.',
            'hint' => 'Jalankan php artisan migrate (tenant per database: tenants:migrate dengan path migrasi paket).',
        ],
        'tenancy' => [
            'title' => 'Mode tenancy vs skema',
            'mode_missing' => [
                'message' => 'config/accounting.php yang dipublikasikan tidak punya tenancy.mode (blok tenancy versi 3.x/4.x); mode connection dipakai.',
                'hint' => "Tambahkan 'mode' => env('ACCOUNTING_TENANCY_MODE', 'connection') ke blok tenancy di config/accounting.php (lihat UPGRADE.md), atau publikasikan ulang dengan accounting:install --force.",
            ],
            'connection_stamped' => [
                'message' => 'Mode connection, tetapi ada baris dengan tenant_id terisi (data dari mode column).',
                'hint' => 'Setel ACCOUNTING_TENANCY_MODE=column, atau bersihkan tenant_id bila data memang milik database ini.',
            ],
            'column_missing' => [
                'message' => 'Mode column, tetapi kolom tenant_id belum ada di: :tables.',
                'hint' => 'Jalankan php artisan migrate.',
            ],
            'no_tenant' => [
                'message' => 'Mode column tanpa tenant: pemeriksaan data per tenant dilewati.',
                'hint' => 'Jalankan php artisan accounting:doctor --tenant=<id>.',
            ],
        ],
        'roles_required' => [
            'title' => 'Peran akun wajib dipetakan',
            'message' => 'Peran akun wajib belum dipetakan: :roles.',
            'hint' => 'Petakan lewat PUT api/accounting/account-roles/{role} atau Accounting::roles()->assign(), sekaligus dari CSV dengan accounting:roles:map, atau jalankan accounting:coa:seed.',
            'empty_chart' => [
                'message' => 'Bagan akun masih kosong (accounting:install --chart=none): peran akun wajib belum dipetakan: :roles.',
                'hint' => 'Langkah 2: impor bagan akun Anda (php artisan accounting:coa:import bagan-akun.csv). Langkah 3: petakan peran (php artisan accounting:roles:template --output=peran.csv, isi account_code, lalu php artisan accounting:roles:map peran.csv).',
            ],
        ],
        'mapped_accounts' => [
            'title' => 'Akun pada pemetaan',
            'message' => ':count pemetaan menunjuk akun yang hilang, tidak aktif, akun header, atau berjenis salah: :list.',
            'hint' => 'Aktifkan akunnya atau petakan ulang ke akun detail yang aktif dengan jenis yang sesuai.',
        ],
        'services_unmapped' => [
            'title' => 'Layanan tanpa pemetaan',
            'message' => 'Layanan aktif tanpa baris pemetaan akun: :services.',
            'hint' => 'Tambahkan pemetaan (PUT api/accounting/services/{id}) atau nonaktifkan layanannya.',
        ],
        'saldo_laba' => [
            'title' => 'Peran saldo_laba',
            'message' => 'Peran saldo_laba (Saldo Laba) harus dipetakan ke akun ekuitas detail yang aktif (sekarang: :account). Tutup buku tahunan akan gagal.',
            'hint' => 'PUT api/accounting/account-roles/saldo_laba dengan akun ekuitas yang benar.',
        ],
        'retained_earnings_fallback' => [
            'title' => 'Akun saldo laba (bagan 4.x)',
            'message' => 'Bagan akun 4.x tanpa peran saldo_laba: tutup buku memakai kode cadangan :code dari konfigurasi.',
            'hint' => 'Petakan peran saldo_laba (accounting:coa:migrate) agar tidak bergantung pada kode akun.',
            'invalid' => [
                'message' => 'Bagan akun 4.x tanpa peran saldo_laba dan akun cadangan :code tidak ada atau bukan akun ekuitas detail yang aktif.',
                'hint' => 'Petakan peran saldo_laba, atau setel ACCOUNTING_RETAINED_EARNINGS_ACCOUNT ke akun ekuitas yang benar.',
            ],
        ],
        'account_attributes' => [
            'title' => 'Atribut akun (arus kas, fiskal)',
            'message' => 'Akun detail tanpa atribut: :list.',
            'hint' => 'Lengkapi account_type, cash_flow_tag dan fiscal_treatment (PUT api/accounting/accounts/{id}); akun dari template sudah lengkap.',
        ],
        'closed_year_profit_loss' => [
            'title' => 'Tahun buku tertutup tanpa sisa laba rugi',
            'message' => 'Masih ada saldo pendapatan/beban pada akhir tahun buku yang sudah ditutup: :years. Laporan posisi keuangan akan menampilkan saldo laba tahun sebelumnya yang belum ditutup.',
            'hint' => 'Buka kembali tahun buku tersebut (POST periods/{year}/reopen-year) lalu tutup lagi; penutupan 5.0 membuat jurnal penutup per entitas (dan per cabang).',
        ],
        'fiscal_periods' => [
            'title' => 'Periode fiskal berurutan',
            'message' => 'Ada bulan yang terlewat di antara periode fiskal: :months.',
            'hint' => 'Periode dibuat otomatis saat posting; bulan yang terlewat biasanya berasal dari impor atau penghapusan manual. Buat periodenya lewat GET api/accounting/periods untuk tahun tersebut.',
        ],
        'unbalanced_periods' => [
            'title' => 'Keseimbangan debit/kredit',
            'message' => 'Periode tidak seimbang: :periods (jurnal: :journals).',
            'hint' => 'Jurnal tidak seimbang hanya dapat muncul dari insert langsung ke database. Balik jurnalnya dan posting ulang lewat service.',
        ],
        'balance_drift' => [
            'title' => 'Saldo harian vs baris jurnal',
            'message' => 'Saldo harian berbeda dari baris jurnal (:from s.d. :to) untuk akun: :accounts.',
            'hint' => 'Jalankan php artisan accounting:rebuild-balances, lalu cari penulisan langsung ke database.',
        ],
        'tax_services' => [
            'title' => 'Layanan pajak TAX_* (bagan akun 4.x)',
            'message' => 'Peran akun untuk layanan pajak TAX_* belum dipetakan: :roles. Template posting pajak akan gagal.',
            'hint' => 'Petakan peran itu dengan php artisan accounting:coa:migrate --map=... (kolom roles) atau PUT account-roles/{role}. Lihat UPGRADE.md.',
            'missing' => [
                'message' => 'Bagan akun 4.x tanpa layanan pajak: :services.',
                'hint' => 'Jalankan php artisan accounting:install --no-interaction (menambah layanan TAX_* tanpa akun template), lalu petakan peran pajak dengan accounting:coa:migrate.',
            ],
        ],
        'tax_codes' => [
            'title' => 'Kode pajak berlaku hari ini',
            'message' => 'Kode pajak yang seharusnya berlaku hari ini belum ada atau tidak aktif: :codes.',
            'hint' => 'Jalankan php artisan accounting:install --no-interaction (hanya menambah yang belum ada; juga pada bagan akun 4.x).',
            'none' => [
                'message' => 'Belum ada kode pajak.',
                'hint' => 'Jalankan php artisan accounting:coa:seed (atau accounting:install).',
            ],
        ],
        'cache_tags' => [
            'title' => 'Cache dengan tag',
            'message' => 'Store cache :store tidak mendukung tag: laporan tidak di-cache.',
            'hint' => 'Pakai redis, memcached atau array untuk CACHE_STORE agar laporan dapat di-cache dan dibersihkan per tenant.',
        ],
        'db_guards' => [
            'title' => 'Pengaman database (trigger/CHECK)',
            'message' => 'Trigger pengaman jurnal terposting atau CHECK baris jurnal belum terpasang.',
            'hint' => 'Jalankan ulang migrasi 2026_12_30_000024 dengan hak TRIGGER (lihat UPGRADE.md).',
            'disabled' => [
                'message' => 'accounting.integrity.database_guards = false: jurnal terposting hanya dijaga di level aplikasi.',
                'hint' => 'Berikan hak TRIGGER lalu setel ACCOUNTING_DATABASE_GUARDS=true dan jalankan migrasi.',
            ],
        ],
        'permissions' => [
            'title' => 'Hak akses (laravel-authentication)',
            'message' => ':count hak akses belum dibuat: :names.',
            'hint' => 'Jalankan php artisan authentication:sync-permissions.',
        ],
    ],
];
