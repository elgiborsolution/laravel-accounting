<?php

namespace ESolution\LaravelAccounting\Services;

use ESolution\LaravelAccounting\Contracts\TenantRunner;
use ESolution\LaravelAccounting\Events\ClosingRunCompleted;
use ESolution\LaravelAccounting\Events\ClosingRunItemFailed;
use ESolution\LaravelAccounting\Events\ClosingRunStarted;
use ESolution\LaravelAccounting\Exceptions\AccountingException;
use ESolution\LaravelAccounting\Exceptions\ClosingRunConflictException;
use ESolution\LaravelAccounting\Jobs\CloseTenantMonthJob;
use ESolution\LaravelAccounting\Models\ClosingRun;
use ESolution\LaravelAccounting\Models\ClosingRunItem;
use ESolution\LaravelAccounting\Models\FiscalPeriod;
use ESolution\LaravelAccounting\Models\FiscalYearClosing;
use ESolution\LaravelAccounting\Support\AccountingTenancy;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Database\DetectsLostConnections;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PDOException;
use Throwable;

/**
 * Orchestrated month close across tenants (5.2, docs/closing-runs.md). A run holds one item per tenant; each item
 * is closed by a queued CloseTenantMonthJob that enters the tenant through Contracts\TenantRunner and calls
 * ClosingService::closeMonth() (and closeYear() for scope month_and_year). One pending/running run per period
 * (unique active_key). Re-running is idempotent: a month that is already closed is skipped.
 */
class ClosingRunService
{
    use DetectsLostConnections;

    public function __construct(protected ClosingService $closing) {}

    /**
     * Record a run (status pending) with one pending item per tenant. $tenants null = every tenant
     * (Contracts\TenantRunner::keys(): stancl tenant model in connection tenancy; tenants with a chart in column tenancy).
     *
     * @param  array{close_year?: bool, cutoff_date?: string|null, requested_by?: string|int|null}  $options
     *
     * @throws ValidationException|ClosingRunConflictException
     */
    public function create(string $period, ?array $tenants = null, array $options = []): ClosingRun
    {
        [$year, $month] = $this->parsePeriod($period);
        $end = Carbon::create($year, $month, 1)->endOfMonth()->startOfDay();
        $closeYear = (bool) ($options['close_year'] ?? false);

        if ($closeYear && $month !== ($this->fiscalStartMonth() + 10) % 12 + 1) {
            throw ValidationException::withMessages(['close_year' => [Trans::get('closing_runs.errors.not_year_end', ['period' => $period])]]);
        }

        $cutoff = $end;
        if (($options['cutoff_date'] ?? null) !== null) {
            $cutoff = $this->parseDate((string) $options['cutoff_date'], 'cutoff_date');
            if ($cutoff->lt($end)) {
                throw ValidationException::withMessages(['cutoff_date' => [Trans::get('closing_runs.errors.cutoff_before_end', ['date' => $end->toDateString()])]]);
            }
        }

        $keys = $this->tenantKeys($tenants);
        $requestedBy = isset($options['requested_by']) && $options['requested_by'] !== '' ? Str::limit((string) $options['requested_by'], 36, '') : \ESolution\LaravelAccounting\Support\ActingUser::override();

        try {
            return $this->db()->transaction(function () use ($period, $closeYear, $cutoff, $keys, $requestedBy) {
                $run = ClosingRun::create([
                    'period' => $period,
                    'scope' => $closeYear ? ClosingRun::SCOPE_MONTH_AND_YEAR : ClosingRun::SCOPE_MONTH,
                    'cutoff_date' => $cutoff->toDateString(),
                    'status' => ClosingRun::PENDING,
                    'active_key' => $period,
                    'tenant_count' => count($keys),
                    'requested_by' => $requestedBy,
                ]);

                foreach ($keys as $key) {
                    ClosingRunItem::create(['closing_run_id' => $run->id, 'tenant_key' => $key, 'status' => ClosingRunItem::PENDING]);
                }

                return $run;
            });
        } catch (UniqueConstraintViolationException) {
            throw new ClosingRunConflictException(null, ['period' => $period]);
        }
    }

    /**
     * Start a pending run: status running, one queued job per pending item ($sync: processed now, in this process).
     * Starting a running run again only re-dispatches its pending items (jobs are idempotent).
     */
    public function start(ClosingRun|string $run, bool $sync = false): ClosingRun
    {
        $run = $this->find($run);

        $started = $this->db()->transaction(function () use ($run) {
            $locked = ClosingRun::query()->lockForUpdate()->findOrFail($run->id);
            if (! $locked->isActive()) {
                throw new ClosingRunConflictException(Trans::get('closing_runs.errors.not_active', ['status' => $locked->status]));
            }
            if ($locked->status === ClosingRun::RUNNING) {
                return false;
            }
            $locked->update(['status' => ClosingRun::RUNNING, 'started_at' => now()]);

            return true;
        });

        $run->refresh();
        if ($started) {
            event(new ClosingRunStarted($run));
        }

        $this->dispatchPending($run, $sync);

        return $this->refreshRun($run);
    }

    /**
     * Put failed items (and items stuck in running longer than closing_runs.stale_after_minutes) back to pending and
     * start the run again. $tenants limits the retry to those tenant keys.
     *
     * @throws ClosingRunConflictException when another run of the period became active meanwhile, or nothing failed
     */
    public function retryFailed(ClosingRun|string $run, ?array $tenants = null, bool $sync = false): ClosingRun
    {
        $run = $this->find($run);
        $staleBefore = now()->subMinutes(max(1, (int) config('accounting.closing_runs.stale_after_minutes', 60)));

        try {
            $this->db()->transaction(function () use ($run, $tenants, $staleBefore) {
                $locked = ClosingRun::query()->lockForUpdate()->findOrFail($run->id);
                if ($locked->status === ClosingRun::CANCELLED) {
                    throw new ClosingRunConflictException(Trans::get('closing_runs.errors.not_active', ['status' => $locked->status]));
                }

                $reset = ClosingRunItem::query()->where('closing_run_id', $locked->id)
                    ->when($tenants !== null, fn ($q) => $q->whereIn('tenant_key', array_map('strval', $tenants)))
                    ->where(fn ($q) => $q->where('status', ClosingRunItem::FAILED)
                        ->orWhere(fn ($q) => $q->where('status', ClosingRunItem::RUNNING)->where('started_at', '<', $staleBefore)))
                    ->update(['status' => ClosingRunItem::PENDING, 'updated_at' => now()]);

                if ($reset === 0) {
                    throw new ClosingRunConflictException(Trans::get('closing_runs.errors.nothing_to_retry'));
                }

                // A finished run takes its period back; the unique key refuses when another run is active.
                $locked->update(['status' => ClosingRun::RUNNING, 'active_key' => $locked->period, 'finished_at' => null]);
            });
        } catch (UniqueConstraintViolationException) {
            throw new ClosingRunConflictException(null, ['period' => $run->period]);
        }

        $run->refresh();
        event(new ClosingRunStarted($run));
        $this->dispatchPending($run, $sync);

        return $this->refreshRun($run);
    }

    /** Cancel an active run: pending items become skipped; items already running finish and are recorded. */
    public function cancel(ClosingRun|string $run): ClosingRun
    {
        $run = $this->find($run);

        $this->db()->transaction(function () use ($run) {
            $locked = ClosingRun::query()->lockForUpdate()->findOrFail($run->id);
            if (! $locked->isActive()) {
                throw new ClosingRunConflictException(Trans::get('closing_runs.errors.not_active', ['status' => $locked->status]));
            }

            ClosingRunItem::query()->where('closing_run_id', $locked->id)->where('status', ClosingRunItem::PENDING)
                ->update(['status' => ClosingRunItem::SKIPPED, 'last_error' => Trans::persisted('closing_runs.item.cancelled'), 'finished_at' => now(), 'updated_at' => now()]);
            $locked->update(['status' => ClosingRun::CANCELLED, 'active_key' => null, 'finished_at' => now()]);
        });

        return $run->refresh();
    }

    /**
     * Close one tenant (the queued job's work). Claims the item (pending -> running, attempts + 1); a job whose item
     * is no longer pending (duplicate delivery, cancelled run) does nothing.
     */
    public function process(string $itemId): ?ClosingRunItem
    {
        $claimed = ClosingRunItem::query()->whereKey($itemId)->where('status', ClosingRunItem::PENDING)
            ->update(['status' => ClosingRunItem::RUNNING, 'attempts' => DB::raw('attempts + 1'), 'started_at' => now(), 'finished_at' => null, 'last_error' => null, 'updated_at' => now()]);
        if ($claimed !== 1) {
            return null;
        }

        $item = ClosingRunItem::query()->with('run')->findOrFail($itemId);
        $run = $item->run;
        [$year, $month] = $this->parsePeriod($run->period);

        try {
            // Tenant context only around the ledger work: run tracking stays on the central connection.
            $closed = app(TenantRunner::class)->run($item->tenant_key, fn () => $this->closeTenant($year, $month, $run));
            $status = $closed ? ClosingRunItem::SUCCEEDED : ClosingRunItem::SKIPPED;
            $error = $closed ? null : Trans::persisted('closing_runs.item.already_closed');
        } catch (Throwable $e) {
            $status = ClosingRunItem::FAILED;
            // Domain errors carry a user-safe message; anything else is reported and stored by class only.
            if (! $e instanceof AccountingException && ! $e instanceof ValidationException) {
                report($e);
            }
            $error = match (true) {
                $e instanceof AccountingException || $e instanceof ValidationException => $e->getMessage(),
                $this->tenantUnavailable($e) => Trans::persisted('closing_runs.errors.tenant_unavailable', ['tenant' => $item->tenant_key, 'error' => class_basename($e)]),
                default => Trans::persisted('closing_runs.item.unexpected', ['error' => class_basename($e)]),
            };
        }

        // Only this attempt's claim: a stale worker finishing after a retry re-claimed the item must not overwrite it.
        $recorded = ClosingRunItem::query()->whereKey($item->id)->where('status', ClosingRunItem::RUNNING)->where('attempts', $item->attempts)
            ->update(['status' => $status, 'last_error' => $error === null ? null : Str::limit($error, 2000), 'finished_at' => now(), 'updated_at' => now()]);
        $item->refresh();

        if ($recorded === 1 && $status === ClosingRunItem::FAILED) {
            event(new ClosingRunItemFailed($item, (string) $error));
        }

        $this->refreshRun($run);

        return $item;
    }

    /** Finish the run when no item is pending or running: completed, or failed when an item failed. */
    public function refreshRun(ClosingRun $run): ClosingRun
    {
        $finished = $this->db()->transaction(function () use ($run) {
            $locked = ClosingRun::query()->lockForUpdate()->findOrFail($run->id);
            if ($locked->status !== ClosingRun::RUNNING) {
                return false;
            }

            $counts = ClosingRunItem::query()->where('closing_run_id', $locked->id)
                ->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status');
            if (($counts[ClosingRunItem::PENDING] ?? 0) + ($counts[ClosingRunItem::RUNNING] ?? 0) > 0) {
                return false;
            }

            $locked->update([
                'status' => ($counts[ClosingRunItem::FAILED] ?? 0) > 0 ? ClosingRun::FAILED : ClosingRun::COMPLETED,
                'active_key' => null,
                'finished_at' => now(),
            ]);

            return true;
        });

        $run->refresh();
        if ($finished) {
            event(new ClosingRunCompleted($run));
        }

        return $run;
    }

    /** Latest run of a period (any status), or null. */
    public function latest(string $period): ?ClosingRun
    {
        $this->parsePeriod($period);

        return ClosingRun::query()->where('period', $period)->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    /**
     * Item counts per status of a run.
     *
     * @return array<string, int>
     */
    public function counts(ClosingRun $run): array
    {
        $counts = ClosingRunItem::query()->where('closing_run_id', $run->id)->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status');

        return collect([ClosingRunItem::PENDING, ClosingRunItem::RUNNING, ClosingRunItem::SUCCEEDED, ClosingRunItem::FAILED, ClosingRunItem::SKIPPED])
            ->mapWithKeys(fn (string $status) => [$status => (int) ($counts[$status] ?? 0)])->all();
    }

    /**
     * Tenant keys for a run: the given list (trimmed, deduplicated) or every tenant.
     *
     * @return list<string>
     */
    public function tenantKeys(?array $tenants): array
    {
        if ($tenants === null) {
            $tenants = $this->allTenantKeys();
        }

        $keys = [];
        foreach (array_values($tenants) as $index => $tenant) {
            if (! is_scalar($tenant) || trim((string) $tenant) === '' || mb_strlen(trim((string) $tenant)) > 64) {
                throw ValidationException::withMessages(["tenants.{$index}" => [Trans::get('closing_runs.errors.tenant_invalid')]]);
            }
            $keys[trim((string) $tenant)] = true;
        }

        if ($keys === []) {
            throw ValidationException::withMessages(['tenants' => [Trans::get('closing_runs.errors.no_tenants')]]);
        }

        $keys = array_map('strval', array_keys($keys));
        sort($keys);

        return $keys;
    }

    /** @return list<string> */
    protected function allTenantKeys(): array
    {
        return app(TenantRunner::class)->keys();
    }

    /** Inside the tenant: true when closed now, false when nothing was left to close (already closed). */
    protected function closeTenant(int $year, int $month, ClosingRun $run): bool
    {
        $closed = false;
        $period = FiscalPeriod::query()->where('year', $year)->where('month', $month)->first();
        if (! $period?->is_closed) {
            $this->closing->closeMonth($year, $month, $run->requested_by);
            $closed = true;
        }

        if ($run->closesYear()) {
            $fiscalYear = $month >= $this->fiscalStartMonth() ? $year : $year - 1;
            if (! FiscalYearClosing::query()->where('fiscal_year', $fiscalYear)->exists()) {
                $this->closing->closeYear($fiscalYear, $run->requested_by);
                $closed = true;
            }
        }

        return $closed;
    }

    protected function dispatchPending(ClosingRun $run, bool $sync): void
    {
        $ids = ClosingRunItem::query()->where('closing_run_id', $run->id)->where('status', ClosingRunItem::PENDING)->orderBy('tenant_key')->pluck('id');

        foreach ($ids as $id) {
            if ($sync) {
                $this->process((string) $id);

                continue;
            }

            CloseTenantMonthJob::dispatch((string) $id)
                ->onConnection(config('accounting.closing_runs.queue_connection'))
                ->onQueue(config('accounting.closing_runs.queue'))
                ->afterCommit();
        }
    }

    /**
     * The tenant could not be entered: stancl/tenancy could not identify it or find its database, or its database
     * connection failed (SQLSTATE 08xxx, MySQL access denied / unknown database / server gone, lost connection).
     * The driver message stays in the log only: it can name hosts and users.
     */
    protected function tenantUnavailable(Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if (str_starts_with($current::class, 'Stancl\\Tenancy\\') && str_contains(class_basename($current), 'Tenant')) {
                return true;
            }
            if ($current instanceof PDOException && ($this->causedByLostConnection($current)
                || preg_match('/SQLSTATE\[08\w{3}\]|SQLSTATE\[HY000\] \[(1044|1045|1049|2002|2005|2006)\]/', $current->getMessage()))) {
                return true;
            }
        }

        return false;
    }

    protected function find(ClosingRun|string $run): ClosingRun
    {
        return $run instanceof ClosingRun ? $run : ClosingRun::query()->findOrFail($run);
    }

    /** @return array{0: int, 1: int} */
    protected function parsePeriod(string $period): array
    {
        if (! preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $period, $m) || (int) $m[1] < 1900) {
            throw ValidationException::withMessages(['period' => [Trans::get('closing_runs.errors.period_invalid')]]);
        }

        return [(int) $m[1], (int) $m[2]];
    }

    protected function parseDate(string $value, string $field): Carbon
    {
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? Carbon::createFromFormat('!Y-m-d', $value) : false;
        if (! $date || $date->format('Y-m-d') !== $value) {
            throw ValidationException::withMessages([$field => [Trans::get('closing_runs.errors.date_invalid')]]);
        }

        return $date;
    }

    protected function fiscalStartMonth(): int
    {
        return min(12, max(1, (int) config('accounting.fiscal.start_month', 1)));
    }

    protected function db(): \Illuminate\Database\Connection
    {
        return DB::connection(ClosingRun::connectionName());
    }
}
