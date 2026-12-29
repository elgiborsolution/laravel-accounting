<?php

// Validation and error messages of the 5.0 CoA, roles and statements features.
return [
    'account' => [
        'type_required' => 'Jenis akun (account_type) wajib diisi dan harus salah satu dari jenis yang tersedia.',
        'type_category_mismatch' => 'Jenis akun :type tidak sesuai dengan kategori berjenis :category.',
        'normal_balance_mismatch' => 'Saldo normal harus :expected untuk jenis akun ini (akun kontra memakai sisi sebaliknya).',
        'attribute_not_applicable' => 'Atribut :attribute tidak berlaku untuk jenis akun ini.',
        'fiscal_treatment_invalid' => 'Perlakuan fiskal harus salah satu dari: :allowed.',
        'invalid_value' => 'Nilai :attribute tidak valid.',
        'cash_tag_asset_only' => 'Tag arus kas "cash" hanya untuk akun aset (kas dan setara kas).',
        'parent_missing' => 'Akun induk tidak ditemukan.',
        'parent_cycle' => 'Akun induk tidak boleh akun itu sendiri atau turunannya.',
        'parent_postable' => 'Akun induk harus akun header (tidak dapat diposting).',
        'parent_type_mismatch' => 'Akun induk harus memiliki unsur laporan yang sama (aset, liabilitas, ekuitas, pendapatan, atau beban).',
        'header_has_children' => 'Akun header yang memiliki sub-akun tidak dapat dijadikan akun posting.',
    ],
    'roles' => [
        'unknown' => 'Peran akun ":role" tidak dikenal.',
        'unmapped' => 'Peran akun ":role" belum dipetakan ke akun (Pemetaan Akun).',
        'required_unmap' => 'Peran akun ":role" wajib; petakan ke akun lain alih-alih menghapus pemetaannya.',
        'account_invalid' => 'Akun untuk peran ":role" harus aktif, dapat diposting, dan berunsur :type.',
        'scope_invalid' => 'Cakupan pemetaan harus salah satu dari: entity, branch, counterparty, product.',
    ],
    'template' => [
        'required_role_unmapped' => 'Peran akun wajib ":role" tidak dapat dipetakan (akun templatenya dilewati); petakan melalui PUT account-roles/:role sebelum memposting atau menutup buku.',
        'invalid_option' => 'Pilihan templat :option ":value" tidak valid. Pilihan: :allowed.',
        'legacy_coa' => 'Bagan akun yang ada bukan dari templat 5.0 (bagan akun lama). Templat tidak dipasang agar akun yang ada tidak tercampur; petakan dengan accounting:coa:migrate atau jalankan dengan opsi allow_legacy.',
        'code_conflict' => 'Kode akun :code sudah dipakai oleh akun lain (":name"); templat tidak menimpanya. Gunakan accounting:coa:migrate.',
    ],
    'migrate' => [
        'file_missing' => 'Berkas pemetaan :file tidak ditemukan.',
        'header_invalid' => 'Kolom wajib pada berkas pemetaan: account_code dan template_code atau roles.',
        'account_missing' => 'Baris :line: akun dengan kode :code tidak ditemukan.',
        'template_missing' => 'Baris :line: kode templat :code tidak ada pada templat yang dipilih.',
        'role_unknown' => 'Baris :line: peran akun ":role" tidak dikenal.',
    ],
    'statements' => [
        'dimension_unavailable' => 'Filter :dimension belum tersedia pada skema jurnal (kolom belum ada).',
        'account_required' => 'Akun wajib dipilih untuk Buku Besar.',
    ],
];
