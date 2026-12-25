<?php

namespace ESolution\LaravelAccounting\Console;

use ESolution\LaravelAccounting\Exceptions\AccountingException;
use ESolution\LaravelAccounting\Services\ClosingService;
use Illuminate\Console\Command;

class CloseYearCommand extends Command
{
    protected $signature = 'accounting:close-year {year : Fiscal year (the calendar year it starts in)} {--reopen : Reverse the year-end close instead} {--user= : User id recorded as closer}';

    protected $description = 'Close (or reopen) an accounting fiscal year: moves revenue/expense balances into retained earnings.';

    public function handle(ClosingService $closing): int
    {
        $year = (int) $this->argument('year');

        try {
            if ($this->option('reopen')) {
                $reversal = $closing->reopenYear($year, $this->option('user'));
                $this->info("Fiscal year {$year} reopened".($reversal ? " (reversal journal {$reversal->journal_no})." : '.'));
            } else {
                $result = $closing->closeYear($year, $this->option('user'));
                $this->info("Fiscal year {$year} closed".($result->journal_entry_id ? '.' : ' (no revenue/expense balances).'));
            }
        } catch (AccountingException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
