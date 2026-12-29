<?php

/*
 * Seeded accounting services (5.0). Mapping keys are the 4.x keys (callers and laravel-inventory send them),
 * every line names an account role (database/seeders/data/coa/roles.php) instead of an account code.
 * Names and descriptions: lang/{id,en}/services.php; a mapping name is "<service> - <role label>".
 *
 * Line tuple: [mapping_key, position D|K, role, is_dynamic, is_required]. A service whose roles are missing
 * from a template (e.g. ASSET_REVALUATION under SAK EMKM) is not seeded for it.
 * Removed in 5.0: MONTH_END_CLOSING (closed P&L into Ikhtisar Laba Rugi monthly and broke year-to-date P&L).
 */

return [
    'SALES_CASH' => ['module' => 'SALES', 'lines' => [
        ['sales_cash_cash_d', 'D', 'kas', true, true],
        ['sales_cash_sales_k', 'K', 'pendapatan_penjualan', false, true],
        ['sales_cash_cogs_d', 'D', 'beban_pokok_penjualan', false, true],
        ['sales_cash_inventory_k', 'K', 'persediaan', false, true],
    ]],
    'SALES_CREDIT' => ['module' => 'SALES', 'lines' => [
        ['sales_credit_ar_d', 'D', 'piutang_usaha', false, true],
        ['sales_credit_sales_k', 'K', 'pendapatan_penjualan', false, true],
        ['sales_credit_cogs_d', 'D', 'beban_pokok_penjualan', false, true],
        ['sales_credit_inventory_k', 'K', 'persediaan', false, true],
    ]],
    'SALES_CASH_VAT' => ['module' => 'SALES', 'lines' => [
        ['sales_cash_vat_cash_d', 'D', 'kas', true, true],
        ['sales_cash_vat_sales_k', 'K', 'pendapatan_penjualan', false, true],
        ['sales_cash_vat_vat_k', 'K', 'ppn_keluaran', false, true],
        ['sales_cash_vat_cogs_d', 'D', 'beban_pokok_penjualan', false, true],
        ['sales_cash_vat_inventory_k', 'K', 'persediaan', false, true],
    ]],
    'SALES_CREDIT_VAT' => ['module' => 'SALES', 'lines' => [
        ['sales_credit_vat_ar_d', 'D', 'piutang_usaha', false, true],
        ['sales_credit_vat_sales_k', 'K', 'pendapatan_penjualan', false, true],
        ['sales_credit_vat_vat_k', 'K', 'ppn_keluaran', false, true],
        ['sales_credit_vat_cogs_d', 'D', 'beban_pokok_penjualan', false, true],
        ['sales_credit_vat_inventory_k', 'K', 'persediaan', false, true],
    ]],
    'SALES_RETURN' => ['module' => 'SALES', 'lines' => [
        ['sales_return_sales_return_d', 'D', 'retur_penjualan', false, true],
        ['sales_return_receivable_k', 'K', 'piutang_usaha', true, true],
        ['sales_return_inventory_d', 'D', 'persediaan', false, true],
        ['sales_return_cogs_k', 'K', 'beban_pokok_penjualan', false, true],
    ]],
    'SALES_DISCOUNT' => ['module' => 'SALES', 'lines' => [
        ['sales_discount_discount_d', 'D', 'potongan_penjualan', false, true],
        ['sales_discount_receivable_k', 'K', 'piutang_usaha', true, true],
    ]],
    'SALES_WRITE_OFF' => ['module' => 'SALES', 'lines' => [
        ['sales_writeoff_bad_debt_d', 'D', 'beban_kerugian_piutang', false, true],
        ['sales_writeoff_ar_k', 'K', 'piutang_usaha', false, true],
    ]],

    'PURCHASE_CASH' => ['module' => 'PURCHASE', 'lines' => [
        ['purchase_cash_inventory_d', 'D', 'persediaan', false, true],
        ['purchase_cash_cash_k', 'K', 'kas', true, true],
    ]],
    'PURCHASE_CREDIT' => ['module' => 'PURCHASE', 'lines' => [
        ['purchase_credit_inventory_d', 'D', 'persediaan', false, true],
        ['purchase_credit_ap_k', 'K', 'utang_usaha', false, true],
    ]],
    'PURCHASE_CASH_VAT' => ['module' => 'PURCHASE', 'lines' => [
        ['purchase_cash_vat_inventory_d', 'D', 'persediaan', true, true],
        ['purchase_cash_vat_vat_d', 'D', 'ppn_masukan', false, true],
        ['purchase_cash_vat_cash_k', 'K', 'kas', true, true],
    ]],
    'PURCHASE_CREDIT_VAT' => ['module' => 'PURCHASE', 'lines' => [
        ['purchase_credit_vat_inventory_d', 'D', 'persediaan', true, true],
        ['purchase_credit_vat_vat_d', 'D', 'ppn_masukan', false, true],
        ['purchase_credit_vat_ap_k', 'K', 'utang_usaha', false, true],
    ]],
    'PURCHASE_RETURN' => ['module' => 'PURCHASE', 'lines' => [
        ['purchase_return_ap_d', 'D', 'utang_usaha', false, true],
        ['purchase_return_inventory_k', 'K', 'persediaan', false, true],
    ]],

    'STOCK_OPENING' => ['module' => 'INVENTORY', 'lines' => [
        ['stock_opening_inventory_d', 'D', 'persediaan', false, true],
        ['stock_opening_opening_balance_k', 'K', 'ekuitas_saldo_awal', false, true],
    ]],
    'STOCK_ADJUSTMENT_PLUS' => ['module' => 'INVENTORY', 'lines' => [
        ['stock_adjustment_plus_inventory_d', 'D', 'persediaan', false, true],
        ['stock_adjustment_plus_gain_k', 'K', 'penyesuaian_persediaan', false, true],
    ]],
    'STOCK_ADJUSTMENT_MINUS' => ['module' => 'INVENTORY', 'lines' => [
        ['stock_adjustment_minus_loss_d', 'D', 'penyesuaian_persediaan', false, true],
        ['stock_adjustment_minus_inventory_k', 'K', 'persediaan', false, true],
    ]],
    // Inventory moves between inventory accounts (e.g. per warehouse): both sides take the caller's account.
    'STOCK_TRANSFER' => ['module' => 'INVENTORY', 'lines' => [
        ['stock_transfer_inventory_d', 'D', 'persediaan', true, true],
        ['stock_transfer_inventory_k', 'K', 'persediaan', true, true],
    ]],
    'STOCK_OPNAME_GAIN' => ['module' => 'INVENTORY', 'lines' => [
        ['stock_opname_gain_inventory_d', 'D', 'persediaan', false, true],
        ['stock_opname_gain_gain_k', 'K', 'penyesuaian_persediaan', false, true],
    ]],
    'STOCK_OPNAME_LOSS' => ['module' => 'INVENTORY', 'lines' => [
        ['stock_opname_loss_loss_d', 'D', 'penyesuaian_persediaan', false, true],
        ['stock_opname_loss_inventory_k', 'K', 'persediaan', false, true],
    ]],

    'CASH_IN' => ['module' => 'FINANCE', 'lines' => [
        ['cash_in_cash_d', 'D', 'kas', true, true],
        ['cash_in_other_income_k', 'K', 'pendapatan_lain_lain', true, true],
    ]],
    'CASH_OUT' => ['module' => 'FINANCE', 'lines' => [
        ['cash_out_expense_d', 'D', 'beban_operasional', true, true],
        ['cash_out_cash_k', 'K', 'kas', true, true],
    ]],
    'BANK_TRANSFER' => ['module' => 'FINANCE', 'lines' => [
        ['bank_transfer_destination_bank_d', 'D', 'bank', true, true],
        ['bank_transfer_source_bank_k', 'K', 'kas', true, true],
    ]],
    'JOURNAL_MANUAL' => ['module' => 'FINANCE', 'lines' => [
        ['manual_journal', 'D', 'akun_kliring', true, false],
    ]],
    'PETTY_CASH' => ['module' => 'FINANCE', 'lines' => [
        ['petty_cash_fund_d', 'D', 'kas_kecil', false, true],
        ['petty_cash_cash_k', 'K', 'bank', true, true],
    ]],

    'EXPENSE' => ['module' => 'EXPENSE', 'lines' => [
        ['expense_expense_d', 'D', 'beban_operasional', true, true],
        ['expense_cash_k', 'K', 'kas', true, true],
    ]],
    'PREPAID_EXPENSE' => ['module' => 'EXPENSE', 'lines' => [
        ['prepaid_expense_asset_d', 'D', 'beban_dibayar_di_muka', false, true],
        ['prepaid_expense_cash_k', 'K', 'bank', true, true],
        ['prepaid_expense_amortization_d', 'D', 'beban_operasional', true, false],
        ['prepaid_expense_asset_k', 'K', 'beban_dibayar_di_muka', false, false],
    ]],

    'PAYROLL' => ['module' => 'PAYROLL', 'lines' => [
        ['payroll_salary_expense_d', 'D', 'beban_gaji', false, true],
        ['payroll_cash_k', 'K', 'bank', true, true],
    ]],
    'PAYROLL_ACCRUAL' => ['module' => 'PAYROLL', 'lines' => [
        ['payroll_accrual_expense_d', 'D', 'beban_gaji', false, true],
        ['payroll_accrual_payable_k', 'K', 'utang_gaji', false, true],
    ]],

    'ASSET_PURCHASE' => ['module' => 'ASSET', 'lines' => [
        ['asset_purchase_asset_d', 'D', 'aset_tetap', true, true],
        ['asset_purchase_cash_k', 'K', 'bank', true, true],
    ]],
    'ASSET_DEPRECIATION' => ['module' => 'ASSET', 'lines' => [
        ['asset_depreciation_expense_d', 'D', 'beban_penyusutan', false, true],
        ['asset_depreciation_accumulated_k', 'K', 'akumulasi_penyusutan', true, true],
    ]],
    'ASSET_DISPOSAL' => ['module' => 'ASSET', 'lines' => [
        ['asset_disposal_accumulated_d', 'D', 'akumulasi_penyusutan', true, true],
        ['asset_disposal_asset_k', 'K', 'aset_tetap', true, true],
        ['asset_disposal_proceeds_d', 'D', 'bank', true, false],
        ['asset_disposal_loss_d', 'D', 'rugi_pelepasan_aset_tetap', false, false],
        ['asset_disposal_gain_k', 'K', 'laba_pelepasan_aset_tetap', false, false],
    ]],
    'ASSET_REVALUATION' => ['module' => 'ASSET', 'lines' => [
        ['asset_revaluation_asset_d', 'D', 'aset_tetap', true, true],
        ['asset_revaluation_reserve_k', 'K', 'surplus_revaluasi', false, true],
    ]],

    'CUSTOMER_RECEIVABLE_PAYMENT' => ['module' => 'ACCOUNT_RECEIVABLE', 'lines' => [
        ['receivable_payment_cash_d', 'D', 'bank', true, true],
        ['receivable_payment_ar_k', 'K', 'piutang_usaha', false, true],
    ]],
    'CUSTOMER_RECEIVABLE_WRITE_OFF' => ['module' => 'ACCOUNT_RECEIVABLE', 'lines' => [
        ['receivable_writeoff_bad_debt_d', 'D', 'beban_kerugian_piutang', false, true],
        ['receivable_writeoff_ar_k', 'K', 'piutang_usaha', false, true],
    ]],

    'VENDOR_PAYMENT' => ['module' => 'ACCOUNT_PAYABLE', 'lines' => [
        ['vendor_payment_ap_d', 'D', 'utang_usaha', false, true],
        ['vendor_payment_cash_k', 'K', 'bank', true, true],
    ]],
    'VENDOR_PAYABLE_WRITE_OFF' => ['module' => 'ACCOUNT_PAYABLE', 'lines' => [
        ['vendor_writeoff_ap_d', 'D', 'utang_usaha', false, true],
        ['vendor_writeoff_income_k', 'K', 'pendapatan_lain_lain', false, true],
    ]],

    'TAX_OUTPUT' => ['module' => 'TAX', 'lines' => [
        ['tax_output_receivable_d', 'D', 'piutang_usaha', true, true],
        ['tax_output_vat_k', 'K', 'ppn_keluaran', false, true],
    ]],
    'TAX_INPUT' => ['module' => 'TAX', 'lines' => [
        ['tax_input_vat_d', 'D', 'ppn_masukan', false, true],
        ['tax_input_payable_k', 'K', 'utang_usaha', true, true],
    ]],
    'VAT_PAYMENT' => ['module' => 'TAX', 'lines' => [
        ['vat_payment_vat_d', 'D', 'ppn_kurang_bayar', true, true],
        ['vat_payment_cash_k', 'K', 'bank', true, true],
    ]],
    'TAX_PAYMENT' => ['module' => 'TAX', 'lines' => [
        ['tax_payment_payable_d', 'D', 'utang_pajak_lainnya', true, true],
        ['tax_payment_cash_k', 'K', 'bank', true, true],
    ]],

    // 5.0 G3 tax posting templates (TaxPostingService builds the items and tax_lines; see docs/tax.md).
    'TAX_SALES_PPN' => ['module' => 'TAX', 'lines' => [
        ['tax_sales_receivable_d', 'D', 'piutang_usaha', true, true],
        ['tax_sales_ppn_collected_d', 'D', 'ppn_dipungut_pemungut', false, false],
        ['tax_sales_revenue_k', 'K', 'pendapatan_penjualan', true, true],
        ['tax_sales_ppn_k', 'K', 'ppn_keluaran', false, false],
        ['tax_sales_ppnbm_k', 'K', 'ppnbm_terutang', false, false],
        ['tax_sales_cogs_d', 'D', 'beban_pokok_penjualan', false, false],
        ['tax_sales_inventory_k', 'K', 'persediaan', true, false],
    ]],
    'TAX_SALES_RETURN_PPN' => ['module' => 'TAX', 'lines' => [
        ['tax_sales_return_return_d', 'D', 'retur_penjualan', true, true],
        ['tax_sales_return_ppn_d', 'D', 'ppn_keluaran', false, false],
        ['tax_sales_return_ppnbm_d', 'D', 'ppnbm_terutang', false, false],
        ['tax_sales_return_ppn_collected_k', 'K', 'ppn_dipungut_pemungut', false, false],
        ['tax_sales_return_receivable_k', 'K', 'piutang_usaha', true, true],
        ['tax_sales_return_inventory_d', 'D', 'persediaan', true, false],
        ['tax_sales_return_cogs_k', 'K', 'beban_pokok_penjualan', false, false],
    ]],
    'TAX_PURCHASE_PPN' => ['module' => 'TAX', 'lines' => [
        ['tax_purchase_cost_d', 'D', 'persediaan', true, true],
        ['tax_purchase_ppn_d', 'D', 'ppn_masukan', false, false],
        ['tax_purchase_payable_k', 'K', 'utang_usaha', true, true],
        ['tax_purchase_withholding_k', 'K', 'utang_pph23', true, false],
    ]],
    'TAX_PURCHASE_RETURN_PPN' => ['module' => 'TAX', 'lines' => [
        ['tax_purchase_return_payable_d', 'D', 'utang_usaha', true, true],
        ['tax_purchase_return_cost_k', 'K', 'persediaan', true, true],
        ['tax_purchase_return_ppn_k', 'K', 'ppn_masukan', false, false],
    ]],
    'TAX_PPN_NETTING' => ['module' => 'TAX', 'lines' => [
        ['tax_ppn_netting_output_d', 'D', 'ppn_keluaran', false, false],
        ['tax_ppn_netting_overpaid_d', 'D', 'ppn_lebih_bayar', false, false],
        ['tax_ppn_netting_input_k', 'K', 'ppn_masukan', false, false],
        ['tax_ppn_netting_collected_k', 'K', 'ppn_dipungut_pemungut', false, false],
        ['tax_ppn_netting_overpaid_k', 'K', 'ppn_lebih_bayar', false, false],
        ['tax_ppn_netting_payable_k', 'K', 'ppn_kurang_bayar', false, false],
        // Negative net figures (a reversal in a later masa): the same accounts on the opposite side.
        ['tax_ppn_netting_output_k', 'K', 'ppn_keluaran', false, false],
        ['tax_ppn_netting_input_d', 'D', 'ppn_masukan', false, false],
        ['tax_ppn_netting_collected_d', 'D', 'ppn_dipungut_pemungut', false, false],
    ]],
    'TAX_VENDOR_PAYMENT_WHT' => ['module' => 'TAX', 'lines' => [
        ['tax_vendor_payment_payable_d', 'D', 'utang_usaha', true, true],
        ['tax_vendor_payment_cash_k', 'K', 'bank', true, true],
        ['tax_vendor_payment_withholding_k', 'K', 'utang_pph23', true, false],
    ]],
    'TAX_CUSTOMER_PAYMENT_WHT' => ['module' => 'TAX', 'lines' => [
        ['tax_customer_payment_cash_d', 'D', 'bank', true, true],
        ['tax_customer_payment_prepaid_d', 'D', 'pph23_dibayar_di_muka', true, false],
        ['tax_customer_payment_receivable_k', 'K', 'piutang_usaha', true, true],
    ]],
    'TAX_PAYROLL_PPH21' => ['module' => 'TAX', 'lines' => [
        ['tax_payroll_salary_d', 'D', 'beban_gaji', true, true],
        ['tax_payroll_bpjs_employer_d', 'D', 'beban_gaji', true, false],
        ['tax_payroll_pph21_refund_d', 'D', 'utang_pph21', false, false],
        ['tax_payroll_pph21_k', 'K', 'utang_pph21', false, false],
        ['tax_payroll_bpjs_k', 'K', 'utang_bpjs', false, false],
        ['tax_payroll_net_k', 'K', 'utang_gaji', true, false],
    ]],
    'TAX_PPH25_INSTALLMENT' => ['module' => 'TAX', 'lines' => [
        ['tax_pph25_prepaid_d', 'D', 'pph25_dibayar_di_muka', false, true],
        ['tax_pph25_cash_k', 'K', 'bank', true, true],
    ]],
    'TAX_CURRENT_INCOME_TAX' => ['module' => 'TAX', 'lines' => [
        ['tax_current_expense_d', 'D', 'beban_pajak_kini', false, false],
        ['tax_current_overpaid_d', 'D', 'pph_lebih_bayar', false, false],
        ['tax_current_pph22_k', 'K', 'pph22_dibayar_di_muka', false, false],
        ['tax_current_pph23_k', 'K', 'pph23_dibayar_di_muka', false, false],
        ['tax_current_pph24_k', 'K', 'pph24_dibayar_di_muka', false, false],
        ['tax_current_pph25_k', 'K', 'pph25_dibayar_di_muka', false, false],
        ['tax_current_payable_k', 'K', 'utang_pph29', false, false],
    ]],
    'TAX_DEFERRED' => ['module' => 'TAX', 'lines' => [
        ['tax_deferred_asset_d', 'D', 'aset_pajak_tangguhan', false, false],
        ['tax_deferred_liability_d', 'D', 'liabilitas_pajak_tangguhan', false, false],
        ['tax_deferred_expense_d', 'D', 'beban_pajak_tangguhan', false, false],
        ['tax_deferred_asset_k', 'K', 'aset_pajak_tangguhan', false, false],
        ['tax_deferred_liability_k', 'K', 'liabilitas_pajak_tangguhan', false, false],
        ['tax_deferred_benefit_k', 'K', 'beban_pajak_tangguhan', false, false],
    ]],

    'YEAR_END_CLOSING' => ['module' => 'CLOSING', 'lines' => [
        ['year_closing_income_summary_d', 'D', 'ikhtisar_laba_rugi', false, true],
        ['year_closing_retained_earnings_k', 'K', 'saldo_laba', false, true],
    ]],
];
