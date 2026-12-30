<?php

namespace ESolution\LaravelAccounting\Console;

use ESolution\LaravelAccounting\Console\Concerns\RunsForTenant;
use ESolution\LaravelAccounting\Exceptions\AccountingException;
use ESolution\LaravelAccounting\Services\ClosingService;
use Illuminate\Console\Command;

class CloseMonthCommand extends Command
{
    use RunsForTenant;

    protected $signature = 'accounting:close-month {year} {month : 1-12} {--soft : Soft close (adjusting entries still allowed) instead of a hard close} {--reopen : Reopen the month instead} {--reason= : Why the month is reopened (stored in the reopen history)} {--user= : User id recorded as closer} {--tenant= : Tenant id to run in (stancl/tenancy or column tenancy)}';

    protected $description = 'Close (tutup buku), soft-close or reopen an accounting month.';

    public function handle(ClosingService $closing): int
    {
        $year = (int) $this->argument('year');
        $month = (int) $this->argument('month');

        if ($month < 1 || $month > 12 || $year < 1900 || $year > 9999) {
            $this->error(\ESolution\LaravelAccounting\Support\Trans::get('messages.period_invalid'));

            return self::FAILURE;
        }

        return $this->forTenant($this->option('tenant'), function () use ($closing, $year, $month) {
            try {
                $period = match (true) {
                    (bool) $this->option('reopen') => trim((string) $this->option('reason')) === ''
                        ? $closing->reopenMonth($year, $month, $this->option('user'))
                        : $closing->reopenMonthWithReason($year, $month, $this->option('user'), $this->option('reason')),
                    (bool) $this->option('soft') => $closing->softCloseMonth($year, $month, $this->option('user')),
                    default => $closing->closeMonth($year, $month, $this->option('user')),
                };
            } catch (AccountingException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            $this->info(sprintf('%04d-%02d: %s', $year, $month, $period->status()->label()));

            return self::SUCCESS;
        });
    }
}
