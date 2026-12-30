<?php

// Display labels for the account attribute values (codes stay English).
return [
    'account_type' => [
        'asset' => 'Asset',
        'liability' => 'Liability',
        'equity' => 'Equity',
        'revenue' => 'Revenue',
        'other_income' => 'Other Income',
        'cost_of_revenue' => 'Cost of Revenue',
        'operating_expense' => 'Operating Expense',
        'other_expense' => 'Other Expense',
        'income_tax' => 'Income Tax Expense',
    ],
    'normal_balance' => ['debit' => 'Debit', 'credit' => 'Credit'],
    'current_class' => ['lancar' => 'Current', 'tidak_lancar' => 'Non-current'],
    'cash_flow_activity' => ['operating' => 'Operating Activities', 'investing' => 'Investing Activities', 'financing' => 'Financing Activities'],
    'expense_function' => [
        'cost_of_sales' => 'Cost of Sales',
        'selling' => 'Selling Expenses',
        'general_admin' => 'General and Administrative Expenses',
        'other' => 'Other Expenses',
        'finance' => 'Finance Costs',
        'income_tax' => 'Income Tax Expense',
    ],
    'expense_nature' => [
        'changes_in_inventories' => 'Changes in Inventories',
        'raw_materials' => 'Raw Materials Used',
        'employee_benefits' => 'Employee Benefits Expense',
        'depreciation' => 'Depreciation',
        'amortisation' => 'Amortisation',
        'impairment' => 'Impairment',
        'rent' => 'Rent',
        'utilities' => 'Utilities',
        'marketing' => 'Marketing',
        'professional_fees' => 'Professional Fees',
        'taxes_levies' => 'Taxes and Levies',
        'finance_costs' => 'Finance Costs',
        'income_tax' => 'Income Tax',
        'other' => 'Other',
    ],
    'fiscal_treatment' => [
        'taxable' => 'Taxable (Ordinary Income)',
        'final_income' => 'Final-taxed Income (Negative Correction)',
        'non_taxable_income' => 'Non-taxable Income (Negative Correction)',
        'deductible' => 'Deductible',
        'non_deductible' => 'Non-deductible (Positive Correction)',
        'timing' => 'Temporary Difference',
        'partial' => 'Partly Deductible',
    ],
    'psak118_category' => [
        'operating' => 'Operating',
        'investing' => 'Investing',
        'financing' => 'Financing',
        'income_tax' => 'Income Taxes',
        'discontinued' => 'Discontinued Operations',
    ],
    'sak_tier' => ['sak_indonesia' => 'SAK Indonesia', 'sak_ep' => 'SAK for Private Entities', 'sak_emkm' => 'SAK for Micro, Small and Medium Entities'],
    'industry' => ['dagang' => 'Trading', 'jasa' => 'Services', 'manufaktur' => 'Manufacturing'],
    'entity' => ['pt' => 'Limited Liability Company (PT)', 'cv' => 'Limited Partnership (CV)', 'ud' => 'Sole Proprietorship (UD)', 'koperasi' => 'Cooperative'],

    // Ledger core (G1)
    'journal_status' => [
        'draft' => 'Draft',
        'posted' => 'Posted',
        'reversed' => 'Reversed',
    ],
    'period_status' => [
        'open' => 'Open',
        'soft_closed' => 'Soft-closed',
        'closed' => 'Closed',
    ],
    'reversal_date' => [
        'original' => 'Original journal date',
        'today' => 'Today',
        'next_open_period' => 'First day of the next open period',
    ],
];
