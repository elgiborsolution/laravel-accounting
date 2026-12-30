<?php

namespace ESolution\LaravelAccounting\Console;

use ESolution\LaravelAccounting\Exceptions\AccountingException;
use ESolution\LaravelAccounting\Models\ClosingRun;
use ESolution\LaravelAccounting\Models\ClosingRunItem;
use ESolution\LaravelAccounting\Services\ClosingRunService;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class CloseRunCommand extends Command
{
    protected $signature = 'accounting:close-run
        {--period= : Month to close, YYYY-MM}
        {--tenants= : Comma-separated tenant keys (default: every tenant)}
        {--retry-failed : Retry the failed tenants of the latest run of the period instead of starting a new run}
        {--close-year : Also close the fiscal year (the period must be its last month)}
        {--cutoff= : Cut-off date recorded on the run, YYYY-MM-DD (default: last day of the period)}
        {--user= : User id recorded as closer}
        {--sync : Close the tenants in this process instead of queueing one job per tenant}';

    protected $description = 'Close an accounting month in many tenants (closing run, docs/closing-runs.md).';

    public function handle(ClosingRunService $runs): int
    {
        $period = (string) $this->option('period');
        $tenants = $this->option('tenants') === null ? null : array_values(array_filter(array_map('trim', explode(',', (string) $this->option('tenants'))), fn ($t) => $t !== ''));

        try {
            if ($this->option('retry-failed')) {
                $run = $runs->latest($period);
                if (! $run) {
                    $this->error(Trans::get('closing_runs.errors.no_run', ['period' => $period]));

                    return self::FAILURE;
                }
                $run = $runs->retryFailed($run, $tenants, (bool) $this->option('sync'));
            } else {
                $run = $runs->create($period, $tenants, [
                    'close_year' => (bool) $this->option('close-year'),
                    'cutoff_date' => $this->option('cutoff'),
                    'requested_by' => $this->option('user'),
                ]);
                $run = $runs->start($run, (bool) $this->option('sync'));
            }
        } catch (ValidationException $e) {
            foreach ($e->errors() as $messages) {
                $this->error(implode(' ', $messages));
            }

            return self::FAILURE;
        } catch (AccountingException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(Trans::get('closing_runs.cli.summary', ['id' => $run->id, 'period' => $run->period, 'status' => Trans::get('closing_runs.status.'.$run->status)]));
        $this->table(
            [Trans::get('closing_runs.cli.tenant'), Trans::get('closing_runs.cli.status'), Trans::get('closing_runs.cli.attempts'), Trans::get('closing_runs.cli.error')],
            $run->items()->get()->map(fn (ClosingRunItem $item) => [$item->tenant_key, Trans::get('closing_runs.item_status.'.$item->status), $item->attempts, (string) $item->last_error])->all()
        );

        return $run->status === ClosingRun::FAILED ? self::FAILURE : self::SUCCESS;
    }
}
