<?php

namespace ESolution\LaravelAccounting\Console;

use ESolution\LaravelAccounting\Console\Concerns\RunsForTenant;
use ESolution\LaravelAccounting\Services\DailyBalanceService;
use ESolution\LaravelAccounting\Support\AccountingTenancy;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class RebuildBalancesCommand extends Command
{
    use RunsForTenant;

    protected $signature = 'accounting:rebuild-balances {--from= : First date (Y-m-d); default the first posted journal} {--to= : Last date (Y-m-d); default the last posted journal} {--tenant= : Only this tenant (column tenancy: default every tenant; stancl: its database)}';

    protected $description = 'Rebuild acc_daily_balances from posted journal lines (after a config change or a data repair).';

    public function handle(DailyBalanceService $balances): int
    {
        try {
            $from = $this->option('from') ? Carbon::createFromFormat('!Y-m-d', $this->option('from')) : null;
            $to = $this->option('to') ? Carbon::createFromFormat('!Y-m-d', $this->option('to')) : null;
        } catch (\Throwable) {
            $this->error('Dates must be Y-m-d.');

            return self::FAILURE;
        }

        $tenant = $this->option('tenant');

        return $this->forTenant($tenant, function () use ($balances, $from, $to, $tenant) {
            $rows = $balances->rebuild($from ?: null, $to ?: null, allTenants: AccountingTenancy::columnMode() && ($tenant === null || $tenant === ''));
            $this->info("Daily balances rebuilt: {$rows} rows.");

            return self::SUCCESS;
        });
    }
}
