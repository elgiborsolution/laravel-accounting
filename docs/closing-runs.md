# Tutup buku lintas tenant (closing runs) and JournalGuard (5.2)

Two 5.2 additions for multi-tenant apps (both tenancy modes):

1. **Closing runs**: close one month (and optionally the fiscal year) in many tenants, one queued job per tenant,
   with per-tenant status, retries, cancel, events, a CLI, an API and a doctor check.
2. **`Contracts\JournalGuard`**: app rules consulted inside the journal transaction before post, reverse, update and
   delete of drafts (e.g. a bank-reconciliation lock).

Plus a **reopen history** for months reopened through the package (who, when, why).

## Closing runs

### Model

| Table (central) | Columns |
|---|---|
| `acc_closing_runs` | `id`, `period` (YYYY-MM), `scope` (`month` \| `month_and_year`), `cutoff_date`, `status`, `tenant_count`, `requested_by`, `started_at`, `finished_at`, timestamps (`active_key` internal) |
| `acc_closing_run_items` | `id`, `closing_run_id`, `tenant_key`, `status`, `attempts`, `last_error`, `started_at`, `finished_at`, timestamps |

Where the tables live:

- **Connection tenancy** (database per tenant): on the central connection, `accounting.closing_runs.connection`, else
  stancl's `tenancy.database.central_connection`, else the default connection. The migration is skipped while a
  stancl tenant is initialized (`tenants:migrate`), so tenant databases never get these tables.
  **Without stancl** (or without its `central_connection`) the tables go to the **default connection** unless
  `ACCOUNTING_CLOSING_RUNS_CONNECTION` names one; set it whenever the default connection can be switched to a tenant
  database at runtime, otherwise run tracking would follow the switch.
- **Column tenancy** (shared database): in the shared database. A run is a central object (not scoped to one tenant);
  each item names its tenant in `tenant_key`.

Statuses:

| Run | Meaning |
|---|---|
| `pending` | Created, not started |
| `running` | Jobs queued or running |
| `completed` | Every item `succeeded` or `skipped` |
| `failed` | Finished, at least one item `failed` (retry it) |
| `cancelled` | Cancelled; items not started were `skipped` |

| Item | Meaning |
|---|---|
| `pending` / `running` | Waiting / being closed |
| `succeeded` | Month closed now (and the year, for `month_and_year`) |
| `skipped` | Nothing to close (already closed: idempotent re-run), or the run was cancelled first |
| `failed` | `last_error` holds the message (e.g. "Jurnal periode 2026-01 tidak seimbang ..."); `attempts` counts tries |

`cutoff_date` is **informational only**: the cut-off date recorded on the run (Tanggal cut-off; default the last day
of the period, never earlier). Nothing is enforced with it: the close always covers the whole month and posting
locks come from the fiscal period status.

### Rules

- **One active run per period.** A second `create()` for a period with a `pending` or `running` run is refused with 409
  `ACCOUNTING_CLOSING_RUN_CONFLICT` (unique key in the database, so two concurrent requests cannot both win). A
  finished or cancelled run frees the period.
- **Idempotent.** Each job claims its item (`pending` -> `running`, `attempts + 1`) with a conditional update, so a
  duplicate or late delivery does nothing. A tenant whose month is already closed is `skipped`, so re-running a
  period is safe.
- **Per-tenant transaction.** The job enters the tenant through `Contracts\TenantRunner` and calls
  `ClosingService::closeMonth()` (row lock, balance check, snapshots, `PeriodClosed` event). For `month_and_year` it
  then calls `closeYear()` for the fiscal year that the period ends (the period must be the last fiscal month, else
  422). A failure rolls back that tenant only and is recorded; other tenants continue.
- **Retry.** `retryFailed()` puts failed items (and items stuck in `running` for longer than
  `closing_runs.stale_after_minutes`, i.e. a crashed worker) back to `pending` and starts the run again. The queue
  itself never retries (`$tries = 1`): closing errors are deterministic until someone fixes the data. Each attempt
  records its result only while it still owns the item (same `attempts`), so a slow worker that finishes after a
  retry re-claimed the item cannot overwrite the retry's result.
- **Cancel.** `cancel()` skips items not started yet; items already running finish and are recorded.
- **Tenant list.** `null` = every tenant: the stancl tenant model (connection tenancy) or every tenant key found in
  `acc_accounts` (column tenancy). Pass an explicit list to choose.

### PHP

```php
use ESolution\LaravelAccounting\Services\ClosingRunService;

$runs = app(ClosingRunService::class);
$run = $runs->create('2026-12', ['toko-01', 'toko-02'], ['close_year' => true, 'requested_by' => auth()->id()]);
$runs->start($run);                 // one CloseTenantMonthJob per tenant (start($run, true) = in this process)
$runs->retryFailed($run);           // later, after fixing the cause
$runs->cancel($run);                // pending tenants skipped
$runs->latest('2026-12');           // latest run of a period
$runs->counts($run);                // ['pending' => 0, 'running' => 0, 'succeeded' => 2, 'failed' => 0, 'skipped' => 0]
```

Queue: `accounting.closing_runs.queue_connection` / `queue` (`ACCOUNTING_CLOSING_RUNS_QUEUE_CONNECTION`,
`ACCOUNTING_CLOSING_RUNS_QUEUE`). Jobs are dispatched after the surrounding transaction commits.

### CLI

```bash
php artisan accounting:close-run --period=2026-12 [--tenants=toko-01,toko-02] [--close-year] [--cutoff=2027-01-05] [--user=7] [--sync]
php artisan accounting:close-run --period=2026-12 --retry-failed [--tenants=toko-02] [--sync]
```

Prints the run and a table of tenants; exits 1 when the run finished with failures (with `--sync`), on a conflict or
on invalid input. Schedule it, e.g. `$schedule->command('accounting:close-run --period='.now()->subMonth()->format('Y-m'))->monthlyOn(5, '01:00');`.

### API (central routes only)

| Method | Path | Permission | Purpose |
|---|---|---|---|
| GET | `closing-runs?period=` | `Accounting.ClosingRuns.View` | List (paginated, newest first): only runs whose every tenant the user may access |
| POST | `closing-runs` | `Accounting.ClosingRuns.Create` | Create and start: `period`, optional `tenants[]`, `close_year`, `cutoff_date`; 201, 409 when active |
| GET | `closing-runs/{id}` | `Accounting.ClosingRuns.View` | Run with `items`, `counts`; 403 unless the user may access every tenant of it |
| POST | `closing-runs/{id}/retry` | `Accounting.ClosingRuns.Retry` | Retry failed tenants (optional `tenants[]`); 409 when nothing failed |
| POST | `closing-runs/{id}/cancel` | `Accounting.ClosingRuns.Create` | Cancel an active run |

These routes exist only under `api/accounting/` (no `{tenantId}` variant). Besides the permission, the user must pass
the tenant-access check (`TenantResolver::allows()`: Gate `elgibor.tenant-access`, else the user's tenant attribute)
for **every** tenant of the run (create, show, retry, cancel), else 403 and nothing changes; the list hides runs with
any tenant the user may not access (tenant keys and errors are per tenant). Give these permissions to central operators only.

### Events

Namespace `ESolution\LaravelAccounting\Events`, dispatched after commit:

| Event | Payload | When |
|---|---|---|
| `ClosingRunStarted` | `run` | `start()` and every `retryFailed()` |
| `ClosingRunItemFailed` | `item`, `error` | A tenant failed |
| `ClosingRunCompleted` | `run` | No item left pending/running: `run->status` is `completed` or `failed` |

Each tenant's close also fires the usual `PeriodClosed` / `YearClosed` inside that tenant.

### Doctor

`closing_runs` (warning only): items still `failed`, or `running` for longer than `closing_runs.stale_after_minutes`
(crashed worker; the run keeps the period until retried or cancelled), in runs that were not cancelled. A failed item
is dropped once a later run closed (or skipped as already closed) the same tenant and period. Run for one tenant
(`--tenant=` or column tenancy) it lists only that tenant's items. Fix the cause, then `--retry-failed`.

### Custom TenantRunner

Closing runs use the same `Contracts\TenantRunner` as the combined reports ([consolidated-reports.md](consolidated-reports.md)):
`run(string $key, Closure $callback): mixed` enters a tenant and restores the previous context afterwards (also on
error); `keys()` lists the tenants of a run created without an explicit list. Defaults:
`Support\Consolidation\StanclTenantRunner` (connection tenancy, `tenancy.tenant_model`) and `ColumnTenantRunner`
(column tenancy, `TenantResolver::runAs()`; only tenants with a chart of accounts). An unknown tenant fails that item
(`ACCOUNTING_TENANT_REQUIRED` message). Bind your own for another tenancy package:

```php
$this->app->bind(\ESolution\LaravelAccounting\Contracts\TenantRunner::class, MyTenantRunner::class);
```

The job writes run tracking outside the tenant callback, on the central connection.

`Accounting::fake()` (`Testing\JournalServiceFake`) records journals in memory and does **not** consult `JournalGuard`s
(guards usually query the database); test guards against the real `JournalService`.

## Reopen history (Riwayat buka kembali periode)

`ClosingService::reopenMonthWithReason($year, $month, $userId = null, ?string $reason = null)` (and `reopenMonth()`, which
delegates with no reason) now writes one row to
`acc_period_reopen_histories` (per tenant, append-only, in the same transaction; a refused reopen writes nothing):
`year`, `month`, `previous_status` (`closed` | `soft_closed`), `closed_at` / `closed_by` of the close it undid,
`reopened_at`, `reopened_by`, `reason`.
If the table is not migrated yet in that tenant, the reopen still succeeds and only a warning is logged.

- API: `POST periods/{year}/{month}/reopen` accepts `reason` (max 1000); `GET periods/reopen-history?year=&month=`
  (`Accounting.Periods.View`, also under `{tenantId}/`) lists rows, newest first.
- CLI: `php artisan accounting:close-month 2026 3 --reopen --reason="Faktur pemasok terlambat"`.
- PHP: `app(ClosingService::class)->reopenHistory(2026, 3)`.

`reason` is optional for 5.1 compatibility; require it in your own UI or policy if you need it. Without a reason
the API, CLI and `reopenMonthWithReason()` call `reopenMonth()` (a 5.1 override keeps working); with a reason they call
`reopenMonthWithReason()`, so override both to customise every reopen.

## JournalGuard

```php
namespace ESolution\LaravelAccounting\Contracts;

interface JournalGuard
{
    public const TAG = 'accounting.journal_guards';
    public const POST = 'post';
    public const REVERSE = 'reverse';
    public const UPDATE_DRAFT = 'update_draft';
    public const DELETE_DRAFT = 'delete_draft';

    public function check(string $action, JournalEntry $journal, array $context = []): void;
}
```

`JournalService` consults every tagged guard **inside the database transaction**, after locking the journal row and
before changing anything:

| Action | Called from | `$journal` | `$context` |
|---|---|---|---|
| `post` | every posting: `journalManual()` / `journalByMapping()` with auto-post, `post()`, and the mirror journal of a reversal | the journal about to be posted (`is_reversal` tells a mirror journal) | `[]` |
| `reverse` | `reverse()` (also `POST journals/{id}/reverse`) | the original posted journal | `reason`, `date` |
| `update_draft` | `updateDraft()` (`PUT journals/{id}`) | the draft before the change | `data` (the new input) |
| `delete_draft` | `deleteDraft()` (`DELETE journals/{id}`) | the draft | `[]` |

To refuse, throw. The transaction rolls back (an auto-posted journal is not created at all). Throw
`Exceptions\JournalGuardException` (409 `ACCOUNTING_JOURNAL_GUARDED`, your message shown to the user) or any other
`AccountingException`. Guards run in registration order; the first throw wins. Year-end closing journals
(`ClosingService`) are system journals and are not guarded. `JournalApprovalGate` still decides whether a journal may
be posted at all (it runs first); guards are hard business rules.

### Example: reconciliation lock

A journal whose lines are matched in a completed bank reconciliation must not be reversed (toko-bengkel E-030):

```php
use ESolution\LaravelAccounting\Contracts\JournalGuard;
use ESolution\LaravelAccounting\Exceptions\JournalGuardException;
use ESolution\LaravelAccounting\Models\JournalEntry;

class ReconciliationLockGuard implements JournalGuard
{
    public function check(string $action, JournalEntry $journal, array $context = []): void
    {
        if ($action !== self::REVERSE) {
            return;
        }

        $session = app(ReconciliationLocks::class)->completedSessionFor($journal->id);  // your query
        if ($session !== null) {
            throw new JournalGuardException(__('Jurnal terkunci oleh sesi rekonsiliasi :no yang sudah selesai. Buka kembali sesi tersebut terlebih dahulu.', ['no' => $session->number]));
        }
    }
}

// AppServiceProvider::register()
$this->app->tag([ReconciliationLockGuard::class], JournalGuard::TAG);
```

With the 5.1 bank reconciliation (`Accounting::bankReconciliation()`), "matched in a closed session" is
`BankMatchLine` rows of the journal's lines whose match belongs to a `closed` `BankReconciliation`.

The fixed-asset reversal rule (5.1: a depreciation journal of a disposed asset cannot be reversed) stays on its model
event: it also updates fixed-asset rows on reversal, so it is not a pure guard.
