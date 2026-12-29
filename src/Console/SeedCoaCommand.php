<?php

namespace ESolution\LaravelAccounting\Console;

use ESolution\LaravelAccounting\Console\Concerns\RunsForTenant;
use ESolution\LaravelAccounting\Database\Seeders\AccountingSeeder;
use ESolution\LaravelAccounting\Exceptions\AccountingException;
use Illuminate\Console\Command;
use InvalidArgumentException;

class SeedCoaCommand extends Command
{
    use RunsForTenant;

    protected $signature = 'accounting:coa:seed
        {--industry= : dagang | jasa | manufaktur (default accounting.coa.industry)}
        {--entity= : pt | cv | ud | koperasi (default accounting.coa.entity)}
        {--tier= : sak_indonesia | sak_ep | sak_emkm (default accounting.coa.tier)}
        {--locale= : id | en (default accounting.default_language)}
        {--sync : Reset accounts, roles and services that came from the template to the template values}
        {--allow-legacy : Add the template next to an existing non-template (4.x) chart of accounts}
        {--tenant= : Tenant id (stancl/tenancy) to run in}';

    protected $description = 'Seed the Indonesian standard chart of accounts, account roles and services (insert-missing).';

    public function handle(): int
    {
        return $this->forTenant($this->option('tenant'), fn () => $this->seedInTenant());
    }

    protected function seedInTenant(): int
    {
        $seeder = (new AccountingSeeder)->withOptions(array_filter([
            'industry' => $this->option('industry'),
            'entity' => $this->option('entity'),
            'tier' => $this->option('tier'),
            'locale' => $this->option('locale'),
            'sync' => (bool) $this->option('sync'),
            'allow_legacy' => (bool) $this->option('allow-legacy'),
        ], fn ($value) => $value !== null));
        $seeder->setCommand($this);

        try {
            $seeder->run();
        } catch (AccountingException|InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $report = $seeder->report;
        $this->info("Template {$report['template']}: created ".json_encode($report['created'] ?: (object) []).', updated '.json_encode($report['updated'] ?: (object) []).', conflicts '.count($report['conflicts']).'.');

        return self::SUCCESS;
    }
}
