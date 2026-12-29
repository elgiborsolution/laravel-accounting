<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Accounting Tables Prefix
    |--------------------------------------------------------------------------
    |
    | This value will be used as a prefix for all accounting tables.
    |
    */
    'table_prefix' => 'acc_',

    /*
    |--------------------------------------------------------------------------
    | Default Master Language
    |--------------------------------------------------------------------------
    |
    | Controls which localized master data seed set is used by the package.
    | Supported values: id, en
    |
    */
    'default_language' => env('ACCOUNTING_DEFAULT_LANGUAGE', 'id'),

    /*
    |--------------------------------------------------------------------------
    | Max Per Page
    |--------------------------------------------------------------------------
    |
    | Upper bound for the `per_page` query parameter on list endpoints.
    |
    */
    'max_per_page' => (int) env('ACCOUNTING_MAX_PER_PAGE', 100),

    /*
    |--------------------------------------------------------------------------
    | Master Data Connection
    |--------------------------------------------------------------------------
    |
    | When enabled, master data tables will use the configured shared
    | connection instead of the application's current default connection.
    |
    */
    'master_data' => [
        'use_shared_database' => env('ACCOUNTING_USE_SHARED_DATABASE', false),
        'connection' => env('ACCOUNTING_MASTER_CONNECTION'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Journal Settings
    |--------------------------------------------------------------------------
    |
    | Configurations related to journal entries.
    |
    */
    'journal' => [
        'auto_post' => true,
        'number_format' => 'JV/{YEAR}/{MONTH}/{SEQ}',
    ],

    /*
    |--------------------------------------------------------------------------
    | Fiscal Settings
    |--------------------------------------------------------------------------
    |
    | Configurations related to fiscal periods.
    |
    */
    'fiscal' => [
        'start_month' => 1, // January
    ],

    /*
    |--------------------------------------------------------------------------
    | Chart of Accounts template (5.0)
    |--------------------------------------------------------------------------
    |
    | Default template for AccountingSeeder / accounting:coa:seed (docs/coa.md):
    | - industry: dagang | jasa | manufaktur
    | - entity: pt | cv | ud | koperasi (the equity section differs)
    | - tier: sak_indonesia | sak_ep | sak_emkm (reporting framework; also picks the statement set)
    |
    */
    'coa' => [
        'industry' => env('ACCOUNTING_COA_INDUSTRY', 'dagang'),
        'entity' => env('ACCOUNTING_COA_ENTITY', 'pt'),
        'tier' => env('ACCOUNTING_COA_TIER', 'sak_ep'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Account roles (Pemetaan Akun)
    |--------------------------------------------------------------------------
    |
    | App-defined roles on top of the package roles, e.g.
    | 'extra' => ['piutang_karyawan' => ['type' => 'asset', 'required' => false, 'label' => 'Piutang Karyawan']].
    | type = statement element of the mapped account: asset|liability|equity|revenue|expense.
    |
    */
    'roles' => [
        'extra' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Year-end Closing
    |--------------------------------------------------------------------------
    |
    | The year's profit or loss closes into the account mapped to the `saldo_laba` role. Only a pure 4.x chart
    | (no template accounts) falls back to retained_earnings_account (an account code; null = the 4.x seed's
    | 3101). On a 5.0 chart an unmapped saldo_laba role is an error, never a code fallback (3101 is share
    | capital there). The account must be active, postable equity. use_income_summary: close revenue/expense through the `ikhtisar_laba_rugi`
    | role (Ikhtisar Laba Rugi) inside the same closing journal.
    |
    */
    'closing' => [
        'retained_earnings_account' => env('ACCOUNTING_RETAINED_EARNINGS_ACCOUNT'),
        'use_income_summary' => env('ACCOUNTING_CLOSING_USE_INCOME_SUMMARY', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Tax (5.0 G3, docs/tax.md)
    |--------------------------------------------------------------------------
    |
    | rounding: whole-rupiah rounding of DPP / PPN / PPnBM / PPh (PER-11/PJ/2025 Ps. 129): half_up (default,
    | >= 0,50 up), half_down (0,50 down), down, up. ppn_umum_kode_transaksi: kode transaksi for PPN_UMUM (11/12)
    | sales, '04' (default, DPP Nilai Lain) or '01'; confirm with your tax adviser (compliance §9 item 6).
    |
    */
    'tax' => [
        'rounding' => env('ACCOUNTING_TAX_ROUNDING', 'half_up'),
        'ppn_umum_kode_transaksi' => env('ACCOUNTING_TAX_PPN_KODE', '04'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Statements
    |--------------------------------------------------------------------------
    |
    | max_per_page caps Buku Besar / Jurnal Umum pages. Cash-flow classification comes from each account's
    | cash_flow_activity / cash_flow_tag (the 4.x `cash_flow` category lists were removed in 5.0).
    |
    */
    'statements' => [
        'max_per_page' => (int) env('ACCOUNTING_STATEMENTS_MAX_PER_PAGE', 500),
    ],

    /*
    |--------------------------------------------------------------------------
    | Routes
    |--------------------------------------------------------------------------
    |
    | Every route is registered twice: under the prefix and under
    | "{prefix}/{tenantId}/". The `accounting.api.exceptions` middleware is
    | always appended (legacy error bodies when the envelope is off).
    |
    */
    'routes' => [
        // Set to false to register your own routes (e.g. with custom guards).
        'enabled' => env('ACCOUNTING_ROUTES_ENABLED', true),
        'prefix' => 'api/accounting',
        // Secure by default. Relax only if the app guards the prefix itself.
        'middleware' => ['api', 'auth:api'],
        // Apply a `can:<permission>` middleware to every route (see "permissions").
        'authorize' => env('ACCOUNTING_ROUTES_AUTHORIZE', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Permissions (Module.Resource.Action)
    |--------------------------------------------------------------------------
    |
    | Ability checked for each route. Rename to match your app's permissions.
    |
    */
    'permissions' => [
        'categories' => [
            'view' => 'Accounting.Categories.View',
            'create' => 'Accounting.Categories.Create',
            'edit' => 'Accounting.Categories.Edit',
            'delete' => 'Accounting.Categories.Delete',
        ],
        'accounts' => [
            'view' => 'Accounting.Accounts.View',
            'create' => 'Accounting.Accounts.Create',
            'edit' => 'Accounting.Accounts.Edit',
            'delete' => 'Accounting.Accounts.Delete',
        ],
        'services' => [
            'view' => 'Accounting.Services.View',
            'create' => 'Accounting.Services.Create',
            'edit' => 'Accounting.Services.Edit',
            'delete' => 'Accounting.Services.Delete',
        ],
        'journals' => [
            'view' => 'Accounting.Journals.View',
            'create' => 'Accounting.Journals.Create',
            'reverse' => 'Accounting.Journals.Reverse',
        ],
        'reports' => [
            'view' => 'Accounting.Reports.View',
            'export' => 'Accounting.Reports.Export',
        ],
        'roles' => [
            'view' => 'Accounting.Roles.View',
            'edit' => 'Accounting.Roles.Edit',
        ],
        'periods' => [
            'close_year' => 'Accounting.Periods.CloseYear',
            'reopen_year' => 'Accounting.Periods.ReopenYear',
        ],
        'tax_codes' => [
            'view' => 'Accounting.TaxCodes.View',
            'create' => 'Accounting.TaxCodes.Create',
            'edit' => 'Accounting.TaxCodes.Edit',
        ],
        'tax_reports' => [
            'view' => 'Accounting.TaxReports.View',
            'export' => 'Accounting.TaxReports.Export',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Money
    |--------------------------------------------------------------------------
    |
    | Decimal places used for bcmath money math. Must match the decimal(18,2)
    | amount columns unless you changed them.
    |
    */
    'money' => [
        'scale' => 2,
    ],

    /*
    |--------------------------------------------------------------------------
    | Tenancy
    |--------------------------------------------------------------------------
    |
    | Configured once for every Elgibor package in config/elgibor.php
    | (elgibor-solution/laravel-support). A request naming a tenant
    | ({tenantId} route segment or X-Tenant header) must pass the
    | `elgibor.tenant-access` Gate (receives the tenant key string), or the
    | user's ELGIBOR_TENANT_USER_ATTRIBUTE must equal it; else 403.
    |
    */

    // Names of removed env vars that are still set (names only, never values; see UPGRADE.md).
    'removed_env' => ElgiborSolution\Support\Config\LegacyConfig::env(['ACCOUNTING_TENANCY_REQUIRE_GATE']),
];
