<?php

// Install, doctor, opening balances and legacy import (5.0 G4).
return [
    'csv' => [
        'unreadable' => 'File :file cannot be read.',
        'missing_columns' => 'File :file is missing required columns: :columns.',
        'semicolon' => 'File :file is separated by semicolons (;). Save it again as CSV with commas (,), or change the list separator in the regional settings.',
        'thousands' => 'Line :line: amount :value is invalid (thousands separator, minus sign or not a number). Write plain digits with a dot for decimals (e.g. 1500000 or 1500000.50).',
    ],

    'opening_balance' => [
        'date_invalid' => 'The cut-over date must be YYYY-MM-DD.',
        'account_missing' => 'Line :line: the account code is required.',
        'account_unknown' => 'Line :line: account :code not found.',
        'account_inactive' => 'Line :line: account :code is inactive.',
        'account_not_postable' => 'Line :line: account :code is a header account (not postable).',
        'amount_invalid' => 'Line :line: debit and credit must be plain numbers >= 0 without thousands separators, dot for decimals (e.g. 1500000 or 1500000.50).',
        'both_sides' => 'Line :line: fill either debit or credit, not both.',
        'empty' => 'There are no opening-balance lines with an amount.',
        'unbalanced' => 'The opening balance does not balance (difference :difference). Fix the file, or set accounting.opening_balance.difference_role (e.g. ekuitas_saldo_awal) to book the difference there.',
        'period_closed' => 'The cut-over date :date is in a closed period. Reopen it or pick another date.',
        'conflict' => 'An opening balance as of :date is already posted for this entity/branch (journal :journal) with different lines. Use --replace (HTTP: replace=true) to reverse it and post the new one.',
        'description' => 'Opening balance as of :date',
        'replace_reason' => 'Replaced by a new opening-balance import',
        'difference_line' => 'Opening balance difference',
        'result' => [
            'created' => 'Opening balance posted: journal :journal (debit :debit, credit :credit, :lines lines).',
            'replaced' => 'Previous opening balance reversed and the new one posted: journal :journal.',
            'unchanged' => 'The same opening balance is already posted (journal :journal); nothing changed.',
            'dry_run' => 'Dry run: :lines valid lines (debit :debit, credit :credit, difference :difference). Nothing was written.',
        ],
    ],

    'legacy' => [
        'source_name_required' => 'A CSV source needs --source-name=<stable id, max 40 chars> (not the file name: a renamed file must not import again).',
        'duplicate' => 'Legacy id :id was already imported from source :source.',
        'duplicates' => ':count legacy journals were already imported under another source name (not posted unless --force).',
        'csv_row_invalid' => 'Line :line: legacy_id and date (YYYY-MM-DD) are required.',
        'source_config' => 'Legacy source :source: configuration :key is required.',
        'source_unknown' => 'Unknown legacy source :source: pass a .csv file, a name from accounting.legacy_sources, or a class implementing LegacyJournalSource.',
        'map_required' => 'The --map=accounts.csv option is required (columns legacy_code, account_code).',
        'map_row_incomplete' => 'Line :line: legacy_code and account_code are required.',
        'map_duplicate' => 'Line :line: legacy code :code is mapped to more than one account.',
        'amount_invalid' => 'Invalid amount on legacy account :code.',
        'description' => 'Legacy journal import :id',
        'summary' => 'Source :source: :imported imported, :existing already imported (skipped), :unbalanced unbalanced, :unmapped with unmapped accounts, :failed failed.',
        'summary_dry_run' => 'Dry run of source :source: :imported would be imported, :existing already imported, :unbalanced unbalanced, :unmapped with unmapped accounts, :failed failed. Nothing was written.',
        'resume' => 'Last imported: :id (:date). Re-run the same command to continue; imported journals are skipped.',
        'verification_ok' => 'Per-period verification: every period matches the legacy ledger.',
        'verification_failed' => 'Per-period verification: :count periods differ from the legacy ledger (see the table).',
    ],

    'install' => [
        'template_created' => 'Template :template: created :created.',
        'tax_codes_created' => 'Tax codes: :count created.',
        'tax_services_created' => 'Tax services: created :created.',
        'choose_industry' => 'Industry',
        'choose_entity' => 'Legal entity type',
        'choose_tier' => 'Accounting standard (tier)',
        'choose_tenancy' => 'Tenancy mode',
        'env_hint' => 'Keep these choices in .env so they stay in effect:',
        'stancl' => 'Database per tenant (stancl/tenancy): run the accounting migrations in every tenant:',
        'tenants_migrate' => 'Database per tenant: running the accounting migrations in every tenant (tenants:migrate); the central database is skipped (use --central to migrate it too).',
        'run_tenants_migrate' => 'Run tenants:migrate now?',
        'tenants_migrate_failed' => 'tenants:migrate failed (exit code :code); install stopped.',
        'doctor_per_tenant' => 'Database per tenant: the doctor is skipped on the central database. Check every tenant:',
        'column_needs_tenant' => 'Column mode: seed data (chart of accounts, account roles, tax codes) is per tenant. Run for every tenant:',
        'legacy_coa' => 'A chart of accounts without template accounts was found; the template was not installed. A 4.x chart: see UPGRADE.md (accounting:coa:migrate). Your own chart: accounting:coa:import + accounting:roles:map (docs/adoption.md).',
        'permissions_synced' => 'Permissions synced with authentication:sync-permissions.',
        'permissions_manual' => 'laravel-authentication is not installed: define Gates for these abilities:',
        'next_steps' => 'Next steps / Langkah berikutnya:',
        'step_opening' => 'Import opening balances: php artisan accounting:opening-balance opening.csv --date=YYYY-MM-DD',
        'step_post' => 'Post through services/templates: Accounting::journal()->journalByMapping([...]) or POST api/accounting/journals/mapped',
        'step_doctor' => 'Health check: php artisan accounting:doctor',
        'step_docs' => 'Docs: README.md, docs/coa.md, docs/tax.md, docs/adoption.md',
    ],

    'doctor' => [
        'tenant_header' => 'Tenant :tenant:',
        'ok' => 'OK',
        'summary' => ':errors errors, :warnings warnings.',
        'schema' => [
            'title' => 'Accounting tables',
            'message' => 'Missing tables: :tables.',
            'hint' => 'Run php artisan migrate (database per tenant: tenants:migrate with the package migration path).',
        ],
        'tenancy' => [
            'title' => 'Tenancy mode vs schema',
            'mode_missing' => [
                'message' => 'The published config/accounting.php has no tenancy.mode (3.x/4.x tenancy block); connection mode is assumed.',
                'hint' => "Add 'mode' => env('ACCOUNTING_TENANCY_MODE', 'connection') to the tenancy block of config/accounting.php (see UPGRADE.md), or republish with accounting:install --force.",
            ],
            'connection_stamped' => [
                'message' => 'Connection mode, but some rows carry a tenant_id (data from column mode).',
                'hint' => 'Set ACCOUNTING_TENANCY_MODE=column, or clear tenant_id if the data belongs to this database.',
            ],
            'column_missing' => [
                'message' => 'Column mode, but tenant_id is missing on: :tables.',
                'hint' => 'Run php artisan migrate.',
            ],
            'no_tenant' => [
                'message' => 'Column mode without a tenant: per-tenant checks skipped.',
                'hint' => 'Run php artisan accounting:doctor --tenant=<id>.',
            ],
        ],
        'roles_required' => [
            'title' => 'Required account roles mapped',
            'message' => 'Required account roles not mapped: :roles.',
            'hint' => 'Map them with PUT api/accounting/account-roles/{role} or Accounting::roles()->assign(), in bulk from a CSV with accounting:roles:map, or run accounting:coa:seed.',
            'empty_chart' => [
                'message' => 'The chart of accounts is still empty (accounting:install --chart=none): required account roles are not mapped: :roles.',
                'hint' => 'Step 2: import your chart (php artisan accounting:coa:import chart.csv). Step 3: map the roles (php artisan accounting:roles:template --output=roles.csv, fill account_code, then php artisan accounting:roles:map roles.csv).',
            ],
        ],
        'mapped_accounts' => [
            'title' => 'Accounts in mappings',
            'message' => ':count mappings point at a missing, inactive, header or wrong-type account: :list.',
            'hint' => 'Activate the account or remap to an active detail account of the right type.',
        ],
        'services_unmapped' => [
            'title' => 'Services without mappings',
            'message' => 'Active services without mapping lines: :services.',
            'hint' => 'Add mappings (PUT api/accounting/services/{id}) or deactivate the service.',
        ],
        'saldo_laba' => [
            'title' => 'saldo_laba role',
            'message' => 'The saldo_laba (retained earnings) role must map to an active equity detail account (now: :account). Year-end closing will fail.',
            'hint' => 'PUT api/accounting/account-roles/saldo_laba with the right equity account.',
        ],
        'retained_earnings_fallback' => [
            'title' => 'Retained earnings account (4.x chart)',
            'message' => '4.x chart without a saldo_laba role: closing uses the configured fallback code :code.',
            'hint' => 'Map the saldo_laba role (accounting:coa:migrate) so closing does not depend on an account code.',
            'invalid' => [
                'message' => '4.x chart without a saldo_laba role, and the fallback account :code is missing or not an active equity detail account.',
                'hint' => 'Map the saldo_laba role, or set ACCOUNTING_RETAINED_EARNINGS_ACCOUNT to the right equity account.',
            ],
        ],
        'account_attributes' => [
            'title' => 'Account attributes (cash flow, fiscal)',
            'message' => 'Detail accounts missing attributes: :list.',
            'hint' => 'Fill account_type, cash_flow_tag and fiscal_treatment (PUT api/accounting/accounts/{id}); template accounts already have them.',
        ],
        'closed_year_profit_loss' => [
            'title' => 'Closed years leave no profit or loss',
            'message' => 'Revenue/expense balances remain at the end of closed fiscal year(s): :years. The statement of financial position will show unclosed prior-year earnings.',
            'hint' => 'Reopen the year (POST periods/{year}/reopen-year) and close it again; the 5.0 close posts one closing journal per entity (and branch).',
        ],
        'fiscal_periods' => [
            'title' => 'Consecutive fiscal periods',
            'message' => 'Months missing between fiscal periods: :months.',
            'hint' => 'Periods are created on posting; gaps usually come from imports or manual deletes. Create them with GET api/accounting/periods for that year.',
        ],
        'unbalanced_periods' => [
            'title' => 'Debit/credit balance',
            'message' => 'Unbalanced periods: :periods (journals: :journals).',
            'hint' => 'Unbalanced journals only come from direct database inserts. Reverse them and repost through the services.',
        ],
        'balance_drift' => [
            'title' => 'Daily balances vs journal lines',
            'message' => 'Daily balances differ from journal lines (:from to :to) for accounts: :accounts.',
            'hint' => 'Run php artisan accounting:rebuild-balances, then look for direct database writes.',
        ],
        'tax_services' => [
            'title' => 'TAX_* services (4.x chart)',
            'message' => 'Account roles used by the TAX_* services are not mapped: :roles. The tax posting templates will fail.',
            'hint' => 'Map them with php artisan accounting:coa:migrate --map=... (roles column) or PUT account-roles/{role}. See UPGRADE.md.',
            'missing' => [
                'message' => '4.x chart without the tax services: :services.',
                'hint' => 'Run php artisan accounting:install --no-interaction (adds the TAX_* services without template accounts), then map the tax roles with accounting:coa:migrate.',
            ],
        ],
        'tax_codes' => [
            'title' => 'Tax codes effective today',
            'message' => 'Tax codes that should be effective today are missing or inactive: :codes.',
            'hint' => 'Run php artisan accounting:install --no-interaction (insert-missing only; also on a 4.x chart).',
            'none' => [
                'message' => 'No tax codes yet.',
                'hint' => 'Run php artisan accounting:coa:seed (or accounting:install).',
            ],
        ],
        'cache_tags' => [
            'title' => 'Tagged cache',
            'message' => 'Cache store :store has no tag support: reports are not cached.',
            'hint' => 'Use redis, memcached or array as CACHE_STORE so reports are cached and flushed per tenant.',
        ],
        'db_guards' => [
            'title' => 'Database guards (triggers/CHECK)',
            'message' => 'The posted-journal triggers or the journal-line CHECK are not installed.',
            'hint' => 'Re-run migration 2026_12_30_000024 with the TRIGGER privilege (see UPGRADE.md).',
            'disabled' => [
                'message' => 'accounting.integrity.database_guards = false: posted journals are guarded by the application only.',
                'hint' => 'Grant TRIGGER, set ACCOUNTING_DATABASE_GUARDS=true and run the migrations.',
            ],
        ],
        'permissions' => [
            'title' => 'Permissions (laravel-authentication)',
            'message' => ':count permissions not created yet: :names.',
            'hint' => 'Run php artisan authentication:sync-permissions.',
        ],
    ],
];
