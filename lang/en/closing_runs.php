<?php

// 5.2 closing runs (month close across tenants) and period reopen history. docs/closing-runs.md
return [
    'status' => [
        'pending' => 'Pending',
        'running' => 'Running',
        'completed' => 'Completed',
        'failed' => 'Completed with failures',
        'cancelled' => 'Cancelled',
    ],
    'item_status' => [
        'pending' => 'Pending',
        'running' => 'Running',
        'succeeded' => 'Succeeded',
        'failed' => 'Failed',
        'skipped' => 'Skipped',
    ],
    'item' => [
        'already_closed' => 'The period was already closed; nothing to close.',
        'cancelled' => 'The closing run was cancelled before this tenant was processed.',
        'unexpected' => 'Unexpected error (:error). See the application log.',
    ],
    'errors' => [
        'active' => 'A closing run for period :period is still active. Wait for it to finish or cancel it first.',
        'not_active' => 'This closing run is :status and cannot be changed.',
        'nothing_to_retry' => 'This closing run has no failed tenants to retry.',
        'no_run' => 'There is no closing run for period :period.',
        'tenant_not_found' => 'Tenant :tenant not found.',
        'tenant_unavailable' => 'Tenant :tenant is unavailable: it could not be identified or its database could not be reached (:error). Check the tenant and its database connection, then retry the failed tenants.',
        'tenant_invalid' => 'A tenant key must be text of at most 64 characters.',
        'no_tenants' => 'There are no tenants to close.',
        'period_invalid' => 'Invalid period. Use YYYY-MM.',
        'date_invalid' => 'Invalid date. Use YYYY-MM-DD.',
        'not_year_end' => 'The fiscal year can only be closed in its last month (period :period is not).',
        'cutoff_before_end' => 'The cut-off date may not be before the end of the period (:date).',
    ],
    'responses' => [
        'listed' => 'Closing runs retrieved.',
        'created' => 'Closing run started.',
        'shown' => 'Closing run retrieved.',
        'retried' => 'Failed tenants are being retried.',
        'cancelled' => 'Closing run cancelled.',
        'reopen_history' => 'Period reopen history retrieved.',
    ],
    'cli' => [
        'summary' => 'Closing run :id for period :period: :status',
        'tenant' => 'Tenant',
        'status' => 'Status',
        'attempts' => 'Attempts',
        'error' => 'Error',
    ],
    'doctor' => [
        'title' => 'Closing runs',
        'message' => ':count tenant(s) failed or stuck (running too long) while closing: :list.',
        'hint' => 'Fix the cause, then run php artisan accounting:close-run --period=YYYY-MM --retry-failed (or POST closing-runs/{id}/retry).',
    ],
];
