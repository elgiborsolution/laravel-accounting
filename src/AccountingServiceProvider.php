<?php

namespace ESolution\LaravelAccounting;

use ESolution\LaravelAccounting\Contracts\AccountRoleResolver;
use ESolution\LaravelAccounting\Services\AccountCategoryTreeService;
use ESolution\LaravelAccounting\Services\AccountRoleService;
use ESolution\LaravelAccounting\Services\StatementService;
use ESolution\LaravelAccounting\Support\Coa\CoaInstaller;
use ESolution\LaravelAccounting\Support\Roles\DatabaseAccountRoleResolver;
use ESolution\LaravelAccounting\Services\AccountBalanceService;
use ESolution\LaravelAccounting\Services\AccountingService;
use ESolution\LaravelAccounting\Services\ClosingService;
use ESolution\LaravelAccounting\Contracts\JournalApprovalGate;
use ESolution\LaravelAccounting\Services\CoaService;
use ESolution\LaravelAccounting\Services\DailyBalanceService;
use ESolution\LaravelAccounting\Support\AllowAllJournalApprovalGate;
use ESolution\LaravelAccounting\Support\LedgerDatabaseGuards;
use ESolution\LaravelAccounting\Services\FiscalPeriodService;
use ESolution\LaravelAccounting\Services\JournalService;
use ESolution\LaravelAccounting\Services\MappingService;
use ESolution\LaravelAccounting\Services\ReportService;
use ESolution\LaravelAccounting\Repositories\AccountCategoryRepository;
use ESolution\LaravelAccounting\Repositories\AccountRepository;
use ESolution\LaravelAccounting\Repositories\FiscalPeriodRepository;
use ESolution\LaravelAccounting\Repositories\JournalRepository;
use ESolution\LaravelAccounting\Repositories\ServiceAccountRepository;
use ESolution\LaravelAccounting\Repositories\ServiceRepository;
use ESolution\LaravelAccounting\Support\AccountingConnectionResolver;
use ESolution\LaravelAccounting\Support\AccountingExceptionResponder;
use ESolution\LaravelAccounting\Support\AccountingTableResolver;
use ESolution\LaravelAccounting\Support\ServiceCatalog;
use ESolution\LaravelAccounting\Http\Middleware\HandleAccountingApiExceptions;
use ElgiborSolution\Support\Config\LegacyConfig;
use Illuminate\Support\ServiceProvider;

class AccountingServiceProvider extends ServiceProvider
{
    public function register()
    {
        // Stale 3.x config only warns while accounting:install runs (so it can republish); every other command throws.
        LegacyConfig::installCommand('accounting', 'accounting:install');

        // Merge configuration
        $this->mergeConfigFrom(
            __DIR__.'/../config/accounting.php', 'accounting'
        );

        $this->app->singleton(ServiceCatalog::class, function ($app) {
            return new ServiceCatalog;
        });

        $this->app->singleton(AccountingConnectionResolver::class, function ($app) {
            return new AccountingConnectionResolver;
        });

        $this->app->singleton(AccountingTableResolver::class, function ($app) {
            return new AccountingTableResolver;
        });

        $this->app->singleton(AccountingExceptionResponder::class, function ($app) {
            return new AccountingExceptionResponder;
        });

        $this->app->singleton(AccountCategoryRepository::class, fn () => new AccountCategoryRepository);
        $this->app->singleton(AccountRepository::class, fn () => new AccountRepository);
        $this->app->singleton(ServiceRepository::class, fn () => new ServiceRepository);
        $this->app->singleton(ServiceAccountRepository::class, fn () => new ServiceAccountRepository);
        $this->app->singleton(JournalRepository::class, function ($app) {
            return new JournalRepository(
                $app->make(AccountRepository::class),
                $app->make(ServiceRepository::class)
            );
        });
        $this->app->singleton(FiscalPeriodRepository::class, fn () => new FiscalPeriodRepository);

        // Account roles (Pemetaan Akun): bind your own AccountRoleResolver to change how roles resolve.
        $this->app->singletonIf(\ESolution\LaravelAccounting\Contracts\TaxExportDataProvider::class, \ESolution\LaravelAccounting\Support\Exports\ConfigTaxExportDataProvider::class);
        $this->app->singletonIf(AccountRoleResolver::class, DatabaseAccountRoleResolver::class);
        $this->app->singleton(AccountRoleService::class, fn ($app) => new AccountRoleService($app->make(AccountRoleResolver::class)));
        $this->app->singleton(CoaInstaller::class, fn () => new CoaInstaller);
        $this->app->singleton(StatementService::class, fn () => new StatementService);
        $this->app->singleton(DailyBalanceService::class, fn ($app) => new DailyBalanceService(
            $app->make(AccountingConnectionResolver::class),
            $app->make(AccountingTableResolver::class)
        ));
        $this->app->singleton(LedgerDatabaseGuards::class, fn ($app) => new LedgerDatabaseGuards(
            $app->make(AccountingConnectionResolver::class),
            $app->make(AccountingTableResolver::class)
        ));
        // No approval step by default; bind your own JournalApprovalGate to require one.
        $this->app->bindIf(JournalApprovalGate::class, AllowAllJournalApprovalGate::class);
        $this->app->singleton(Services\ClosingRunService::class);

        // Register services
        $this->app->singleton(AccountingService::class, function ($app) {
            return new AccountingService(
                $app->make(ServiceCatalog::class),
                $app->make(ServiceRepository::class)
            );
        });

        $this->app->alias(AccountingService::class, 'laravel-accounting');

        $this->app->singleton(JournalService::class, function ($app) {
            return new JournalService(
                $app->make(ServiceCatalog::class),
                $app->make(ServiceRepository::class),
                $app->make(ServiceAccountRepository::class),
                $app->make(AccountRepository::class),
                $app->make(JournalRepository::class),
                $app->make(FiscalPeriodRepository::class)
            );
        });

        $this->app->singleton(CoaService::class, function ($app) {
            return new CoaService($app->make(AccountCategoryTreeService::class));
        });

        $this->app->singleton(AccountCategoryTreeService::class, function ($app) {
            return new AccountCategoryTreeService(
                $app->make(AccountCategoryRepository::class),
                $app->make(AccountRepository::class)
            );
        });

        $this->app->singleton(AccountBalanceService::class, function ($app) {
            return new AccountBalanceService(
                $app->make(AccountCategoryRepository::class),
                $app->make(AccountRepository::class),
                $app->make(FiscalPeriodRepository::class),
                $app->make(AccountingConnectionResolver::class),
                $app->make(AccountingTableResolver::class)
            );
        });

        $this->app->singleton(MappingService::class, function ($app) {
            return new MappingService($app->make(ServiceAccountRepository::class));
        });

        $this->app->singleton(ClosingService::class, function ($app) {
            return new ClosingService(
                $app->make(AccountCategoryRepository::class),
                $app->make(AccountingTableResolver::class)
            );
        });

        $this->app->singleton(FiscalPeriodService::class, function ($app) {
            return new FiscalPeriodService($app->make(FiscalPeriodRepository::class));
        });

        $this->app->singleton(ReportService::class, function ($app) {
            return new ReportService(
                $app->make(AccountCategoryTreeService::class),
                $app->make(AccountCategoryRepository::class),
                $app->make(AccountRepository::class),
                $app->make(JournalRepository::class),
                $app->make(AccountingTableResolver::class)
            );
        });

        $this->app['router']->aliasMiddleware('accounting.api.exceptions', HandleAccountingApiExceptions::class);

        // 5.1 G5b subledger: AR/AP open items + bank reconciliation.
        $this->app->singleton(Services\Subledger\OpenItemService::class);
        $this->app->singleton(Services\Subledger\SubledgerReportService::class);
        $this->app->singleton(Services\Subledger\BankReconciliationService::class);
        $this->app->bindIf(Contracts\ReconcilableAccountPolicy::class, Support\Subledger\DefaultReconcilableAccountPolicy::class);

        // 5.2 G7a combined reports: tenant runner (by tenancy mode, read when resolved) and who may see which tenants.
        $this->app->bindIf(Contracts\TenantRunner::class, fn () => Support\AccountingTenancy::columnMode()
            ? new Support\Consolidation\ColumnTenantRunner : new Support\Consolidation\StanclTenantRunner);
        $this->app->bindIf(Contracts\ConsolidationScope::class, Support\Consolidation\ConfigConsolidationScope::class);
    }

    public function boot()
    {
        // Removed in 4.0 (UPGRADE.md): customized values fail loudly; only maintenance commands warn.
        // `route.enabled` / `route.authorize` read the same env vars as their `routes.*` successors, so a
        // value equal to the new one changes nothing and stays inert.
        LegacyConfig::assertAbsent('elgibor-solution/laravel-accounting', 'accounting', [
            'route.enabled' => ['moved to routes.enabled', config('accounting.routes.enabled')],
            'route.prefix' => ['moved to routes.prefix', 'api/accounting'],
            'route.middleware' => ['moved to routes.middleware', ['api', 'auth:api']],
            'route.authorize' => ['moved to routes.authorize', config('accounting.routes.authorize')],
            'tenancy.gate' => ['removed; define the elgibor.tenant-access Gate (receives the tenant key string) instead', 'accounting-tenant-access'],
            'tenancy.require_gate' => ['removed; without the elgibor.tenant-access Gate the user attribute ELGIBOR_TENANT_USER_ATTRIBUTE must equal the tenant key', true],
        ], [
            'ACCOUNTING_TENANCY_REQUIRE_GATE' => 'removed (see tenancy.require_gate); delete it',
        ]);

        $this->registerAccountingExceptionRendering();

        // 5.1 G5b: posting a journal (draft -> posted) writes its AR/AP open items in the same transaction.
        $this->app['events']->listen('eloquent.updated: '.Models\JournalEntry::class, function (Models\JournalEntry $journal) {
            if ($journal->getRawOriginal('status') === Enums\JournalStatus::DRAFT->value && $journal->status === Enums\JournalStatus::POSTED) {
                $this->app->make(Services\Subledger\OpenItemService::class)->syncJournal($journal);
            }
        });

        // Fixed assets (5.1), inside the reversal transaction (a refusal cancels the reversal): a reversed depreciation
        // journal frees its periods, a reversed disposal reactivates the asset.
        Models\JournalEntry::updated(function (Models\JournalEntry $journal) {
            if ($journal->getRawOriginal('status') === Enums\JournalStatus::POSTED->value && $journal->status === Enums\JournalStatus::REVERSED) {
                $this->app->make(Services\FixedAssetService::class)->journalReversed($journal);
            }
        });

        // 5.2 G7a: a posted or reversed journal invalidates that tenant's cached combined-report results.
        $this->app['events']->listen([Events\JournalPosted::class, Events\JournalReversed::class], function (Events\JournalPosted|Events\JournalReversed $event) {
            if ((int) config('accounting.consolidation.cache_ttl')) {
                $this->app->make(Services\ConsolidatedStatementService::class)->forget($event->tenantId);
            }
        });
        // Account (name, code, type) and role-mapping edits change row labels and matching.
        $this->app['events']->listen([
            'eloquent.saved: '.Models\Account::class, 'eloquent.deleted: '.Models\Account::class,
            'eloquent.saved: '.Models\AccountRole::class, 'eloquent.deleted: '.Models\AccountRole::class,
        ], function (\Illuminate\Database\Eloquent\Model $model) {
            if ((int) config('accounting.consolidation.cache_ttl')) {
                $this->app->make(Services\ConsolidatedStatementService::class)->forgetFor($model);
            }
        });

        // User-visible strings: Indonesian by default (lang/id), English in lang/en.
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'accounting');

        // Load routes
        $this->loadRoutesFrom(__DIR__.'/../routes/api.php');

        // Load migrations
        if ($this->app->runningInConsole()) {
            $this->commands([
                Console\CloseYearCommand::class,
                Console\CloseMonthCommand::class,
                Console\InstallCommand::class,
                Console\RebuildBalancesCommand::class,
                Console\SeedCoaCommand::class,
                Console\MigrateCoaCommand::class,
                Console\ImportCoaCommand::class,
                Console\MapRolesCommand::class,
                Console\RolesTemplateCommand::class,
                Console\DoctorCommand::class,
                Console\OpeningBalanceCommand::class,
                Console\ImportLegacyCommand::class,
                Console\BackfillOpenItemsCommand::class,
                Console\DepreciateCommand::class,
                Console\FxRevalueCommand::class,
                Console\CoretaxExportCommand::class,
                Console\ExportReportCommand::class,
                Console\CloseRunCommand::class,
            ]);

            if (config('accounting.migrations.autoload', true)) {
                $this->loadMigrationsFrom(__DIR__.'/../database/migrations/accounting');
            }

            // Publish configuration
            $this->publishes([
                __DIR__.'/../config/accounting.php' => config_path('accounting.php'),
            ], 'accounting-config');

            $this->publishes([
                __DIR__.'/../lang' => $this->app->langPath('vendor/accounting'),
            ], 'accounting-lang');

            // Publish migrations
            $this->publishes([
                __DIR__.'/../database/migrations/accounting/' => database_path('migrations/accounting'),
            ], 'accounting-migrations');
        }
    }

    protected function registerAccountingExceptionRendering(): void
    {
        // Typed as the contract: the concrete handler differs per app (and per analysis environment).
        /** @var \Illuminate\Contracts\Debug\ExceptionHandler $handler */
        $handler = $this->app->make(\Illuminate\Contracts\Debug\ExceptionHandler::class);
        $responder = $this->app->make(AccountingExceptionResponder::class);

        if (method_exists($handler, 'renderable')) {
            $handler->renderable(function (\Throwable $e, \Illuminate\Http\Request $request) use ($responder) {
                return $responder->render($request, $e);
            });
        }
    }
}
