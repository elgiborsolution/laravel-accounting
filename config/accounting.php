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
    | Year-end Closing
    |--------------------------------------------------------------------------
    |
    | Code of the equity account that receives the year's profit or loss when
    | a fiscal year is closed. Must exist, be of type EQUITY, active and postable.
    |
    */
    'closing' => [
        'retained_earnings_account' => env('ACCOUNTING_RETAINED_EARNINGS_ACCOUNT', '3101'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Cash Flow (indirect method)
    |--------------------------------------------------------------------------
    |
    | Classification by account category code (an account matches when its
    | category or any ancestor category is listed) or by account code.
    | - cash_categories: cash and cash equivalents.
    | - current_asset_categories / current_liability_categories: working
    |   capital, shown as operating adjustments.
    | - noncash_adjustment_accounts: non-cash items added back in operating
    |   (e.g. accumulated depreciation), although they sit in a non-current category.
    | Other assets are investing; other liabilities and equity are financing.
    |
    */
    'cash_flow' => [
        'cash_categories' => ['CASH_CASH_EQUIVALENT'],
        'current_asset_categories' => ['CURRENT_ASSET'],
        'current_liability_categories' => ['CURRENT_LIABILITY'],
        'noncash_adjustment_accounts' => ['1251', '1252'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Route Settings
    |--------------------------------------------------------------------------
    |
    | Configurations related to package routes.
    |
    */
    'route' => [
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
        ],
        'periods' => [
            'close_year' => 'Accounting.Periods.CloseYear',
            'reopen_year' => 'Accounting.Periods.ReopenYear',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Tenancy
    |--------------------------------------------------------------------------
    |
    | When a request names a tenant ({tenantId} route segment or X-Tenant
    | header) the authenticated user must pass this Gate for that tenant:
    |   Gate::define('accounting-tenant-access', fn ($user, $tenant) => ...);
    | Without the gate such requests are denied (fail closed) unless
    | require_gate is false.
    |
    */
    'tenancy' => [
        'gate' => 'accounting-tenant-access',
        'require_gate' => env('ACCOUNTING_TENANCY_REQUIRE_GATE', true),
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
];
