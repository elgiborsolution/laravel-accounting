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
    | Language of messages and labels
    |--------------------------------------------------------------------------
    |
    | Locale of the package's own messages and enum labels (lang/id, lang/en).
    | Indonesian by default; null follows the app locale (id or en, else id).
    |
    */
    'locale' => env('ACCOUNTING_LOCALE', 'id'),

    /*
    |--------------------------------------------------------------------------
    | Tenancy mode
    |--------------------------------------------------------------------------
    |
    | - connection (default): one database (connection) per tenant, as in 4.x;
    |   tenant_id stays '' on every row.
    | - column: one shared database; every row carries tenant_id (the key from
    |   laravel-support's TenantResolver::current()), every query is scoped to it
    |   and every unique key is per tenant. No tenant resolved = refused
    |   (TenantRequiredException), never "all tenants". Jobs and commands name the
    |   tenant with TenantResolver::runAs() / --tenant.
    |
    */
    'tenancy' => [
        'mode' => env('ACCOUNTING_TENANCY_MODE', 'connection'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Migrations
    |--------------------------------------------------------------------------
    |
    | autoload: register the package migrations on the default migrate path
    | (default true). Database per tenant (stancl/tenancy): set false so the
    | central `php artisan migrate` does not list them, and run them per tenant
    | (accounting:install, or tenants:migrate --path=vendor/elgibor-solution/
    | laravel-accounting/database/migrations/accounting), or publish them into
    | the tenant migrations folder (vendor:publish --tag=accounting-migrations).
    |
    */
    'migrations' => [
        'autoload' => (bool) env('ACCOUNTING_MIGRATIONS_AUTOLOAD', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Dimensions and currency
    |--------------------------------------------------------------------------
    |
    | Optional analysis dimensions stored on journals: header entity_id (legal
    | entity / PT) and branch_id; line project_id, cost_center_id and
    | counterparty_type + counterparty_id; line currency_code, exchange_rate and
    | foreign amounts. Set a dimension to false to ignore it on input. Labels come
    | from lang/{id,en}/dimensions.php (publish the lang files to rename them).
    |
    */
    'dimensions' => [
        'entity' => true,
        'branch' => true,
        'project' => true,
        'cost_center' => true,
        'counterparty' => true,
        'currency' => true,
    ],

    'currency' => [
        // ISO 4217 code of the ledger (book) currency. Debit/credit are always in this currency.
        'base' => env('ACCOUNTING_BASE_CURRENCY', 'IDR'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Daily balances
    |--------------------------------------------------------------------------
    |
    | acc_daily_balances holds posted debit/credit per account x date x the
    | dimensions below, maintained when a journal is posted, so balances and
    | reports never rescan journal lines. Allowed: entity, branch, project,
    | cost_center. After changing this list run `php artisan accounting:rebuild-balances`.
    | A report filtered by a dimension that is not listed reads journal lines.
    |
    */
    'daily_balances' => [
        'dimensions' => ['entity', 'branch'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Integrity
    |--------------------------------------------------------------------------
    |
    | database_guards: on MySQL and PostgreSQL the migrations add CHECK
    | constraints on journal line amounts and triggers that refuse UPDATE/DELETE
    | of posted journals and their lines (SQLite: model guards only). MySQL with
    | binary logging needs the TRIGGER privilege plus SUPER or
    | log_bin_trust_function_creators=1; set false only if you cannot grant it.
    |
    */
    'integrity' => [
        'database_guards' => env('ACCOUNTING_DATABASE_GUARDS', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Seeding
    |--------------------------------------------------------------------------
    |
    | Seeders only insert missing rows; existing accounts, names and mappings are
    | never overwritten. `php artisan accounting:seed --sync` sets sync to true
    | for that run and resets seeded rows to the package defaults.
    |
    */
    'seeding' => [
        'sync' => false,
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
    | Exports (5.1 G5d, docs/coretax.md, docs/exports.md)
    |--------------------------------------------------------------------------
    |
    | taxpayer: the reporting taxpayer (TIN of the Coretax XML, header of XLSX/PDF): name, npwp (16 digits),
    | nitku (22 digits; default npwp + 000000); per legal entity under entities.<entity_id> (then entity_id is
    | required). Multi-tenant: tenants.<tenant key> only. Read by the default Contracts\TaxExportDataProvider;
    | production apps should bind their own provider reading the company / entity master.
    | coretax.defaults.<form>: extra fields applied to every line of a form (keys in docs/coretax.md), e.g.
    | efaktur opt (A barang / B jasa) + unit (UM.xxxx); bppu / bp21 document (Jenis Dok. Referensi).
    | xlsx_max_rows / pdf_max_rows: refuse larger XLSX / PDF exports (422; CSV streams without a limit).
    |
    */
    'exports' => [
        'taxpayer' => [
            'name' => env('ACCOUNTING_TAXPAYER_NAME'),
            'npwp' => env('ACCOUNTING_TAXPAYER_NPWP'),
            'nitku' => env('ACCOUNTING_TAXPAYER_NITKU'),
            'entities' => [],
        ],
        // Multi-tenant apps (column tenancy or stancl): tenant key => same shape as taxpayer; the global taxpayer
        // above is then never used (fail closed). Better: bind your own TaxExportDataProvider.
        'tenants' => [],
        'coretax' => [
            'defaults' => [
                'efaktur' => [],
                'bppu' => ['document' => 'CommercialInvoice'],
                'bp21' => ['document' => 'CommercialInvoice'],
                'bpmp' => [],
            ],
        ],
        'xlsx_max_rows' => (int) env('ACCOUNTING_EXPORT_XLSX_MAX_ROWS', 20000),
        'pdf_max_rows' => (int) env('ACCOUNTING_EXPORT_PDF_MAX_ROWS', 3000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Opening balances and legacy ledger import (5.0 G4, docs/adoption.md)
    |--------------------------------------------------------------------------
    |
    | opening_balance.difference_role: account role that absorbs the difference of an unbalanced opening
    | balance (e.g. 'ekuitas_saldo_awal'); null (default) refuses unbalanced input.
    | legacy_sources: named database sources for `accounting:import-legacy <name>` (QueryLegacyJournalSource),
    | e.g. a Financia-shaped ledger:
    |   'financia' => [
    |       'connection' => 'legacy',
    |       'journals' => ['table' => 'es_journals', 'id' => 'id', 'date' => 'trx_date', 'description' => 'description',
    |                      'entity_id' => 'perusahaan_id', 'branch_id' => 'cabang_id', 'soft_delete' => 'deleted_at'],
    |       'lines' => ['table' => 'es_journal_details', 'journal_id' => 'journals_id', 'account_code' => 'gl_account_code',
    |                   'debit' => 'total_debit', 'credit' => 'total_kredit', 'description' => 'description',
    |                   'project_id' => 'project_id', 'soft_delete' => 'deleted_at'],
    |   ],
    |
    */
    'opening_balance' => [
        'difference_role' => env('ACCOUNTING_OPENING_BALANCE_DIFFERENCE_ROLE'),
    ],

    'legacy_sources' => [],

    /*
    |--------------------------------------------------------------------------
    | Fixed assets (5.1 G5a, docs/fixed-assets.md)
    |--------------------------------------------------------------------------
    |
    | commercial_convention: first month of commercial depreciation. full_month (default, the month of acquisition,
    | same as the fiscal rule of PMK 72/2023 Ps. 5), next_month, or mid_month (acquired on day 1-15: that month,
    | else the next). Fiscal depreciation always starts in the month of acquisition. No depreciation in the month
    | of disposal.
    |
    */
    'fixed_assets' => [
        'commercial_convention' => env('ACCOUNTING_FIXED_ASSETS_CONVENTION', 'full_month'),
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
    | Combined (cross-tenant) reports (5.2 G7a, docs/consolidated-reports.md)
    |--------------------------------------------------------------------------
    |
    | tenants: tenant keys the consolidated/* and summary/* routes may combine, or '*' = every tenant of the
    | TenantRunner; each must also pass TenantResolver::allows() (the elgibor.tenant-access Gate). Empty (default)
    | = none: the routes answer 403 (fail closed). Bind Contracts\ConsolidationScope for per-user rules.
    | tenant_keys: column tenancy, tenants of '*' (default: every tenant_id with a chart of accounts).
    | max_tenants: per request (422 above). cache_ttl: seconds a tenant's result is cached (tagged cache stores
    | only; flushed when that tenant posts or reverses a journal); null/0 = no caching.
    |
    */
    'consolidation' => [
        'tenants' => [],
        'tenant_keys' => [],
        'max_tenants' => (int) env('ACCOUNTING_CONSOLIDATION_MAX_TENANTS', 100),
        'cache_ttl' => env('ACCOUNTING_CONSOLIDATION_CACHE_TTL'),
    ],

    /*
    |--------------------------------------------------------------------------
    | AR/AP subledger (5.1 G5b, docs/subledger.md)
    |--------------------------------------------------------------------------
    |
    | roles: account roles whose posted lines become open items, role => receivable|payable (every account
    | mapped to the role, any scope). default_due_days: due date = journal date + N days until the app sets one
    | (Accounting::openItems()->describe()). aging_buckets: upper bounds in days overdue (default Belum Jatuh
    | Tempo, 1-30, 31-60, 61-90, > 90 hari). auto_allocate: settle an open item with opposite items of the same
    | account, counterparty and document_ref (journal reference_no) when it is posted.
    |
    */
    'subledger' => [
        'roles' => [
            'piutang_usaha' => 'receivable',
            'utang_usaha' => 'payable',
        ],
        'default_due_days' => 30,
        'aging_buckets' => [30, 60, 90],
        'auto_allocate' => true,
        // accounting:install backfills open items only up to this many pending journals; above it, run
        // accounting:open-items:backfill yourself (about 7 ms per journal).
        'install_backfill_limit' => 5000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Bank reconciliation (5.1 G5b, docs/bank-reconciliation.md)
    |--------------------------------------------------------------------------
    |
    | roles: account roles that make an account reconcilable (any account with cash_flow_tag = cash is too).
    | match_window_days: auto-match date window. adjustments: type => [role of the contra account, direction of
    | the statement line (in | out)], posted through roles. profiles: CSV import profiles; columns are header
    | names (case-insensitive) or 0-based indexes; decimal = comma (1.234.567,89) | dot (1,234,567.89);
    | amount = debit_credit (two columns) | signed (one column; a trailing CR/DB or K/D marker sets the sign).
    |
    */
    'bank_reconciliation' => [
        'roles' => ['bank', 'kas', 'kas_kecil'],
        'match_window_days' => 3,
        'adjustments' => [
            'bank_charge' => ['role' => 'beban_administrasi_bank', 'direction' => 'out'],
            'interest_income' => ['role' => 'pendapatan_bunga', 'direction' => 'in'],
            'interest_tax' => ['role' => 'beban_pph_final', 'direction' => 'out'],
        ],
        'profiles' => [
            'default' => [
                'delimiter' => ',',
                'skip_rows' => 0,
                'columns' => ['date' => 'tanggal', 'description' => 'keterangan', 'reference' => 'referensi', 'debit' => 'debit', 'credit' => 'kredit', 'balance' => 'saldo'],
                'date_format' => 'd/m/Y',
                'decimal' => 'comma',
                'amount' => 'debit_credit',
                // Bank statements: debit = money out of the account.
                'debit_is_outflow' => true,
            ],
            'signed' => [
                'delimiter' => ',',
                'skip_rows' => 0,
                'columns' => ['date' => 'date', 'description' => 'description', 'reference' => 'reference', 'amount' => 'amount', 'balance' => 'balance'],
                'date_format' => 'Y-m-d',
                'decimal' => 'dot',
                'amount' => 'signed',
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Foreign exchange (5.1, docs/fx.md)
    |--------------------------------------------------------------------------
    |
    | revaluation_source: rate source of the month-end revaluation (PSAK 221 closing rate): bi_kurs_transaksi
    | (default, BI kurs tengah), bi_jisdor, bank, manual. Tax lines always use kmk_pajak (kurs pajak).
    | max_rate_age_days: a date without a rate takes the nearest earlier rate of the same source, at most this many
    | days old (7 covers weekends and the weekly KMK rate); null = no limit.
    |
    */
    'fx' => [
        'revaluation_source' => env('ACCOUNTING_FX_REVALUATION_SOURCE', 'bi_kurs_transaksi'),
        'max_rate_age_days' => 7,
    ],

    /*
    |--------------------------------------------------------------------------
    | Closing runs (5.2, docs/closing-runs.md)
    |--------------------------------------------------------------------------
    |
    | Orchestrated month close across tenants (accounting:close-run, closing-runs API).
    | connection: where acc_closing_runs / acc_closing_run_items live; null = tenancy.database.central_connection
    | (stancl), else the default connection. Set it in connection tenancy without stancl's central_connection.
    | queue_connection / queue: where CloseTenantMonthJob is dispatched (null = defaults).
    | stale_after_minutes: a running item older than this counts as failed for retryFailed() (crashed worker).
    |
    */
    'closing_runs' => [
        'connection' => env('ACCOUNTING_CLOSING_RUNS_CONNECTION'),
        'queue_connection' => env('ACCOUNTING_CLOSING_RUNS_QUEUE_CONNECTION'),
        'queue' => env('ACCOUNTING_CLOSING_RUNS_QUEUE'),
        'stale_after_minutes' => 60,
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
            'edit' => 'Accounting.Journals.Edit',
            'delete' => 'Accounting.Journals.Delete',
            'post' => 'Accounting.Journals.Post',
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
            'view' => 'Accounting.Periods.View',
            'close' => 'Accounting.Periods.Close',
            'reopen' => 'Accounting.Periods.Reopen',
            // Not a route: lets a user post into a soft-closed month (adjusting entries).
            'post_soft_closed' => 'Accounting.Periods.PostSoftClosed',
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
        'audit_logs' => [
            'view' => 'Accounting.AuditLogs.View',
        ],
        'opening_balances' => [
            'create' => 'Accounting.OpeningBalances.Create',
        ],
        // 5.1 G5b subledger
        'receivables' => [
            'view' => 'Accounting.Receivables.View',
        ],
        'payables' => [
            'view' => 'Accounting.Payables.View',
        ],
        'open_items' => [
            'allocate' => 'Accounting.OpenItems.Allocate',
        ],
        'bank_reconciliations' => [
            'view' => 'Accounting.BankReconciliations.View',
            'create' => 'Accounting.BankReconciliations.Create',
            'match' => 'Accounting.BankReconciliations.Match',
            'close' => 'Accounting.BankReconciliations.Close',
            'reopen' => 'Accounting.BankReconciliations.Reopen', // 5.3
            'update' => 'Accounting.BankReconciliations.Update', // 5.4: statement lines and balances of open sessions
        ],
        // 5.1 fixed assets (categories use the same abilities)
        'fixed_assets' => [
            'view' => 'Accounting.FixedAssets.View',
            'create' => 'Accounting.FixedAssets.Create',
            'edit' => 'Accounting.FixedAssets.Edit',
            'delete' => 'Accounting.FixedAssets.Delete',
            'depreciate' => 'Accounting.FixedAssets.Depreciate',
            'dispose' => 'Accounting.FixedAssets.Dispose',
        ],
        // 5.1 budgets (Anggaran) and foreign exchange
        'budgets' => [
            'view' => 'Accounting.Budgets.View',
            'create' => 'Accounting.Budgets.Create',
            'edit' => 'Accounting.Budgets.Edit',
            'approve' => 'Accounting.Budgets.Approve',
            'delete' => 'Accounting.Budgets.Delete',
        ],
        'exchange_rates' => [
            'view' => 'Accounting.ExchangeRates.View',
            'create' => 'Accounting.ExchangeRates.Create',
            'edit' => 'Accounting.ExchangeRates.Edit',
            'delete' => 'Accounting.ExchangeRates.Delete',
        ],
        'fx' => [
            'revalue' => 'Accounting.Fx.Revalue',
        ],
        // 5.2 closing runs (central routes; cancel uses create)
        'closing_runs' => [
            'view' => 'Accounting.ClosingRuns.View',
            'create' => 'Accounting.ClosingRuns.Create',
            'retry' => 'Accounting.ClosingRuns.Retry',
        ],
        // 5.2 combined (cross-tenant) reports: consolidated/* and summary/*
        'consolidated_reports' => [
            'view' => 'Accounting.ConsolidatedReports.View',
            'export' => 'Accounting.ConsolidatedReports.Export',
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
