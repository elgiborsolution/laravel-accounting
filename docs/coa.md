# Chart of accounts (5.0)

The 5.0 chart of accounts follows the Indonesian convention (classes 1-9, SAK terms) and stores every
classification explicitly on the account. Nothing is derived from the first digit of the code, so a legacy
numbering (for example 4xx = equity) keeps working once its accounts carry the right attributes.

Contents: [account attributes](#account-attributes), [templates](#templates), [installing a template](#installing-a-template),
[account roles](#account-roles), [services](#services-and-mapping-lines), [statements](#statements),
[bring your own chart](#bring-your-own-chart-accountingcoaimport-52),
[migrating a 4.x chart](#migrating-a-4x-chart-accountingcoamigrate), [template accounts](#template-accounts),
[4.x to 5.0 mapping](#4x-to-50-mapping).

## Account attributes

| Column | Values | Notes |
|---|---|---|
| `account_type` | `asset`, `liability`, `equity`, `revenue`, `cost_of_revenue`, `operating_expense`, `other_income`, `other_expense`, `income_tax` | Required. Must match the category element (`revenue` and `other_income` are revenue; the expense types are expense). |
| `normal_balance` | `debit`, `credit` | Follows the type; `is_contra = true` flips it (accumulated depreciation, sales returns). A mismatch is rejected. |
| `is_contra` | bool | Contra accounts reduce their group in the statements. |
| `current_class` | `lancar`, `tidak_lancar` | Assets and liabilities only. Splits Laporan Posisi Keuangan into current and non-current. |
| `cash_flow_tag` | see `CashFlowTag` (`cash`, `receivables`, `inventories`, `payables`, `fixed_assets`, `borrowings`, `equity`, `dividends`, `depreciation`, ...) | Drives Laporan Arus Kas. `cash` marks cash and cash equivalents (asset accounts only). |
| `cash_flow_activity` | `operating`, `investing`, `financing` | Optional override; default comes from the tag. |
| `expense_function` | `cost_of_sales`, `selling`, `general_admin`, `finance`, `other`, `income_tax` | P&L accounts only. `finance` goes to Biaya Keuangan. |
| `expense_nature` | `changes_in_inventories`, `raw_materials`, `employee_benefits`, `depreciation`, `amortisation`, `impairment`, `rent`, `utilities`, `marketing`, `professional_fees`, `taxes_levies`, `finance_costs`, `income_tax`, `other` | For a by-nature analysis (PSAK 1 / PSAK 201 disclosure). |
| `oci_recycle` | `true`, `false`, null | Equity accounts only. Non-null marks an OCI (penghasilan komprehensif lain) reserve; `false` = not reclassified to profit or loss. |
| `is_monetary` (5.1) | `true`, `false`, null | Asset and liability accounts only, not structural. PSAK 221 monetary item for the FX revaluation; null = derived from `cash_flow_tag` ([fx.md](fx.md)). |
| `fiscal_treatment` | revenue: `taxable`, `final_income`, `non_taxable_income`; expense: `deductible`, `non_deductible`, `timing`, `partial` | P&L accounts only. |
| `fiscal_line` | `peredaran_usaha`, `harga_pokok_penjualan`, `biaya_usaha_lainnya`, `penghasilan_dari_luar_usaha`, `biaya_dari_luar_usaha`, `penghasilan_final`, `pajak_penghasilan` | Line of the corporate income-tax return (SPT Tahunan PPh Badan) the account feeds. These keys are a working mapping and are not yet verified against the current DJP form; G3 (tax) owns the final list. |
| `psak118_category` | `operating`, `investing`, `financing`, `income_tax`, `discontinued` | PSAK 118 (IFRS 18) P&L categories, carried for later use. |
| `sak_tiers` | list of `sak_indonesia`, `sak_ep`, `sak_emkm` | Informational: tiers the account applies to. |
| `parent_id` | account id | Header/sub-account hierarchy. A parent must be a non-postable header of the same element; a header with children cannot become postable. |
| `template_key` | string | Set on accounts installed from a template; used by insert-missing and `--sync`. |

Attributes not given are inherited from the parent account, then from the category `account_defaults`. The model
validates on every save (HTTP 422 with Indonesian or English messages).

## Templates

A template is `industry` x `entity` x `tier`:

- industry: `dagang` (trading), `jasa` (services), `manufaktur` (manufacturing)
- entity: `pt`, `cv`, `ud`, `koperasi` (equity section differs: modal saham / modal persekutuan / modal pemilik / simpanan pokok, wajib, SHU)
- tier: `sak_indonesia`, `sak_ep` (default), `sak_emkm` (no deferred tax, OCI, right-of-use or associates)

All 36 combinations come from one row set (`database/seeders/data/coa/template.php`); names are in
`lang/id/coa.php` and `lang/en/coa.php`. Tests check every combination for duplicate codes or names, missing
attributes, roles without a postable account and banned legacy terms.

## Installing a template

```bash
php artisan accounting:coa:seed --industry=dagang --entity=pt --tier=sak_ep [--locale=id] [--sync] [--allow-legacy] [--tenant=ID]
```

```php
(new AccountingSeeder)->withOptions(['industry' => 'jasa', 'entity' => 'cv', 'tier' => 'sak_emkm'])->run();
```

Defaults come from `config('accounting.coa')` (`ACCOUNTING_COA_INDUSTRY`, `ACCOUNTING_COA_ENTITY`,
`ACCOUNTING_COA_TIER`); the locale defaults to `accounting.default_language`.

- Insert-missing only: re-running adds what is missing and fills empty attributes; it never renames accounts or
  moves mapping lines the app changed.
- `--sync` resets rows that came from the template (`template_key`) to the template values.
- A code already used by an account that did not come from the template is reported as a conflict and left
  alone, with the template accounts under it.
- A chart without any template account (a 4.x chart) is refused unless `--allow-legacy`; use
  `accounting:coa:migrate` instead.

## Account roles

Services, tax logic and apps refer to stable role keys, never to account codes. `acc_account_roles` maps a role to
an account, by default (`scope_type = ''`) or as an override for one `entity`, `branch`, `counterparty` or
`product`. Resolution order: product, counterparty, branch, entity, default
(`Contracts\AccountRoleResolver`; bind your own implementation to change it).

```php
$roles = app(AccountRoleService::class);
$roles->resolve('pendapatan_penjualan', ['branch_id' => 'B1']); // account id or null
$roles->assign('kas', $accountId);                              // default mapping
$roles->assign('pendapatan_penjualan', $accountId, 'product', 'SKU-1');
$roles->missingRequired();                                      // required roles still unmapped
```

HTTP: `GET account-roles` (`Accounting.Roles.View`), `PUT account-roles/{role}` with `account_id`
(null removes), optional `scope_type` + `scope_id` (`Accounting.Roles.Edit`). Changing a default mapping also moves
the service mapping lines that still point at the previous default. Apps add roles in `accounting.roles.extra`.

Required roles (checked by `missingRequired()` and by `accounting:doctor` as `roles_required`): `kas`, `bank`, `piutang_usaha`,
`persediaan`, `ppn_masukan`, `utang_usaha`, `ppn_keluaran`, `saldo_laba`, `pendapatan_penjualan`,
`beban_pokok_penjualan`.

| Role | Label (id) | Element | Required | Template account |
|---|---|---|---|---|
| `kas` | Kas | asset | yes | `kas_besar` |
| `kas_kecil` | Kas Kecil | asset |  | `kas_kecil` |
| `bank` | Bank | asset | yes | `bank_idr` |
| `piutang_usaha` | Piutang Usaha | asset | yes | `piutang_usaha_pihak_ketiga` |
| `piutang_lain_lain` | Piutang Lain-lain | asset |  | `piutang_lain_lain` |
| `cadangan_kerugian_piutang` | Cadangan Kerugian Penurunan Nilai Piutang | asset |  | `cadangan_kerugian_piutang` |
| `persediaan` | Persediaan | asset | yes | dagang: `persediaan_barang_dagangan`, jasa: `persediaan_bahan_habis_pakai`, manufaktur: `persediaan_barang_jadi` |
| `persediaan_dalam_perjalanan` | Persediaan dalam Perjalanan | asset |  | `persediaan_dalam_perjalanan` |
| `uang_muka_pembelian` | Uang Muka Pembelian | asset |  | `uang_muka_pembelian` |
| `beban_dibayar_di_muka` | Beban Dibayar di Muka | asset |  | `beban_dibayar_di_muka_lainnya` |
| `ppn_masukan` | PPN Masukan | asset | yes | `ppn_masukan` |
| `ppn_masukan_belum_dikreditkan` | PPN Masukan Belum Dapat Dikreditkan | asset |  | `ppn_masukan_belum_dikreditkan` |
| `ppn_lebih_bayar` | PPN Lebih Bayar | asset |  | `ppn_lebih_bayar` |
| `pph22_dibayar_di_muka` | PPh Pasal 22 Dibayar di Muka | asset |  | `pph22_dibayar_di_muka` |
| `pph23_dibayar_di_muka` | PPh Pasal 23 Dibayar di Muka | asset |  | `pph23_dibayar_di_muka` |
| `pph25_dibayar_di_muka` | PPh Pasal 25 Dibayar di Muka | asset |  | `pph25_dibayar_di_muka` |
| `pph24_dibayar_di_muka` | PPh Pasal 24 Dibayar di Muka | asset |  | `pph24_dibayar_di_muka` |
| `pph_lebih_bayar` | PPh Badan Lebih Bayar | asset |  | `pph_lebih_bayar` |
| `pph_final_dibayar_di_muka` | PPh Final Dibayar di Muka | asset |  | `pph_final_dibayar_di_muka` |
| `akun_kliring` | Akun Kliring | asset |  | `akun_kliring` |
| `aset_tetap` | Aset Tetap | asset |  | `peralatan_kantor` |
| `akumulasi_penyusutan` | Akumulasi Penyusutan | asset |  | `akumulasi_penyusutan_peralatan_kantor` |
| `aset_pajak_tangguhan` | Aset Pajak Tangguhan | asset |  | `aset_pajak_tangguhan` |
| `utang_usaha` | Utang Usaha | liability | yes | `utang_usaha_pihak_ketiga` |
| `utang_lain_lain` | Utang Lain-lain | liability |  | `utang_lain_lain` |
| `uang_muka_pelanggan` | Uang Muka Pelanggan | liability |  | `uang_muka_pelanggan` |
| `beban_akrual` | Beban Akrual | liability |  | `beban_akrual` |
| `ppn_keluaran` | PPN Keluaran | liability | yes | `ppn_keluaran` |
| `ppn_kurang_bayar` | PPN Kurang Bayar | liability |  | `ppn_kurang_bayar` |
| `ppnbm_terutang` | PPnBM Terutang | liability |  | `ppnbm_terutang` |
| `ppn_dipungut_pemungut` | PPN Dipungut oleh Pemungut | liability |  | `ppn_dipungut_pemungut` |
| `utang_pph21` | Utang PPh Pasal 21 | liability |  | `utang_pph21` |
| `utang_pph23` | Utang PPh Pasal 23 | liability |  | `utang_pph23` |
| `utang_pph26` | Utang PPh Pasal 26 | liability |  | `utang_pph26` |
| `utang_pph4_2` | Utang PPh Pasal 4 Ayat (2) | liability |  | `utang_pph4_2` |
| `utang_pph15` | Utang PPh Pasal 15 | liability |  | `utang_pph15` |
| `utang_pph22` | Utang PPh Pasal 22 | liability |  | `utang_pph22` |
| `utang_pph25` | Utang PPh Pasal 25 | liability |  | `utang_pph25` |
| `utang_pph29` | Utang PPh Pasal 29 | liability |  | `utang_pph29` |
| `utang_pajak_lainnya` | Utang Pajak Lainnya | liability |  | `utang_pajak_lainnya` |
| `utang_gaji` | Utang Gaji | liability |  | `utang_gaji` |
| `utang_bpjs` | Utang BPJS | liability |  | `utang_bpjs` |
| `utang_dividen` | Utang Dividen | liability |  | `utang_dividen` |
| `liabilitas_pajak_tangguhan` | Liabilitas Pajak Tangguhan | liability |  | `liabilitas_pajak_tangguhan` |
| `modal_disetor` | Modal Disetor | equity |  | pt: `modal_saham`, cv: `modal_sekutu_komplementer`, ud: `modal_pemilik`, koperasi: `simpanan_pokok` |
| `saldo_laba` | Saldo Laba | equity | yes | pt: `saldo_laba_belum_dicadangkan`, cv: `saldo_laba`, ud: `saldo_laba`, koperasi: `shu_belum_dibagi` |
| `prive_dividen` | Dividen / Prive | equity |  | pt: `dividen`, cv: `prive_sekutu`, ud: `prive` |
| `ikhtisar_laba_rugi` | Ikhtisar Laba Rugi | equity |  | `ikhtisar_laba_rugi` |
| `ekuitas_saldo_awal` | Ekuitas Saldo Awal | equity |  | `ekuitas_saldo_awal` |
| `surplus_revaluasi` | Surplus Revaluasi | equity |  | `surplus_revaluasi` |
| `pendapatan_penjualan` | Pendapatan Penjualan | revenue | yes | dagang: `pendapatan_penjualan_barang`, manufaktur: `pendapatan_penjualan_barang`, jasa: `pendapatan_jasa` |
| `pendapatan_jasa` | Pendapatan Jasa | revenue |  | `pendapatan_jasa` |
| `retur_penjualan` | Retur Penjualan | revenue |  | dagang: `retur_penjualan`, manufaktur: `retur_penjualan`, jasa: `potongan_penjualan` |
| `potongan_penjualan` | Potongan Penjualan | revenue |  | `potongan_penjualan` |
| `beban_pokok_penjualan` | Beban Pokok Penjualan | expense | yes | dagang: `beban_pokok_penjualan`, manufaktur: `beban_pokok_penjualan`, jasa: `beban_pokok_pendapatan_jasa` |
| `penyesuaian_persediaan` | Penyesuaian Persediaan | expense |  | `penyesuaian_persediaan` |
| `beban_gaji` | Beban Gaji | expense |  | `beban_gaji` |
| `beban_operasional` | Beban Operasional | expense |  | `beban_umum_lainnya` |
| `beban_penyusutan` | Beban Penyusutan | expense |  | `beban_penyusutan` |
| `beban_amortisasi` | Beban Amortisasi | expense |  | `beban_amortisasi` |
| `beban_kerugian_piutang` | Beban Kerugian Penurunan Nilai Piutang | expense |  | `beban_kerugian_penurunan_nilai_piutang` |
| `pendapatan_lain_lain` | Pendapatan Lain-lain | revenue |  | `pendapatan_lain_lain` |
| `pendapatan_bunga` | Pendapatan Bunga | revenue |  | `pendapatan_bunga` |
| `laba_selisih_kurs` | Laba Selisih Kurs | revenue |  | `laba_selisih_kurs` |
| `laba_rugi_selisih_kurs_direalisasi` | Laba (Rugi) Selisih Kurs Direalisasi | revenue |  | `laba_rugi_selisih_kurs_direalisasi` |
| `laba_rugi_selisih_kurs_belum_direalisasi` | Laba (Rugi) Selisih Kurs Belum Direalisasi | revenue |  | `laba_rugi_selisih_kurs_belum_direalisasi` |
| `rugi_selisih_kurs` | Rugi Selisih Kurs | expense |  | `rugi_selisih_kurs` |
| `laba_pelepasan_aset_tetap` | Laba Pelepasan Aset Tetap | revenue |  | `laba_pelepasan_aset_tetap` |
| `rugi_pelepasan_aset_tetap` | Rugi Pelepasan Aset Tetap | expense |  | `rugi_pelepasan_aset_tetap` |
| `beban_bunga` | Beban Bunga | expense |  | `beban_bunga` |
| `beban_administrasi_bank` | Beban Administrasi Bank | expense |  | `beban_administrasi_bank` |
| `beban_pph_final` | Beban PPh Final | expense |  | `beban_pph_final` |
| `selisih_pembulatan` | Selisih Pembulatan | expense |  | `selisih_pembulatan` |
| `beban_pajak_kini` | Beban Pajak Kini | expense |  | `beban_pajak_kini` |
| `beban_pajak_tangguhan` | Beban Pajak Tangguhan | expense |  | `beban_pajak_tangguhan` |

## Services and mapping lines

Seeded service lines carry a `role_key`. `journalByMapping()` picks the account of a line as follows: a dynamic
line uses the caller's `account_id`; otherwise a scoped role override for the journal (`entity_id`, `branch_id` on
the payload, `counterparty_id`, `product_id` on the item or payload) applies while the line's `account_id` is empty
or equals the role default; a line pointed at another account keeps it. Then the line's own `account_id`, then the
role's default mapping. Clear a line's `role_key` through the services API (`mappings.*.role_key: null`) to opt it
out of roles. Existing 4.x calls keep working unchanged.

The `TAX_*` services added by the 5.0 tax workstream are posted by `Accounting::taxPosting()` (journal examples in
[tax.md](tax.md)); optional lines carry zero when not used.

Changes against the 4.x seed: cash and bank are separate roles; sales returns and discounts are contra revenue under
Pendapatan; PPN Masukan is a current asset; `PURCHASE_CASH_VAT` and `PURCHASE_CREDIT_VAT` added; `STOCK_TRANSFER`
has dynamic inventory lines; `MONTH_END_CLOSING` is no longer seeded (month closing posts no journal); VAT names
no longer contain a rate.

| Service | Lines (mapping_key: position role) |
|---|---|
| `SALES_CASH` | `sales_cash_cash_d`: D `kas` (dynamic)<br>`sales_cash_sales_k`: K `pendapatan_penjualan`<br>`sales_cash_cogs_d`: D `beban_pokok_penjualan`<br>`sales_cash_inventory_k`: K `persediaan` |
| `SALES_CREDIT` | `sales_credit_ar_d`: D `piutang_usaha`<br>`sales_credit_sales_k`: K `pendapatan_penjualan`<br>`sales_credit_cogs_d`: D `beban_pokok_penjualan`<br>`sales_credit_inventory_k`: K `persediaan` |
| `SALES_CASH_VAT` | `sales_cash_vat_cash_d`: D `kas` (dynamic)<br>`sales_cash_vat_sales_k`: K `pendapatan_penjualan`<br>`sales_cash_vat_vat_k`: K `ppn_keluaran`<br>`sales_cash_vat_cogs_d`: D `beban_pokok_penjualan`<br>`sales_cash_vat_inventory_k`: K `persediaan` |
| `SALES_CREDIT_VAT` | `sales_credit_vat_ar_d`: D `piutang_usaha`<br>`sales_credit_vat_sales_k`: K `pendapatan_penjualan`<br>`sales_credit_vat_vat_k`: K `ppn_keluaran`<br>`sales_credit_vat_cogs_d`: D `beban_pokok_penjualan`<br>`sales_credit_vat_inventory_k`: K `persediaan` |
| `SALES_RETURN` | `sales_return_sales_return_d`: D `retur_penjualan`<br>`sales_return_receivable_k`: K `piutang_usaha` (dynamic)<br>`sales_return_inventory_d`: D `persediaan`<br>`sales_return_cogs_k`: K `beban_pokok_penjualan` |
| `SALES_DISCOUNT` | `sales_discount_discount_d`: D `potongan_penjualan`<br>`sales_discount_receivable_k`: K `piutang_usaha` (dynamic) |
| `SALES_WRITE_OFF` | `sales_writeoff_bad_debt_d`: D `beban_kerugian_piutang`<br>`sales_writeoff_ar_k`: K `piutang_usaha` |
| `PURCHASE_CASH` | `purchase_cash_inventory_d`: D `persediaan`<br>`purchase_cash_cash_k`: K `kas` (dynamic) |
| `PURCHASE_CREDIT` | `purchase_credit_inventory_d`: D `persediaan`<br>`purchase_credit_ap_k`: K `utang_usaha` |
| `PURCHASE_CASH_VAT` | `purchase_cash_vat_inventory_d`: D `persediaan` (dynamic)<br>`purchase_cash_vat_vat_d`: D `ppn_masukan`<br>`purchase_cash_vat_cash_k`: K `kas` (dynamic) |
| `PURCHASE_CREDIT_VAT` | `purchase_credit_vat_inventory_d`: D `persediaan` (dynamic)<br>`purchase_credit_vat_vat_d`: D `ppn_masukan`<br>`purchase_credit_vat_ap_k`: K `utang_usaha` |
| `PURCHASE_RETURN` | `purchase_return_ap_d`: D `utang_usaha`<br>`purchase_return_inventory_k`: K `persediaan` |
| `STOCK_OPENING` | `stock_opening_inventory_d`: D `persediaan`<br>`stock_opening_opening_balance_k`: K `ekuitas_saldo_awal` |
| `STOCK_ADJUSTMENT_PLUS` | `stock_adjustment_plus_inventory_d`: D `persediaan`<br>`stock_adjustment_plus_gain_k`: K `penyesuaian_persediaan` |
| `STOCK_ADJUSTMENT_MINUS` | `stock_adjustment_minus_loss_d`: D `penyesuaian_persediaan`<br>`stock_adjustment_minus_inventory_k`: K `persediaan` |
| `STOCK_TRANSFER` | `stock_transfer_inventory_d`: D `persediaan` (dynamic)<br>`stock_transfer_inventory_k`: K `persediaan` (dynamic) |
| `STOCK_OPNAME_GAIN` | `stock_opname_gain_inventory_d`: D `persediaan`<br>`stock_opname_gain_gain_k`: K `penyesuaian_persediaan` |
| `STOCK_OPNAME_LOSS` | `stock_opname_loss_loss_d`: D `penyesuaian_persediaan`<br>`stock_opname_loss_inventory_k`: K `persediaan` |
| `CASH_IN` | `cash_in_cash_d`: D `kas` (dynamic)<br>`cash_in_other_income_k`: K `pendapatan_lain_lain` (dynamic) |
| `CASH_OUT` | `cash_out_expense_d`: D `beban_operasional` (dynamic)<br>`cash_out_cash_k`: K `kas` (dynamic) |
| `BANK_TRANSFER` | `bank_transfer_destination_bank_d`: D `bank` (dynamic)<br>`bank_transfer_source_bank_k`: K `kas` (dynamic) |
| `JOURNAL_MANUAL` | `manual_journal`: D `akun_kliring` (dynamic) (optional) |
| `PETTY_CASH` | `petty_cash_fund_d`: D `kas_kecil`<br>`petty_cash_cash_k`: K `bank` (dynamic) |
| `EXPENSE` | `expense_expense_d`: D `beban_operasional` (dynamic)<br>`expense_cash_k`: K `kas` (dynamic) |
| `PREPAID_EXPENSE` | `prepaid_expense_asset_d`: D `beban_dibayar_di_muka`<br>`prepaid_expense_cash_k`: K `bank` (dynamic)<br>`prepaid_expense_amortization_d`: D `beban_operasional` (dynamic) (optional)<br>`prepaid_expense_asset_k`: K `beban_dibayar_di_muka` (optional) |
| `PAYROLL` | `payroll_salary_expense_d`: D `beban_gaji`<br>`payroll_cash_k`: K `bank` (dynamic) |
| `PAYROLL_ACCRUAL` | `payroll_accrual_expense_d`: D `beban_gaji`<br>`payroll_accrual_payable_k`: K `utang_gaji` |
| `ASSET_PURCHASE` | `asset_purchase_asset_d`: D `aset_tetap` (dynamic)<br>`asset_purchase_cash_k`: K `bank` (dynamic) |
| `ASSET_DEPRECIATION` | `asset_depreciation_expense_d`: D `beban_penyusutan`<br>`asset_depreciation_accumulated_k`: K `akumulasi_penyusutan` (dynamic) |
| `ASSET_DISPOSAL` | `asset_disposal_accumulated_d`: D `akumulasi_penyusutan` (dynamic)<br>`asset_disposal_asset_k`: K `aset_tetap` (dynamic)<br>`asset_disposal_proceeds_d`: D `bank` (dynamic) (optional)<br>`asset_disposal_loss_d`: D `rugi_pelepasan_aset_tetap` (optional)<br>`asset_disposal_gain_k`: K `laba_pelepasan_aset_tetap` (optional) |
| `ASSET_REVALUATION` | `asset_revaluation_asset_d`: D `aset_tetap` (dynamic)<br>`asset_revaluation_reserve_k`: K `surplus_revaluasi` |
| `CUSTOMER_RECEIVABLE_PAYMENT` | `receivable_payment_cash_d`: D `bank` (dynamic)<br>`receivable_payment_ar_k`: K `piutang_usaha` |
| `CUSTOMER_RECEIVABLE_WRITE_OFF` | `receivable_writeoff_bad_debt_d`: D `beban_kerugian_piutang`<br>`receivable_writeoff_ar_k`: K `piutang_usaha` |
| `VENDOR_PAYMENT` | `vendor_payment_ap_d`: D `utang_usaha`<br>`vendor_payment_cash_k`: K `bank` (dynamic) |
| `VENDOR_PAYABLE_WRITE_OFF` | `vendor_writeoff_ap_d`: D `utang_usaha`<br>`vendor_writeoff_income_k`: K `pendapatan_lain_lain` |
| `TAX_OUTPUT` | `tax_output_receivable_d`: D `piutang_usaha` (dynamic)<br>`tax_output_vat_k`: K `ppn_keluaran` |
| `TAX_INPUT` | `tax_input_vat_d`: D `ppn_masukan`<br>`tax_input_payable_k`: K `utang_usaha` (dynamic) |
| `VAT_PAYMENT` | `vat_payment_vat_d`: D `ppn_kurang_bayar` (dynamic)<br>`vat_payment_cash_k`: K `bank` (dynamic) |
| `TAX_PAYMENT` | `tax_payment_payable_d`: D `utang_pajak_lainnya` (dynamic)<br>`tax_payment_cash_k`: K `bank` (dynamic) |
| `TAX_SALES_PPN` | `tax_sales_receivable_d`: D `piutang_usaha` (dynamic)<br>`tax_sales_ppn_collected_d`: D `ppn_dipungut_pemungut` (optional)<br>`tax_sales_revenue_k`: K `pendapatan_penjualan` (dynamic)<br>`tax_sales_ppn_k`: K `ppn_keluaran` (optional)<br>`tax_sales_ppnbm_k`: K `ppnbm_terutang` (optional)<br>`tax_sales_cogs_d`: D `beban_pokok_penjualan` (optional)<br>`tax_sales_inventory_k`: K `persediaan` (dynamic, optional) |
| `TAX_SALES_RETURN_PPN` | `tax_sales_return_return_d`: D `retur_penjualan` (dynamic)<br>`tax_sales_return_ppn_d`: D `ppn_keluaran` (optional)<br>`tax_sales_return_ppnbm_d`: D `ppnbm_terutang` (optional)<br>`tax_sales_return_ppn_collected_k`: K `ppn_dipungut_pemungut` (optional)<br>`tax_sales_return_receivable_k`: K `piutang_usaha` (dynamic)<br>`tax_sales_return_inventory_d`: D `persediaan` (dynamic, optional)<br>`tax_sales_return_cogs_k`: K `beban_pokok_penjualan` (optional) |
| `TAX_PURCHASE_PPN` | `tax_purchase_cost_d`: D `persediaan` (dynamic)<br>`tax_purchase_ppn_d`: D `ppn_masukan` (optional)<br>`tax_purchase_payable_k`: K `utang_usaha` (dynamic)<br>`tax_purchase_withholding_k`: K `utang_pph23` (dynamic, optional) |
| `TAX_PURCHASE_RETURN_PPN` | `tax_purchase_return_payable_d`: D `utang_usaha` (dynamic)<br>`tax_purchase_return_cost_k`: K `persediaan` (dynamic)<br>`tax_purchase_return_ppn_k`: K `ppn_masukan` (optional) |
| `TAX_PPN_NETTING` | `tax_ppn_netting_output_d`: D `ppn_keluaran` (optional)<br>`tax_ppn_netting_overpaid_d`: D `ppn_lebih_bayar` (optional)<br>`tax_ppn_netting_input_k`: K `ppn_masukan` (optional)<br>`tax_ppn_netting_collected_k`: K `ppn_dipungut_pemungut` (optional)<br>`tax_ppn_netting_overpaid_k`: K `ppn_lebih_bayar` (optional)<br>`tax_ppn_netting_payable_k`: K `ppn_kurang_bayar` (optional)<br>`tax_ppn_netting_output_k`: K `ppn_keluaran` (optional)<br>`tax_ppn_netting_input_d`: D `ppn_masukan` (optional)<br>`tax_ppn_netting_collected_d`: D `ppn_dipungut_pemungut` (optional) |
| `TAX_VENDOR_PAYMENT_WHT` | `tax_vendor_payment_payable_d`: D `utang_usaha` (dynamic)<br>`tax_vendor_payment_cash_k`: K `bank` (dynamic)<br>`tax_vendor_payment_withholding_k`: K `utang_pph23` (dynamic, optional) |
| `TAX_CUSTOMER_PAYMENT_WHT` | `tax_customer_payment_cash_d`: D `bank` (dynamic)<br>`tax_customer_payment_prepaid_d`: D `pph23_dibayar_di_muka` (dynamic, optional)<br>`tax_customer_payment_receivable_k`: K `piutang_usaha` (dynamic) |
| `TAX_PAYROLL_PPH21` | `tax_payroll_salary_d`: D `beban_gaji` (dynamic)<br>`tax_payroll_bpjs_employer_d`: D `beban_gaji` (dynamic, optional)<br>`tax_payroll_pph21_refund_d`: D `utang_pph21` (optional)<br>`tax_payroll_pph21_k`: K `utang_pph21` (optional)<br>`tax_payroll_bpjs_k`: K `utang_bpjs` (optional)<br>`tax_payroll_net_k`: K `utang_gaji` (dynamic, optional) |
| `TAX_PPH25_INSTALLMENT` | `tax_pph25_prepaid_d`: D `pph25_dibayar_di_muka`<br>`tax_pph25_cash_k`: K `bank` (dynamic) |
| `TAX_CURRENT_INCOME_TAX` | `tax_current_expense_d`: D `beban_pajak_kini` (optional)<br>`tax_current_overpaid_d`: D `pph_lebih_bayar` (optional)<br>`tax_current_pph22_k`: K `pph22_dibayar_di_muka` (optional)<br>`tax_current_pph23_k`: K `pph23_dibayar_di_muka` (optional)<br>`tax_current_pph24_k`: K `pph24_dibayar_di_muka` (optional)<br>`tax_current_pph25_k`: K `pph25_dibayar_di_muka` (optional)<br>`tax_current_payable_k`: K `utang_pph29` (optional) |
| `TAX_DEFERRED` | `tax_deferred_asset_d`: D `aset_pajak_tangguhan` (optional)<br>`tax_deferred_liability_d`: D `liabilitas_pajak_tangguhan` (optional)<br>`tax_deferred_expense_d`: D `beban_pajak_tangguhan` (optional)<br>`tax_deferred_asset_k`: K `aset_pajak_tangguhan` (optional)<br>`tax_deferred_liability_k`: K `liabilitas_pajak_tangguhan` (optional)<br>`tax_deferred_benefit_k`: K `beban_pajak_tangguhan` (optional) |
| `YEAR_END_CLOSING` | `year_closing_income_summary_d`: D `ikhtisar_laba_rugi`<br>`year_closing_retained_earnings_k`: K `saldo_laba` |

## Statements

`StatementService` (HTTP under `statements/`, permission `Accounting.Reports.View`; `format=csv` also needs
`Accounting.Reports.Export`):

| Endpoint | Statement | Parameters |
|---|---|---|
| `statements` | statement set for a tier | `tier` |
| `statements/financial-position` | Laporan Posisi Keuangan | `as_of`, `compare_as_of` (default: end of previous fiscal year) |
| `statements/profit-or-loss` | Laporan Laba Rugi dan Penghasilan Komprehensif Lain (SAK EMKM: Laporan Laba Rugi) | `start_date`, `end_date`, `compare_start_date`, `compare_end_date` (default: same range one year earlier) |
| `statements/changes-in-equity` | Laporan Perubahan Ekuitas (modal, saldo laba, PKL) | as above |
| `statements/cash-flow` | Laporan Arus Kas, `method=indirect` (default) or `direct` | as above |
| `statements/trial-balance` | Neraca Saldo: saldo awal, mutasi debit, mutasi kredit, saldo akhir | `start_date`, `end_date` |
| `statements/general-ledger` | Buku Besar, paginated, running balance (a header account covers its sub-accounts) | `account_id`, `start_date`, `end_date`, `page`, `per_page` (max `accounting.statements.max_per_page`) |
| `statements/general-journal` | Jurnal Umum, paginated | `start_date`, `end_date`, `page`, `per_page` |
| `statements/category-tree` (5.4) | Saldo per Kategori Akun: SAK sections -> account categories -> subcategories -> accounts, rolled-up totals | `end_date`, `start_date` (default: fiscal year start), `include_zero` |

Every statement accepts `tier`, `format=json|csv` and the dimension filters `entity_id`, `branch_id` (journal
header) and `project_id`, `cost_center_id` (journal line). A filter whose column does not exist in the journal
schema yet is rejected with 422, never ignored.

Statements count posted journals (and reversed originals together with their reversals). Profit or loss, changes
in equity and cash flow leave out `YEAR_END_CLOSING` journals. Captions follow `accounting.default_language`.

### Saldo per Kategori Akun (category tree, 5.4)

`Accounting::statements()->categoryTree($start, $end, $filters = [], $includeZero = false)` /
`GET statements/category-tree?end_date=2026-12-31[&start_date=2026-01-01&include_zero=1]`: the account-category tree
(`acc_account_categories`, `parent_id`) with balances, for screens and reports that follow the chart's own grouping
instead of the SAK statement layout.

- `sections[]`: `aset`, `liabilitas`, `ekuitas`, `pendapatan`, `beban` (by the root category's `type`; labels ASET,
  LIABILITAS, EKUITAS, PENDAPATAN, BEBAN), each `{key, type, label, total, categories[]}`; a category is
  `{category_id, code, name, level, total, children[], accounts[{account_id, code, name, is_header, balance}]}` and
  its `total` is its subcategories plus its own accounts. Amounts are signed to the section's normal side (a contra
  account such as akumulasi penyusutan is negative under ASET).
- aset / liabilitas / ekuitas: balances at the end of `end_date`; ekuitas also lists `earnings[]` (saldo laba tahun
  sebelumnya belum ditutup, laba (rugi) tahun berjalan) exactly as the Laporan Posisi Keuangan, so `total_ekuitas`
  and `total_liabilitas_dan_ekuitas` equal that statement's. pendapatan / beban: movements in `start_date..end_date`
  without year-end closing journals, as the Laporan Laba Rugi; the subtotal `laba_periode_berjalan` (row and
  `totals`) = pendapatan - beban of that range, equal to the Laporan Laba Rugi's `laba_tahun_berjalan` for the same
  range (other comprehensive income sits in equity accounts and is not part of it). The equity row
  `laba_tahun_berjalan` is the fiscal-year-to-date profit of the Laporan Posisi Keuangan; the two differ when
  `start_date` is not the fiscal year start.
- Sections follow the statements' classification: an account is placed by its `account_type` element (no type =
  aset, as in the statements), under its own category. A category of one type holding an account of another element
  (legacy charts) appears, pruned, in that element's section too, so the section totals always equal the statements.
- Same source of truth and rules as the statements: `acc_daily_balances` when the filters are tracked dimensions,
  else posted journal lines; reversed originals counted with their reversals (net zero); filters `entity_id`,
  `branch_id`, `project_id`, `cost_center_id` (422 when the column is missing). `checks.is_balanced`.
- `rows[]` is the same tree flattened in the statement row shape (`heading`, `category`, `account`, `total`,
  `subtotal`, `amounts.current`), used by `format=csv|xlsx|pdf` and `accounting:export category-tree`. Zero accounts
  and empty categories are left out unless `include_zero`.

Cash flow: cash and cash equivalents are the accounts tagged `cash`. Indirect: profit for the period, then each
balance-sheet account's movement grouped by tag (non-cash adjustments `depreciation`, `amortisation`,
`impairment`, `deferred_tax`; working capital; investing; financing). Direct: the counterpart lines of journals that
touch cash, grouped by the counterpart's tag. `checks.is_reconciled` compares opening cash plus net change with the
cash accounts' closing balance. Non-cash entries between two non-cash balance-sheet accounts (for example an asset
revaluation) still show in the indirect method as an investing outflow and a financing inflow that net to zero.

Year-end close posts into the `saldo_laba` role, one closing journal per entity (and per branch when
`accounting.dimensions.branch` is on), each resolving `saldo_laba` with its own entity / branch override; per-entity
statements of the next year therefore open with no P&L balance. An unmapped role is an error on a 5.0 chart; only a pure 4.x chart
(no template accounts) falls back to `accounting.closing.retained_earnings_account` (null = 4.x seed code `3101`). With `accounting.closing.use_income_summary` the closing journal also passes through the
`ikhtisar_laba_rugi` role.

## Bring your own chart (`accounting:coa:import`, 5.2)

For an app that keeps its own chart and codes (Financia, toko-bengkel 4/5-digit codes, Elgibor's
legacy numbering where 4xx is equity): install without the template, import the chart, map the roles.

```bash
php artisan accounting:install --chart=none [--industry= --entity= --tier= --tenancy= --tenant=ID]
php artisan accounting:coa:import bagan-akun.csv --dry-run [--tenant=ID] [--suggest-names]
php artisan accounting:coa:import bagan-akun.csv [--update] [--rename-legacy-terms] [--tenant=ID]
php artisan accounting:roles:template --output=peran.csv [--tenant=ID]
php artisan accounting:roles:map peran.csv [--dry-run] [--tenant=ID]
php artisan accounting:doctor [--tenant=ID]
```

**`install --chart=none`** (default `--chart=template`, unchanged) publishes the config, migrates, seeds the tax codes
and every template service with its mapping lines (role keys, no account yet: `--industry/--entity/--tier` pick the
service set), syncs permissions and runs the doctor. No template account or category is created. While the chart is
empty the doctor reports `roles_required` as a **warning** that names the next two steps; once accounts exist,
unmapped required roles are an error again.

**`accounting:coa:import {source}`**: `source` is a CSV file (`--format=csv`, the only format) or the class name of
an app binding of `Contracts\LegacyChartSource` (`accounts(): iterable` of rows with the same keys, e.g. an app
reading its own accounts table). Columns (header row, any order, case-insensitive; `,` or `;` separated, detected
from the header line, as `accounting:roles:map`):

| Column | Required | Values |
|---|---|---|
| `code` | yes | the app's code, kept as is (max 30) |
| `name` | yes | max 200 |
| `account_type` | yes | explicit, never derived from the code: `asset`, `liability`, `equity`, `revenue`, `cost_of_revenue`, `operating_expense`, `other_income`, `other_expense`, `income_tax`, or `aset`, `liabilitas`, `ekuitas`, `pendapatan`, `beban_pokok`, `beban` / `beban_usaha`, `pendapatan_lain`, `beban_lain`, `beban_pajak` |
| `parent_code` | no | a code in the file or already in the chart; the parent becomes a non-postable header |
| `normal_balance` | no | `debit`/`kredit` (`d`/`k`, `credit`); opposite of the type's normal balance = contra account (`is_contra`), e.g. Akumulasi Penyusutan, Retur Penjualan |
| `cash_flow_tag` | no | a `CashFlowTag` value (`cash`, `receivables`, `payables`, ...); else inherited from the parent / category |
| `is_monetary` | no | `1/0`, `ya/tidak`, `true/false` (asset/liability only; FX revaluation) |
| `active` | no | same booleans; default active |
| `category_code` | no | an existing category of the same element |
| `current_class`, `cash_flow_activity`, `expense_function`, `expense_nature`, `oci_recycle`, `fiscal_treatment`, `fiscal_line`, `psak118_category`, `is_contra` | no | as in [Account attributes](#account-attributes) |

Accounts without a parent or `category_code` go to the template's root category for their type, created on first use
(`11`/`12`/`1` aset lancar / tidak lancar / no `current_class`, `21`/`22`/`2` liabilitas, `3` ekuitas, `4` pendapatan,
`5` beban pokok, `6` beban usaha, `7`/`8` lain-lain, `9` beban pajak), so they inherit its defaults (cash-flow tag,
fiscal line). Children use their parent's category. Give `current_class` on balance-sheet headers so the Laporan
Posisi Keuangan can split lancar / tidak lancar.

Validation is fail-closed: every row is checked first and **all** problems are printed (duplicate codes, missing
code/name, unknown types or attribute values, invalid booleans / normal balance, missing parents, cycles, a type whose
element differs from its parent's, unknown or mismatching categories, an account with postings that would become a
header); then all rows are written in one transaction through Eloquent (AccountAttributes validation, `acc_audit_logs`
entries). Any error rolls the whole import back and exits 1. `--dry-run` runs the same writes and rolls them back.

Idempotent upsert keyed by code: without `--update` an existing code is left as is (insert-missing; the only change
is that an existing postable account without postings that receives sub-accounts becomes a header); with `--update`
its name, active flag, `is_monetary`, parent and attributes follow the file. An account that already has postings
never gets a structural field changed (`Account::STRUCTURAL_FIELDS`: type, normal balance, contra, parent, category,
current class, cash-flow tag/activity): the difference is reported as `locked` and kept (a set value never changes,
an empty 4.x value may only receive its category default, like the model lock); other fields and other rows are
still applied. An unchanged re-run writes nothing (no audit rows).

Naming: names with legacy terms (Hutang, Kewajiban, Harga Pokok, Laba Ditahan, Aktiva, Pasiva, Dibayar/Diterima
Dimuka) are counted as warnings; `--suggest-names` lists each with the SAK name (Utang, Liabilitas, Beban Pokok, Saldo
Laba, Aset, ..., all-caps names stay all caps). Names are renamed only with `--rename-legacy-terms`.

**`accounting:roles:template`** prints (or `--output=` writes) a CSV of every role: `role_key, account_code (current
default mapping), entity, branch, expected_type, required, description_id, description_en`. Fill `account_code` and
feed it back. Cells starting with `=`, `+`, `-`, `@`, tab or CR are prefixed with `'` (spreadsheet
formula injection).

**`accounting:roles:map {csv}`**: columns `role_key, account_code` and optional `entity` or `branch` (one scope per
row; both empty = the default mapping); other columns are ignored and rows with an empty `account_code` are skipped.
Every row is validated first (known role, account exists, active, postable, element equal to the role's expected class,
no duplicate role+scope); any error = nothing mapped, exit 1. Then all rows are assigned in one transaction through
`AccountRoleService::assign()` (service lines of the role follow the new default). The command ends with the required
roles still unmapped.

## Migrating a 4.x chart (`accounting:coa:migrate`)

```bash
php artisan accounting:coa:migrate --map=database/seeders/data/coa/legacy-4x-map.csv [--industry= --entity= --tier=] [--dry-run] [--tenant=ID]
```

A relative `--map` path that does not exist in the app falls back to the package directory (5.0.1+), so the shipped
maps work from the app root; your own copy is read from the app path you give.

The CSV has `account_code` plus `template_code` (copy that template account's attributes) and/or `roles` (`;` or `|`
separated), and optional explicit attribute columns (`account_type`, `normal_balance`, `is_contra`,
`current_class`, `cash_flow_activity`, `cash_flow_tag`, `expense_function`, `expense_nature`, `oci_recycle`,
`fiscal_treatment`, `fiscal_line`, `psak118_category`). Codes are never changed. An optional `name` column renames the
account (audited; allowed on posted accounts, the name is not a structural field), only when the account's current
name equals the optional `current_name` column (case-insensitive; empty = always), so customised or English names
are kept. All rows are validated first (unknown accounts, template codes or roles, attribute rules), then applied in
one transaction; `--dry-run` shows every rename as `old → new`.
The 4.x seed categories still carrying a 4.x name 5.0 no longer uses (Kewajiban, Kewajiban Lancar, Kewajiban
Jangka Panjang, Harga Pokok Penjualan, Beban Dibayar Dimuka) are renamed to the SAK terms in the same transaction
(matched by category code and unchanged name; audited).

Roles used by the template's `TAX_*` services (and, since 5.1, the FX roles `laba_rugi_selisih_kurs_direalisasi` / `laba_rugi_selisih_kurs_belum_direalisasi`) that are still unmapped after the file (a 4.x chart has no PPh,
PPN kurang/lebih bayar, PPnBM, BPJS or deferred-tax accounts) get their template account inserted with the template
code and name, without `template_key` (the chart stays a 4.x chart), and are mapped. An existing account with that
code or name is reused only when it is the same account (same name, active, postable, same element); a code used by
any other account is left alone and the role is reported unmapped, so map it yourself with the `roles` column.

The upgrade migration already classifies 4.x accounts from their category lineage defaults (and the old
`accounting.cash_flow` lists when still present). Untouched 4.x seed accounts that the category gets wrong are
special-cased by code **and** seed name (accumulated depreciation 1251/1252/1502 contra, PPN Masukan 1601 current,
Saldo Laba 3101 / 3030 / Ikhtisar 3301 retained earnings, Prive 3020 contra drawings, Cadangan Revaluasi 3201 OCI,
Diskon/Retur Penjualan 5601/5701 contra revenue). Renamed or custom accounts are never reclassified by name;
`coa:migrate` refines them and maps the roles.

The shipped maps target the **dagang** template for PT/CV/UD: `legacy-4x-map.csv` (SAK Indonesia / SAK EP) and
`legacy-4x-map-emkm.csv` (SAK EMKM: no OCI, so Cadangan Revaluasi 3201 is left as backfilled). For other industries
or koperasi copy and edit one (`--dry-run` lists every row that does not resolve). Both rename the 4.x seed names
5.0 no longer uses (Hutang → Utang, Laba Ditahan → Saldo Laba, Harga Pokok Penjualan → Beban Pokok Penjualan,
Modal Pemilik → Modal Disetor, Dibayar Dimuka → Dibayar di Muka); clear the `name` cell to keep a name.

## Template accounts

Rows without "Only for" are in every template. Accounts with children become non-postable headers.

| Code | Key | Nama (id) | Name (en) | Class | Only for |
|---|---|---|---|---|---|
| 1 | `aset` | **Aset** | **Assets** | category (asset) | |
| 11 | `aset_lancar` | **Aset Lancar** | **Current Assets** | category (asset) | |
| 12 | `aset_tidak_lancar` | **Aset Tidak Lancar** | **Non-current Assets** | category (asset) | |
| 2 | `liabilitas` | **Liabilitas** | **Liabilities** | category (liability) | |
| 21 | `liabilitas_jangka_pendek` | **Liabilitas Jangka Pendek** | **Current Liabilities** | category (liability) | |
| 22 | `liabilitas_jangka_panjang` | **Liabilitas Jangka Panjang** | **Non-current Liabilities** | category (liability) | |
| 3 | `ekuitas` | **Ekuitas** | **Equity** | category (equity) | |
| 4 | `pendapatan` | **Pendapatan** | **Revenue** | category (revenue) | |
| 5 | `beban_pokok_pendapatan` | **Beban Pokok Pendapatan** | **Cost of Revenue** | category (expense) | |
| 6 | `beban_usaha` | **Beban Usaha** | **Operating Expenses** | category (expense) | |
| 61 | `beban_penjualan` | **Beban Penjualan** | **Selling Expenses** | category (expense) | |
| 62 | `beban_umum_dan_administrasi` | **Beban Umum dan Administrasi** | **General and Administrative Expenses** | category (expense) | |
| 7 | `pendapatan_lain_lain_kelompok` | **Pendapatan Lain-lain** | **Other Income** | category (revenue) | |
| 8 | `beban_lain_lain_kelompok` | **Beban Lain-lain** | **Other Expenses** | category (expense) | |
| 9 | `beban_pajak_penghasilan` | **Beban Pajak Penghasilan** | **Income Tax Expense** | category (expense) | |
| 1101 | `kas_dan_setara_kas` | Kas dan Setara Kas | Cash and Cash Equivalents |  |  |
| 110101 | `kas_besar` | Kas Besar | Cash on Hand |  |  |
| 110102 | `kas_kecil` | Kas Kecil | Petty Cash |  |  |
| 110103 | `bank_idr` | Bank (IDR) | Bank (IDR) |  |  |
| 110104 | `bank_valas` | Bank (Valuta Asing) | Bank (Foreign Currency) |  |  |
| 110105 | `deposito_berjangka` | Deposito Berjangka (Jatuh Tempo 3 Bulan atau Kurang) | Time Deposits (Maturity of 3 Months or Less) |  |  |
| 1102 | `piutang_usaha` | Piutang Usaha | Trade Receivables |  |  |
| 110201 | `piutang_usaha_pihak_ketiga` | Piutang Usaha - Pihak Ketiga | Trade Receivables - Third Parties |  |  |
| 110202 | `piutang_usaha_pihak_berelasi` | Piutang Usaha - Pihak Berelasi | Trade Receivables - Related Parties |  |  |
| 110209 | `cadangan_kerugian_piutang` | Cadangan Kerugian Penurunan Nilai Piutang | Allowance for Impairment Losses on Receivables |  (contra) |  |
| 1103 | `piutang_lain_lain` | Piutang Lain-lain | Other Receivables |  |  |
| 1104 | `persediaan` | Persediaan | Inventories |  |  |
| 110401 | `persediaan_barang_dagangan` | Persediaan Barang Dagangan | Merchandise Inventory |  | dagang |
| 110402 | `persediaan_dalam_perjalanan` | Persediaan dalam Perjalanan | Inventory in Transit |  | dagang/manufaktur |
| 110403 | `persediaan_bahan_habis_pakai` | Persediaan Bahan Habis Pakai | Consumable Supplies |  | jasa |
| 110404 | `persediaan_bahan_baku` | Persediaan Bahan Baku | Raw Materials |  | manufaktur |
| 110405 | `persediaan_bahan_penolong` | Persediaan Bahan Penolong | Indirect Materials |  | manufaktur |
| 110406 | `persediaan_barang_dalam_proses` | Persediaan Barang dalam Proses | Work in Process |  | manufaktur |
| 110407 | `persediaan_barang_jadi` | Persediaan Barang Jadi | Finished Goods |  | manufaktur |
| 110409 | `cadangan_penurunan_nilai_persediaan` | Cadangan Penurunan Nilai Persediaan | Allowance for Inventory Write-down |  (contra) | dagang/manufaktur |
| 1105 | `uang_muka_pembelian` | Uang Muka Pembelian | Advances to Suppliers |  |  |
| 1106 | `beban_dibayar_di_muka` | Beban Dibayar di Muka | Prepaid Expenses |  |  |
| 110601 | `sewa_dibayar_di_muka` | Sewa Dibayar di Muka | Prepaid Rent |  |  |
| 110602 | `asuransi_dibayar_di_muka` | Asuransi Dibayar di Muka | Prepaid Insurance |  |  |
| 110609 | `beban_dibayar_di_muka_lainnya` | Beban Dibayar di Muka Lainnya | Other Prepaid Expenses |  |  |
| 1107 | `pajak_dibayar_di_muka` | Pajak Dibayar di Muka | Prepaid Taxes |  |  |
| 110701 | `ppn_masukan` | PPN Masukan | Input VAT |  |  |
| 110702 | `ppn_masukan_belum_dikreditkan` | PPN Masukan Belum Dapat Dikreditkan | Input VAT Not Yet Creditable |  |  |
| 110703 | `ppn_lebih_bayar` | PPN Lebih Bayar | VAT Overpayment |  |  |
| 110704 | `pph22_dibayar_di_muka` | PPh Pasal 22 Dibayar di Muka | Prepaid Income Tax Article 22 |  |  |
| 110705 | `pph23_dibayar_di_muka` | PPh Pasal 23 Dibayar di Muka | Prepaid Income Tax Article 23 |  |  |
| 110706 | `pph25_dibayar_di_muka` | PPh Pasal 25 Dibayar di Muka | Prepaid Income Tax Article 25 |  |  |
| 110707 | `pph24_dibayar_di_muka` | PPh Pasal 24 (Kredit Pajak Luar Negeri) | Income Tax Article 24 (Foreign Tax Credit) |  |  |
| 110708 | `pph_final_dibayar_di_muka` | PPh Final Pasal 4 Ayat (2) Dibayar di Muka | Prepaid Final Income Tax Article 4(2) |  |  |
| 110709 | `pph_lebih_bayar` | Klaim PPh Badan Lebih Bayar | Corporate Income Tax Overpaid (Refund Claim) |  |  |
| 1108 | `aset_kontrak` | Aset Kontrak | Contract Assets |  | sak_indonesia |
| 1109 | `akun_kliring` | Akun Kliring (Ayat Silang) | Clearing Account (Suspense) |  |  |
| 1201 | `aset_tetap` | Aset Tetap | Property, Plant and Equipment |  |  |
| 120101 | `tanah` | Tanah | Land |  |  |
| 120102 | `bangunan` | Bangunan | Buildings |  |  |
| 120103 | `kendaraan` | Kendaraan | Vehicles |  |  |
| 120104 | `peralatan_kantor` | Peralatan Kantor | Office Equipment |  |  |
| 120105 | `mesin_dan_peralatan` | Mesin dan Peralatan | Machinery and Equipment |  |  |
| 120106 | `aset_dalam_penyelesaian` | Aset dalam Penyelesaian | Construction in Progress |  |  |
| 1202 | `akumulasi_penyusutan_aset_tetap` | Akumulasi Penyusutan Aset Tetap | Accumulated Depreciation |  (contra) |  |
| 120202 | `akumulasi_penyusutan_bangunan` | Akumulasi Penyusutan Bangunan | Accumulated Depreciation - Buildings |  |  |
| 120203 | `akumulasi_penyusutan_kendaraan` | Akumulasi Penyusutan Kendaraan | Accumulated Depreciation - Vehicles |  |  |
| 120204 | `akumulasi_penyusutan_peralatan_kantor` | Akumulasi Penyusutan Peralatan Kantor | Accumulated Depreciation - Office Equipment |  |  |
| 120205 | `akumulasi_penyusutan_mesin` | Akumulasi Penyusutan Mesin dan Peralatan | Accumulated Depreciation - Machinery and Equipment |  |  |
| 1203 | `aset_hak_guna` | Aset Hak Guna | Right-of-use Assets |  | sak_indonesia |
| 1204 | `akumulasi_penyusutan_aset_hak_guna` | Akumulasi Penyusutan Aset Hak Guna | Accumulated Depreciation - Right-of-use Assets |  (contra) | sak_indonesia |
| 1205 | `aset_takberwujud` | Aset Takberwujud | Intangible Assets |  |  |
| 1206 | `akumulasi_amortisasi` | Akumulasi Amortisasi Aset Takberwujud | Accumulated Amortisation |  (contra) |  |
| 1207 | `properti_investasi` | Properti Investasi | Investment Property |  |  |
| 1208 | `investasi_entitas_asosiasi` | Investasi pada Entitas Asosiasi | Investments in Associates |  | sak_indonesia/sak_ep |
| 1209 | `aset_pajak_tangguhan` | Aset Pajak Tangguhan | Deferred Tax Assets |  | sak_indonesia/sak_ep |
| 1210 | `uang_jaminan` | Uang Jaminan | Security Deposits |  |  |
| 2101 | `utang_usaha` | Utang Usaha | Trade Payables |  |  |
| 210101 | `utang_usaha_pihak_ketiga` | Utang Usaha - Pihak Ketiga | Trade Payables - Third Parties |  |  |
| 210102 | `utang_usaha_pihak_berelasi` | Utang Usaha - Pihak Berelasi | Trade Payables - Related Parties |  |  |
| 2102 | `utang_lain_lain` | Utang Lain-lain | Other Payables |  |  |
| 2103 | `uang_muka_pelanggan` | Uang Muka Pelanggan | Customer Advances |  |  |
| 2104 | `beban_akrual` | Beban Akrual | Accrued Expenses |  |  |
| 2105 | `utang_pajak` | Utang Pajak | Taxes Payable |  |  |
| 210501 | `ppn_keluaran` | PPN Keluaran | Output VAT |  |  |
| 210502 | `ppn_kurang_bayar` | PPN Kurang Bayar | VAT Payable (Underpayment) |  |  |
| 210503 | `ppnbm_terutang` | PPnBM Terutang | Luxury-goods Sales Tax Payable |  |  |
| 210504 | `utang_pph21` | Utang PPh Pasal 21 | Income Tax Article 21 Payable |  |  |
| 210505 | `utang_pph23` | Utang PPh Pasal 23 | Income Tax Article 23 Payable |  |  |
| 210506 | `utang_pph26` | Utang PPh Pasal 26 | Income Tax Article 26 Payable |  |  |
| 210507 | `utang_pph4_2` | Utang PPh Pasal 4 Ayat (2) | Income Tax Article 4(2) Payable |  |  |
| 210508 | `utang_pph15` | Utang PPh Pasal 15 | Income Tax Article 15 Payable |  |  |
| 210509 | `utang_pph22` | Utang PPh Pasal 22 | Income Tax Article 22 Payable |  |  |
| 210510 | `utang_pph25` | Utang PPh Pasal 25 | Income Tax Article 25 Payable |  |  |
| 210511 | `utang_pph29` | Utang PPh Pasal 29 | Income Tax Article 29 Payable |  |  |
| 210512 | `ppn_dipungut_pemungut` | PPN Dipungut oleh Pemungut | VAT Collected by Withholding Collector |  |  |
| 210599 | `utang_pajak_lainnya` | Utang Pajak Lainnya | Other Taxes Payable |  |  |
| 2106 | `utang_gaji` | Utang Gaji dan Tunjangan | Salaries and Benefits Payable |  |  |
| 2107 | `utang_bpjs` | Utang BPJS Kesehatan dan Ketenagakerjaan | BPJS Contributions Payable |  |  |
| 2108 | `utang_bank_jangka_pendek` | Utang Bank Jangka Pendek | Short-term Bank Loans |  |  |
| 2109 | `liabilitas_sewa_jangka_pendek` | Liabilitas Sewa - Jangka Pendek | Lease Liabilities - Current |  | sak_indonesia |
| 2110 | `utang_dividen` | Utang Dividen | Dividends Payable |  | pt |
| 2201 | `utang_bank_jangka_panjang` | Utang Bank Jangka Panjang | Long-term Bank Loans |  |  |
| 2202 | `liabilitas_sewa_jangka_panjang` | Liabilitas Sewa - Jangka Panjang | Lease Liabilities - Non-current |  | sak_indonesia |
| 2203 | `liabilitas_imbalan_kerja` | Liabilitas Imbalan Kerja | Employee Benefit Liabilities |  |  |
| 2204 | `liabilitas_pajak_tangguhan` | Liabilitas Pajak Tangguhan | Deferred Tax Liabilities |  | sak_indonesia/sak_ep |
| 3101 | `modal_saham` | Modal Saham (Modal Ditempatkan dan Disetor) | Share Capital (Issued and Paid-up) |  | pt |
| 3102 | `tambahan_modal_disetor` | Tambahan Modal Disetor | Additional Paid-in Capital |  | pt |
| 3103 | `saldo_laba_dicadangkan` | Saldo Laba - Dicadangkan | Retained Earnings - Appropriated |  | pt |
| 3104 | `saldo_laba_belum_dicadangkan` | Saldo Laba - Belum Dicadangkan | Retained Earnings - Unappropriated |  | pt |
| 3107 | `dividen` | Dividen | Dividends | (contra) | pt |
| 3101 | `modal_sekutu_komplementer` | Modal Sekutu Komplementer | General Partners' Capital |  | cv |
| 3102 | `modal_sekutu_komanditer` | Modal Sekutu Komanditer | Limited Partners' Capital |  | cv |
| 3107 | `prive_sekutu` | Prive Sekutu | Partners' Drawings | (contra) | cv |
| 3101 | `modal_pemilik` | Modal Pemilik | Owner's Capital |  | ud |
| 3107 | `prive` | Prive | Owner's Drawings | (contra) | ud |
| 3104 | `saldo_laba` | Saldo Laba | Retained Earnings |  | cv/ud |
| 3101 | `simpanan_pokok` | Simpanan Pokok | Members' Principal Savings |  | koperasi |
| 3102 | `simpanan_wajib` | Simpanan Wajib | Members' Mandatory Savings |  | koperasi |
| 3103 | `dana_cadangan` | Dana Cadangan | Reserve Fund |  | koperasi |
| 3104 | `shu_belum_dibagi` | Sisa Hasil Usaha Belum Dibagi | Undistributed Net Surplus (SHU) |  | koperasi |
| 3105 | `hibah` | Hibah | Grants |  | koperasi |
| 3106 | `penghasilan_komprehensif_lain` | Penghasilan Komprehensif Lain | Other Comprehensive Income |  | sak_indonesia/sak_ep |
| 310601 | `surplus_revaluasi` | Surplus Revaluasi Aset Tetap | Revaluation Surplus |  |  |
| 310602 | `pengukuran_kembali_imbalan_pasti` | Pengukuran Kembali Program Imbalan Pasti | Remeasurement of Defined Benefit Plans |  |  |
| 310603 | `selisih_kurs_penjabaran` | Selisih Kurs Penjabaran Laporan Keuangan | Foreign Currency Translation Differences |  |  |
| 3108 | `ekuitas_saldo_awal` | Ekuitas Saldo Awal | Opening Balance Equity |  |  |
| 3199 | `ikhtisar_laba_rugi` | Ikhtisar Laba Rugi | Income Summary |  |  |
| 4101 | `pendapatan_penjualan_barang` | Pendapatan Penjualan Barang | Sales of Goods |  | dagang/manufaktur |
| 4102 | `pendapatan_jasa` | Pendapatan Jasa | Service Revenue |  |  |
| 4103 | `retur_penjualan` | Retur Penjualan | Sales Returns |  (contra) | dagang/manufaktur |
| 4104 | `potongan_penjualan` | Potongan Penjualan | Sales Discounts |  (contra) |  |
| 5101 | `beban_pokok_penjualan` | Beban Pokok Penjualan | Cost of Goods Sold |  | dagang/manufaktur |
| 5102 | `beban_pokok_pendapatan_jasa` | Beban Pokok Pendapatan Jasa | Cost of Services |  |  |
| 5103 | `penyesuaian_persediaan` | Penyesuaian dan Penurunan Nilai Persediaan | Inventory Adjustments and Write-downs |  |  |
| 5110 | `biaya_produksi` | Biaya Produksi | Production Costs |  | manufaktur |
| 511001 | `pemakaian_bahan_baku` | Pemakaian Bahan Baku | Raw Materials Used |  |  |
| 511002 | `tenaga_kerja_langsung` | Tenaga Kerja Langsung | Direct Labour |  |  |
| 511003 | `overhead_pabrik` | Overhead Pabrik | Factory Overhead |  |  |
| 6101 | `beban_iklan_dan_promosi` | Beban Iklan dan Promosi | Advertising and Promotion Expense |  |  |
| 6102 | `beban_komisi_penjualan` | Beban Komisi Penjualan | Sales Commission Expense |  |  |
| 6103 | `beban_pengiriman` | Beban Pengiriman dan Pengangkutan | Delivery and Freight Expense |  |  |
| 6201 | `beban_gaji` | Beban Gaji, Upah, dan Tunjangan | Salaries, Wages and Allowances |  |  |
| 6202 | `beban_pph21_ditanggung` | Beban PPh Pasal 21 Ditanggung Perusahaan | Employee Income Tax Borne by the Company |  |  |
| 6203 | `beban_imbalan_kerja` | Beban Imbalan Kerja | Employee Benefits Expense |  |  |
| 6204 | `beban_sewa` | Beban Sewa | Rent Expense |  |  |
| 6205 | `beban_listrik_air_telepon` | Beban Listrik, Air, dan Telepon | Electricity, Water and Telephone |  |  |
| 6206 | `beban_penyusutan` | Beban Penyusutan Aset Tetap | Depreciation Expense |  |  |
| 6207 | `beban_amortisasi` | Beban Amortisasi | Amortisation Expense |  |  |
| 6208 | `beban_kerugian_penurunan_nilai_piutang` | Beban Kerugian Penurunan Nilai Piutang | Impairment Losses on Receivables |  |  |
| 6209 | `beban_jamuan` | Beban Jamuan dan Representasi | Entertainment and Representation |  |  |
| 6210 | `beban_sumbangan` | Beban Sumbangan | Donations |  |  |
| 6211 | `beban_natura` | Beban Natura dan Kenikmatan | Benefits in Kind |  |  |
| 6212 | `beban_pajak_dan_retribusi` | Beban Pajak dan Retribusi | Taxes and Levies |  |  |
| 6213 | `beban_denda_pajak` | Beban Denda dan Sanksi Pajak | Tax Penalties |  |  |
| 6214 | `beban_perlengkapan` | Beban Perlengkapan Kantor | Office Supplies Expense |  |  |
| 6215 | `beban_transportasi` | Beban Transportasi dan Perjalanan Dinas | Transport and Travel Expense |  |  |
| 6216 | `beban_jasa_profesional` | Beban Jasa Profesional | Professional Fees |  |  |
| 6299 | `beban_umum_lainnya` | Beban Umum dan Administrasi Lainnya | Other General and Administrative Expenses |  |  |
| 7101 | `pendapatan_bunga` | Pendapatan Bunga Jasa Giro dan Deposito | Interest Income on Current Accounts and Deposits |  |  |
| 7102 | `laba_selisih_kurs` | Laba Selisih Kurs | Foreign Exchange Gain |  |  |
| 7103 | `laba_pelepasan_aset_tetap` | Laba Pelepasan Aset Tetap | Gain on Disposal of Fixed Assets |  |  |
| 7104 | `pendapatan_sewa` | Pendapatan Sewa | Rental Income |  |  |
| 7105 | `pendapatan_lain_lain` | Pendapatan Lain-lain | Other Income |  |  |
| 7110 | `laba_rugi_selisih_kurs_direalisasi` | Laba (Rugi) Selisih Kurs Direalisasi | Realised Foreign Exchange Gain (Loss) |  |  |
| 7111 | `laba_rugi_selisih_kurs_belum_direalisasi` | Laba (Rugi) Selisih Kurs Belum Direalisasi | Unrealised Foreign Exchange Gain (Loss) |  |  |
| 8101 | `beban_bunga` | Beban Bunga | Interest Expense |  |  |
| 8102 | `rugi_selisih_kurs` | Rugi Selisih Kurs | Foreign Exchange Loss |  |  |
| 8103 | `beban_administrasi_bank` | Beban Administrasi Bank | Bank Charges |  |  |
| 8104 | `rugi_pelepasan_aset_tetap` | Rugi Pelepasan Aset Tetap | Loss on Disposal of Fixed Assets |  |  |
| 8105 | `beban_pph_final` | Beban Pajak Penghasilan Final | Final Income Tax Expense |  |  |
| 8106 | `selisih_pembulatan` | Selisih Pembulatan | Rounding Differences |  |  |
| 8199 | `beban_lain_lain` | Beban Lain-lain | Other Expenses |  |  |
| 9101 | `beban_pajak_kini` | Beban Pajak Kini | Current Tax Expense |  |  |
| 9102 | `beban_pajak_tangguhan` | Beban (Manfaat) Pajak Tangguhan | Deferred Tax Expense (Benefit) |  | sak_indonesia/sak_ep |

## 4.x to 5.0 mapping

`database/seeders/data/coa/legacy-4x-map.csv` maps the 4.x seed (`AccountSeeder`) to the 5.0 classification:

| 4.x code | 4.x name (id) | Classified like template | Roles |
|---|---|---|---|
| 1000 | Kas | 110101 | kas |
| 1001 | Kas / Bank | 110101 |  |
| 1002 | Transfer Bank | 110103 |  |
| 1003 | Kas Kecil | 110102 | kas_kecil |
| 1010 | Bank BCA | 110103 | bank |
| 1011 | Bank Mandiri | 110103 |  |
| 1012 | Bank BNI | 110103 |  |
| 1020 | Dompet Digital | 110103 |  |
| 1031 | Piutang Karyawan | 1103 | piutang_lain_lain |
| 1101 | Piutang Usaha | 110201 | piutang_usaha |
| 1041 | Persediaan Konsinyasi | 110401 |  |
| 1201 | Persediaan | 110401 | persediaan |
| 1090 | Persediaan Dalam Perjalanan | 110402 | persediaan_dalam_perjalanan |
| 1050 | Uang Muka Pembelian | 1105 | uang_muka_pembelian |
| 1060 | Pajak Dibayar di Muka | 110704 |  |
| 1080 | Deposit | 1210 |  |
| 1301 | Beban Dibayar di Muka | 110609 | beban_dibayar_di_muka |
| 1200 | Tanah | 120101 |  |
| 1210 | Bangunan | 120102 |  |
| 1220 | Kendaraan | 120103 |  |
| 1230 | Peralatan Kantor | 120104 |  |
| 1240 | Mesin | 120105 |  |
| 1251 | Akumulasi Penyusutan Kendaraan | 120203 |  |
| 1252 | Akumulasi Penyusutan Peralatan | 120204 |  |
| 1501 | Aset Tetap | 120104 | aset_tetap |
| 1502 | Akumulasi Penyusutan | 120204 | akumulasi_penyusutan |
| 1601 | PPN Masukan | 110701 | ppn_masukan |
| 2000 | Utang Dagang | 210101 |  |
| 2001 | Utang Usaha | 210101 | utang_usaha |
| 2010 | Utang Pajak | 210599 |  |
| 2030 | Utang Operasional | 2102 | utang_lain_lain |
| 2040 | Utang Jangka Pendek | 2108 |  |
| 2050 | Uang Muka Penjualan | 2103 | uang_muka_pelanggan |
| 2060 | Titipan Pelanggan | 2102 |  |
| 2101 | Gaji Terutang | 2106 | utang_gaji |
| 2201 | Utang Pajak | 210599 | utang_pajak_lainnya |
| 2301 | PPN Keluaran | 210501 | ppn_keluaran |
| 2200 | Utang Bank | 2201 |  |
| 2210 | Utang Leasing | 2201 |  |
| 2220 | Utang Jangka Panjang | 2201 |  |
| 3000 | Modal Pemilik | 3101 | modal_disetor |
| 3001 | Ekuitas Saldo Awal | 3108 | ekuitas_saldo_awal |
| 3020 | Prive | 3107 | prive_dividen |
| 3030 | Saldo Laba Tahun Berjalan | 3104 |  |
| 3101 | Saldo Laba | 3104 | saldo_laba |
| 3201 | Cadangan Revaluasi | 310601 | surplus_revaluasi |
| 3301 | Ikhtisar Laba Rugi | 3199 | ikhtisar_laba_rugi |
| 4000 | Penjualan | 4101 |  |
| 4001 | Pendapatan Penjualan | 4101 | pendapatan_penjualan |
| 4010 | Penjualan Konsinyasi | 4101 |  |
| 4020 | Pendapatan Jasa | 4102 | pendapatan_jasa |
| 4030 | Pendapatan Lain-lain | 7105 | pendapatan_lain_lain |
| 4040 | Pendapatan Bunga | 7101 | pendapatan_bunga |
| 4101 | Pendapatan Lain | 7105 |  |
| 4201 | Keuntungan Persediaan | 7105 |  |
| 5601 | Diskon Penjualan | 4104 | potongan_penjualan |
| 5701 | Retur Penjualan | 4103 | retur_penjualan |
| 5000 | Beban Pokok Penjualan | 5101 |  |
| 5001 | Beban Pokok Penjualan | 5101 | beban_pokok_penjualan |
| 5101 | Beban Gaji | 6201 | beban_gaji |
| 5110 | Beban Listrik | 6205 |  |
| 5120 | Beban Air | 6205 |  |
| 5130 | Beban Internet | 6205 |  |
| 5140 | Beban Telepon | 6205 |  |
| 5150 | Beban Sewa | 6204 |  |
| 5160 | Beban Transportasi | 6215 |  |
| 5170 | Beban Konsumsi | 6299 |  |
| 5180 | Beban Perlengkapan | 6214 |  |
| 5190 | Beban Administrasi Bank | 8103 | beban_administrasi_bank |
| 5201 | Beban Operasional | 6299 | beban_operasional |
| 5210 | Beban Pajak | 6212 |  |
| 5220 | Beban Pemasaran | 6101 |  |
| 5230 | Beban Operasional Lainnya | 6299 |  |
| 5401 | Beban Penyusutan | 6206 | beban_penyusutan |
| 5300 | Beban Bunga | 8101 | beban_bunga |
| 5301 | Kerugian Persediaan | 5103 | penyesuaian_persediaan |
| 5310 | Kerugian Selisih Kurs | 8102 | rugi_selisih_kurs |
| 5320 | Kerugian Lain-lain | 8199 |  |
| 5501 | Beban Piutang Tak Tertagih | 6208 | beban_kerugian_piutang |
