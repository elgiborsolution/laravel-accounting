<?php

namespace ESolution\LaravelAccounting\Console;

use ElgiborSolution\Support\Console\InstallsPackage;
use Illuminate\Console\Command;

class InstallCommand extends Command
{
    use InstallsPackage;

    protected $signature = 'accounting:install {--force : Overwrite already published files}';

    protected $description = 'Publish the accounting config and print the next setup steps';

    public function handle(): int
    {
        $this->publishTags(['accounting-config']);
        $this->permissionsHint('accounting');
        $this->nextSteps([
            'php artisan migrate (migrations are loaded from the package)',
            'php artisan db:seed --class="ESolution\LaravelAccounting\Database\Seeders\AccountingSeeder"',
            'Multi-tenant: define the elgibor.tenant-access Gate (or set ELGIBOR_TENANT_USER_ATTRIBUTE)',
        ]);

        return self::SUCCESS;
    }
}
