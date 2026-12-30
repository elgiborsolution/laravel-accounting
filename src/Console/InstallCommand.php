<?php

namespace ESolution\LaravelAccounting\Console;

use ESolution\LaravelAccounting\Services\Subledger\OpenItemService;
use ElgiborSolution\Support\Console\InstallsPackage;
use ESolution\LaravelAccounting\Console\Concerns\RunsForTenant;
use ESolution\LaravelAccounting\Database\Seeders\AccountingSeeder;
use ESolution\LaravelAccounting\Database\Seeders\TaxCodeSeeder;
use ESolution\LaravelAccounting\Exceptions\AccountingConfigurationException;
use ESolution\LaravelAccounting\Support\Coa\CoaInstaller;
use ESolution\LaravelAccounting\Support\Coa\CoaTemplate;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;

/**
 * One-command setup, safe to re-run: publish config, migrate (database per tenant: tenants:migrate when confirmed or
 * --tenants/--tenant, central skipped unless --central; --no-migrate skips both), seed the CoA template + account roles + services +
 * tax codes (insert-missing), sync permissions (laravel-authentication), run the doctor, print next steps.
 * `--chart=none` (5.2): no template accounts or categories, only tax codes + services with role-keyed lines.
 * Exit code = the doctor's (1 when it finds errors).
 */
class InstallCommand extends Command
{
    use InstallsPackage;
    use RunsForTenant;

    public const TENANCY_MODES = ['connection', 'column'];

    /** 5.2: template = seed the standard chart (default); none = bring your own chart (accounting:coa:import). */
    public const CHARTS = ['template', 'none'];

    protected $signature = 'accounting:install
        {--industry= : dagang | jasa | manufaktur}
        {--entity= : pt | cv | ud | koperasi}
        {--tier= : sak_indonesia | sak_ep | sak_emkm}
        {--chart=template : template (seed the standard chart) | none (bring your own chart: no template accounts or categories)}
        {--tenancy= : connection (database per tenant / single tenant) | column (shared database, tenant_id)}
        {--locale= : id | en (names of the seeded accounts; default accounting.default_language)}
        {--tenant= : Tenant to seed and check (column mode, or a stancl/tenancy tenant)}
        {--tenants : Database per tenant (stancl/tenancy): run tenants:migrate with the package migrations without asking}
        {--central : Database per tenant: also run migrate on the central database (skipped by default)}
        {--no-migrate : Do not run any migration}
        {--skip-backfill : Do not create AR/AP open items for already posted journals (run accounting:open-items:backfill later)}
        {--force : Overwrite already published files}';

    protected $description = 'Install laravel-accounting: config, migrations, CoA template, tax codes, permissions, doctor (idempotent).';

    public function handle(): int
    {
        if (! in_array($this->option('chart'), self::CHARTS, true)) {
            $this->error(Trans::get('messages.template.invalid_option', ['option' => 'chart', 'value' => (string) $this->option('chart'), 'allowed' => implode(', ', self::CHARTS)]));

            return self::FAILURE;
        }
        $env = [];
        $choices = [];
        foreach ([
            'industry' => [CoaTemplate::INDUSTRIES, 'accounting.coa.industry', 'ACCOUNTING_COA_INDUSTRY', 'dagang'],
            'entity' => [CoaTemplate::ENTITIES, 'accounting.coa.entity', 'ACCOUNTING_COA_ENTITY', 'pt'],
            'tier' => [CoaTemplate::TIERS, 'accounting.coa.tier', 'ACCOUNTING_COA_TIER', 'sak_ep'],
            'tenancy' => [self::TENANCY_MODES, 'accounting.tenancy.mode', 'ACCOUNTING_TENANCY_MODE', 'connection'],
        ] as $option => [$allowed, $configKey, $envKey, $default]) {
            // A config published by 3.x/4.x replaces whole blocks (tenancy without mode, no coa): use the package default.
            $current = (string) (config($configKey) ?: $default);
            $value = $this->option($option) ?? ($this->input->isInteractive()
                ? $this->choice(Trans::get('integration.install.choose_'.$option), $allowed, in_array($current, $allowed, true) ? $current : $allowed[0])
                : $current);

            if (! in_array($value, $allowed, true)) {
                $this->error(Trans::get('messages.template.invalid_option', ['option' => $option, 'value' => $value, 'allowed' => implode(', ', $allowed)]));

                return self::FAILURE;
            }
            if ($value !== $current) {
                $env[] = "{$envKey}={$value}";
            }
            // This run uses the choice; .env keeps it for the app (printed below).
            config([$configKey => $value]);
            $choices[$option] = $value;
        }

        $this->publishTags(['accounting-config']);
        if ($env !== []) {
            $this->warn(Trans::get('integration.install.env_hint'));
            array_map(fn ($line) => $this->line('  '.$line), $env);
        }

        $tenant = $this->option('tenant');
        $stancl = $choices['tenancy'] === 'connection' && $this->usesStancl();
        // 5.1.2: database per tenant migrates the tenants, not the central database (acc_* tables belong to tenants).
        $perTenant = $choices['tenancy'] === 'connection' && ($stancl || $this->option('tenants'));
        $migrate = ! $this->option('no-migrate');

        if ($migrate && (! $perTenant || $this->option('central'))) {
            $this->call('migrate', ['--force' => true]);
        }

        $hasTenant = $tenant !== null && $tenant !== '';
        if ($migrate && $perTenant) {
            $path = 'vendor/elgibor-solution/laravel-accounting/database/migrations/accounting';
            // Explicit --tenants / --tenant runs it; interactive asks (default yes); --no-interaction only prints it.
            $run = $this->getApplication()?->has('tenants:migrate') && ($this->option('tenants') || $hasTenant
                || ($this->input->isInteractive() && $this->confirm(Trans::get('integration.install.run_tenants_migrate'), true)));
            if ($run) {
                $this->info(Trans::get('integration.install.tenants_migrate'));
                $code = $this->call('tenants:migrate', array_filter([
                    '--path' => [realpath(__DIR__.'/../../database/migrations/accounting')],
                    '--realpath' => true,
                    '--force' => true,
                    '--tenants' => $hasTenant ? [$tenant] : null,
                ]));
                if ($code !== self::SUCCESS) {
                    $this->error(Trans::get('integration.install.tenants_migrate_failed', ['code' => $code]));

                    return self::FAILURE;
                }
            } else {
                $this->warn(Trans::get('integration.install.stancl'));
                $this->line("  php artisan tenants:migrate --path={$path} --realpath");
            }
        }

        $seedHere = ($tenant !== null && $tenant !== '') || ($choices['tenancy'] === 'connection' && ! $stancl);
        if (! $seedHere) {
            $this->warn(Trans::get('integration.install.column_needs_tenant'));
            $this->line('  php artisan accounting:install --tenant=<id> --no-interaction');
        } elseif ($this->forTenant($tenant, fn () => $this->seed($choices)) === self::FAILURE) {
            return self::FAILURE;
        }
        // 5.1: open items for receivable/payable lines posted before the subledger existed (idempotent).
        // Large ledgers are skipped (about 7 ms per journal): the dedicated command runs in month chunks, resumable.
        if ($seedHere && $this->option('skip-backfill')) {
            $this->line(Trans::get('subledger.backfill.install_skipped_option').' php artisan accounting:open-items:backfill'.($tenant ? ' --tenant='.$tenant : ''));
        } elseif ($seedHere) {
            $pending = (int) $this->forTenant($tenant, fn () => app(OpenItemService::class)->pendingBackfill());
            $limit = (int) config('accounting.subledger.install_backfill_limit', 5000);
            if ($pending > $limit) {
                $this->warn(Trans::get('subledger.backfill.install_skipped', ['count' => $pending, 'limit' => $limit]));
                $this->line('  php artisan accounting:open-items:backfill'.($tenant ? ' --tenant='.$tenant : ''));
            } elseif ($pending > 0) {
                $this->call('accounting:open-items:backfill', array_filter(['--tenant' => $tenant, '--summary' => true]));
            }
        }

        $this->syncPermissions();

        // Database per tenant without --tenant: the central database has no acc_* tables to check.
        if ($perTenant && ! $hasTenant) {
            $this->warn(Trans::get('integration.install.doctor_per_tenant'));
            $this->line('  php artisan accounting:doctor --tenant=<id>');
            $doctor = self::SUCCESS;
        } else {
            $doctor = $this->call('accounting:doctor', array_filter(['--tenant' => $tenant]));
        }

        $this->newLine();
        $this->info(Trans::get('integration.install.next_steps'));
        $steps = $this->option('chart') === 'none'
            ? ['adoption.install.step_import', 'adoption.install.step_roles', 'integration.install.step_doctor', 'integration.install.step_opening', 'integration.install.step_docs']
            : ['integration.install.step_opening', 'integration.install.step_post', 'integration.install.step_doctor', 'integration.install.step_docs'];
        foreach ($steps as $i => $step) {
            $this->line(($i + 1).'. '.Trans::get($step));
        }

        return $doctor === self::SUCCESS ? self::SUCCESS : self::FAILURE;
    }

    protected function seed(array $choices): int
    {
        if ($this->option('chart') === 'none') {
            return $this->seedWithoutChart($choices);
        }

        $seeder = (new AccountingSeeder)->withOptions(array_filter([
            'industry' => $choices['industry'],
            'entity' => $choices['entity'],
            'tier' => $choices['tier'],
            'locale' => $this->option('locale'),
        ]));
        $seeder->setCommand($this);

        try {
            $seeder->run();
        } catch (AccountingConfigurationException $e) {
            // A 4.x chart: never mix the template in silently (accounting:coa:migrate maps it); tax codes and the
            // TAX_* services do not need template accounts, so they are still seeded.
            $this->warn(Trans::get('integration.install.legacy_coa'));
            $taxCodes = (new TaxCodeSeeder)->withOptions(['locale' => $this->option('locale')]);
            $taxCodes->run();
            $this->info(Trans::get('integration.install.tax_codes_created', ['count' => $taxCodes->created]));
            // TAX_* services are new codes, so they cannot clash with 4.x services; their roles are mapped by coa:migrate.
            $services = app(CoaInstaller::class)->installServices(CoaTemplate::make(array_filter(['industry' => $choices['industry'], 'entity' => $choices['entity'], 'tier' => $choices['tier'], 'locale' => $this->option('locale')])), 'TAX_');
            $this->info(Trans::get('integration.install.tax_services_created', ['created' => json_encode($services['created'] ?: (object) [])]));

            return self::SUCCESS;
        }

        $report = $seeder->report;
        $this->info(Trans::get('integration.install.template_created', ['template' => $report['template'], 'created' => json_encode($report['created'] ?: (object) [])]));

        return self::SUCCESS;
    }

    /**
     * Bring your own chart: tax codes and every template service with its mapping lines (role keys, no accounts),
     * no template account or category. Insert-missing, safe to re-run; roles are mapped with accounting:roles:map.
     */
    protected function seedWithoutChart(array $choices): int
    {
        $taxCodes = (new TaxCodeSeeder)->withOptions(['locale' => $this->option('locale')]);
        $taxCodes->run();
        $this->info(Trans::get('integration.install.tax_codes_created', ['count' => $taxCodes->created]));
        $template = CoaTemplate::make(array_filter(['industry' => $choices['industry'], 'entity' => $choices['entity'], 'tier' => $choices['tier'], 'locale' => $this->option('locale')]));
        $services = app(CoaInstaller::class)->installServices($template, '');
        $this->info(Trans::get('adoption.install.services_created', ['created' => json_encode($services['created'] ?: (object) [])]));

        return self::SUCCESS;
    }

    protected function syncPermissions(): void
    {
        $names = array_values(array_unique(array_filter(Arr::flatten((array) config('accounting.permissions', [])), fn ($n) => is_string($n) && $n !== '')));

        if ($this->getApplication()?->has('authentication:sync-permissions')) {
            $this->call('authentication:sync-permissions', ['names' => $names]);
            $this->info(Trans::get('integration.install.permissions_synced'));

            return;
        }

        $this->line(Trans::get('integration.install.permissions_manual').' '.implode(', ', $names));
    }

    protected function usesStancl(): bool
    {
        $model = config('tenancy.tenant_model');

        return function_exists('tenancy') && is_string($model) && class_exists($model);
    }
}
