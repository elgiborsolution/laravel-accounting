<?php

namespace ESolution\LaravelAccounting\Console;

use ESolution\LaravelAccounting\Console\Concerns\RunsForTenant;
use ESolution\LaravelAccounting\Database\Seeders\AccountingSeeder;
use Illuminate\Console\Command;

class SeedCommand extends Command
{
    use RunsForTenant;

    protected $signature = 'accounting:seed {--sync : Reset seeded accounts, names and mappings to the package defaults (overwrites app changes)} {--tenant= : Tenant id to run in (stancl/tenancy or column tenancy)}';

    protected $description = 'Seed the default chart of accounts, services and mappings (inserts missing rows only unless --sync).';

    public function handle(): int
    {
        return $this->forTenant($this->option('tenant'), function () {
            $previous = config('accounting.seeding.sync');
            config(['accounting.seeding.sync' => (bool) $this->option('sync')]);

            try {
                $seeder = app(AccountingSeeder::class);
                $seeder->setContainer(app())->setCommand($this);
                $seeder->run();
            } finally {
                config(['accounting.seeding.sync' => $previous]);
            }

            $this->info($this->option('sync') ? 'Accounting defaults synced.' : 'Missing accounting defaults inserted.');

            return self::SUCCESS;
        });
    }
}
