<?php

use ESolution\LaravelAccounting\Http\Controllers\Api\AccountCategoryController;
use ESolution\LaravelAccounting\Http\Controllers\Api\AccountController;
use ESolution\LaravelAccounting\Http\Controllers\Api\AccountRoleController;
use ESolution\LaravelAccounting\Http\Controllers\Api\AuditLogController;
use ESolution\LaravelAccounting\Http\Controllers\Api\BankReconciliationController;
use ESolution\LaravelAccounting\Http\Controllers\Api\BudgetController;
use ESolution\LaravelAccounting\Http\Controllers\Api\ClosingRunController;
use ESolution\LaravelAccounting\Http\Controllers\Api\ConsolidatedReportController;
use ESolution\LaravelAccounting\Http\Controllers\Api\ExchangeRateController;
use ESolution\LaravelAccounting\Http\Controllers\Api\FxRevaluationController;
use ESolution\LaravelAccounting\Http\Controllers\Api\CoretaxExportController;
use ESolution\LaravelAccounting\Http\Controllers\Api\FiscalYearController;
use ESolution\LaravelAccounting\Http\Controllers\Api\FixedAssetCategoryController;
use ESolution\LaravelAccounting\Http\Controllers\Api\FixedAssetController;
use ESolution\LaravelAccounting\Http\Controllers\Api\JournalController;
use ESolution\LaravelAccounting\Http\Controllers\Api\OpeningBalanceController;
use ESolution\LaravelAccounting\Http\Controllers\Api\PeriodController;
use ESolution\LaravelAccounting\Http\Controllers\Api\ReportController;
use ESolution\LaravelAccounting\Http\Controllers\Api\ServiceController;
use ESolution\LaravelAccounting\Http\Controllers\Api\StatementController;
use ESolution\LaravelAccounting\Http\Controllers\Api\SubledgerController;
use ESolution\LaravelAccounting\Http\Controllers\Api\TaxCodeController;
use ESolution\LaravelAccounting\Http\Controllers\Api\TaxReportController;
use ElgiborSolution\Support\Http\PackageRoutes;
use Illuminate\Support\Facades\Route;

// `can:<ability>` middleware for a permission key from config('accounting.permissions').
$can = function (string $key): array {
    if (! config('accounting.routes.authorize', true)) {
        return [];
    }

    $ability = config("accounting.permissions.{$key}");

    // Fail closed: a missing/empty permission name must not leave the route unguarded.
    return ['can:'.(is_string($ability) && $ability !== '' ? $ability : 'accounting-unconfigured-permission')];
};

$defineRoutes = function (bool $tenant) use ($can) {
    $prefix = $tenant ? '{tenantId}/' : '';
    $name = fn (string $route) => ($tenant ? 'tenant.' : '').$route;

    // CRUD resources: URI => [controller, permission resource]
    $resources = [
        'categories' => AccountCategoryController::class,
        'accounts' => AccountController::class,
        'services' => ServiceController::class,
    ];

    foreach ($resources as $resource => $controller) {
        Route::get($prefix.$resource, [$controller, 'index'])->name($name("{$resource}.index"))->middleware($can("{$resource}.view"));
        Route::post($prefix.$resource, [$controller, 'store'])->name($name("{$resource}.store"))->middleware($can("{$resource}.create"));
        Route::get($prefix.$resource.'/{'.$resource.'}', [$controller, 'show'])->name($name("{$resource}.show"))->middleware($can("{$resource}.view"));
        Route::match(['put', 'patch'], $prefix.$resource.'/{'.$resource.'}', [$controller, 'update'])->name($name("{$resource}.update"))->middleware($can("{$resource}.edit"));
        Route::delete($prefix.$resource.'/{'.$resource.'}', [$controller, 'destroy'])->name($name("{$resource}.destroy"))->middleware($can("{$resource}.delete"));
        Route::patch($prefix.$resource.'/{id}/toggle-status', [$controller, 'toggleStatus'])->middleware($can("{$resource}.edit"));
    }

    // Journals
    Route::post($prefix.'journals', [JournalController::class, 'store'])->name($name('journals.store'))->middleware($can('journals.create'));
    Route::post($prefix.'journals/mapped', [JournalController::class, 'storeMapped'])->name($name('journals.store-mapped'))->middleware($can('journals.create'));
    Route::get($prefix.'journals', [JournalController::class, 'index'])->name($name('journals.index'))->middleware($can('journals.view'));
    Route::get($prefix.'journals/{id}', [JournalController::class, 'show'])->name($name('journals.show'))->middleware($can('journals.view'));
    Route::match(['put', 'patch'], $prefix.'journals/{id}', [JournalController::class, 'update'])->name($name('journals.update'))->middleware($can('journals.edit'));
    Route::delete($prefix.'journals/{id}', [JournalController::class, 'destroy'])->name($name('journals.destroy'))->middleware($can('journals.delete'));
    Route::post($prefix.'journals/{id}/post', [JournalController::class, 'post'])->name($name('journals.post'))->middleware($can('journals.post'));
    Route::post($prefix.'journals/{id}/reverse', [JournalController::class, 'reverse'])->name($name('journals.reverse'))->middleware($can('journals.reverse'));

    // Opening balances (saldo awal, 5.0 G4)
    Route::post($prefix.'opening-balances', [OpeningBalanceController::class, 'store'])->name($name('opening-balances.store'))->middleware($can('opening_balances.create'));

    // Fixed assets (5.1 G5a): categories, register, monthly depreciation run, disposal, Daftar Aset Tetap
    Route::get($prefix.'fixed-asset-categories', [FixedAssetCategoryController::class, 'index'])->name($name('fixed-asset-categories.index'))->middleware($can('fixed_assets.view'));
    Route::post($prefix.'fixed-asset-categories', [FixedAssetCategoryController::class, 'store'])->name($name('fixed-asset-categories.store'))->middleware($can('fixed_assets.create'));
    Route::get($prefix.'fixed-asset-categories/{id}', [FixedAssetCategoryController::class, 'show'])->name($name('fixed-asset-categories.show'))->middleware($can('fixed_assets.view'));
    Route::match(['put', 'patch'], $prefix.'fixed-asset-categories/{id}', [FixedAssetCategoryController::class, 'update'])->name($name('fixed-asset-categories.update'))->middleware($can('fixed_assets.edit'));
    Route::delete($prefix.'fixed-asset-categories/{id}', [FixedAssetCategoryController::class, 'destroy'])->name($name('fixed-asset-categories.destroy'))->middleware($can('fixed_assets.delete'));
    Route::get($prefix.'fixed-assets/register', [FixedAssetController::class, 'register'])->name($name('fixed-assets.register'))->middleware($can('fixed_assets.view'));
    Route::post($prefix.'fixed-assets/depreciate', [FixedAssetController::class, 'depreciate'])->name($name('fixed-assets.depreciate'))->middleware($can('fixed_assets.depreciate'));
    Route::get($prefix.'fixed-assets', [FixedAssetController::class, 'index'])->name($name('fixed-assets.index'))->middleware($can('fixed_assets.view'));
    Route::post($prefix.'fixed-assets', [FixedAssetController::class, 'store'])->name($name('fixed-assets.store'))->middleware($can('fixed_assets.create'));
    Route::get($prefix.'fixed-assets/{id}', [FixedAssetController::class, 'show'])->name($name('fixed-assets.show'))->middleware($can('fixed_assets.view'));
    Route::match(['put', 'patch'], $prefix.'fixed-assets/{id}', [FixedAssetController::class, 'update'])->name($name('fixed-assets.update'))->middleware($can('fixed_assets.edit'));
    Route::delete($prefix.'fixed-assets/{id}', [FixedAssetController::class, 'destroy'])->name($name('fixed-assets.destroy'))->middleware($can('fixed_assets.delete'));
    Route::post($prefix.'fixed-assets/{id}/dispose', [FixedAssetController::class, 'dispose'])->name($name('fixed-assets.dispose'))->middleware($can('fixed_assets.dispose'));

    // Fiscal periods (months)
    Route::get($prefix.'periods', [PeriodController::class, 'index'])->name($name('periods.index'))->middleware($can('periods.view'));
    Route::post($prefix.'periods/{year}/{month}/close', [PeriodController::class, 'close'])->name($name('periods.close'))->middleware($can('periods.close'));
    Route::post($prefix.'periods/{year}/{month}/reopen', [PeriodController::class, 'reopen'])->name($name('periods.reopen'))->middleware($can('periods.reopen'));
    Route::get($prefix.'periods/reopen-history', [PeriodController::class, 'reopenHistory'])->name($name('periods.reopen-history'))->middleware($can('periods.view'));

    // Closing runs (5.2): close a month across tenants; central only (no {tenantId} variant)
    if (! $tenant) {
        Route::get('closing-runs', [ClosingRunController::class, 'index'])->name('closing-runs.index')->middleware($can('closing_runs.view'));
        Route::post('closing-runs', [ClosingRunController::class, 'store'])->name('closing-runs.store')->middleware($can('closing_runs.create'));
        Route::get('closing-runs/{id}', [ClosingRunController::class, 'show'])->name('closing-runs.show')->middleware($can('closing_runs.view'));
        Route::post('closing-runs/{id}/retry', [ClosingRunController::class, 'retry'])->name('closing-runs.retry')->middleware($can('closing_runs.retry'));
        Route::post('closing-runs/{id}/cancel', [ClosingRunController::class, 'cancel'])->name('closing-runs.cancel')->middleware($can('closing_runs.create'));
    }

    // Audit trail
    Route::get($prefix.'audit-logs', [AuditLogController::class, 'index'])->name($name('audit-logs.index'))->middleware($can('audit_logs.view'));

    // Fiscal years
    Route::post($prefix.'periods/{year}/close-year', [FiscalYearController::class, 'close'])->name($name('periods.close-year'))->middleware($can('periods.close_year'));
    Route::post($prefix.'periods/{year}/reopen-year', [FiscalYearController::class, 'reopen'])->name($name('periods.reopen-year'))->middleware($can('periods.reopen_year'));

    // Reports
    Route::prefix($prefix.'reports')->middleware($can('reports.view'))->group(function () use ($name) {
        Route::get('general-ledger', [ReportController::class, 'generalLedger'])->name($name('reports.general-ledger'));
        Route::get('trial-balance', [ReportController::class, 'trialBalance'])->name($name('reports.trial-balance'));
        Route::get('profit-loss', [ReportController::class, 'profitLoss'])->name($name('reports.profit-loss'));
        Route::get('balance-sheet', [ReportController::class, 'balanceSheet'])->name($name('reports.balance-sheet'));
        Route::get('cash-flow', [ReportController::class, 'cashFlow'])->name($name('reports.cash-flow'));
    });

    // SAK statements (5.0); format=csv additionally checks reports.export in the controller
    Route::prefix($prefix.'statements')->middleware($can('reports.view'))->group(function () use ($name) {
        Route::get('/', [StatementController::class, 'index'])->name($name('statements.index'));
        Route::get('financial-position', [StatementController::class, 'financialPosition'])->name($name('statements.financial-position'));
        Route::get('profit-or-loss', [StatementController::class, 'profitOrLoss'])->name($name('statements.profit-or-loss'));
        Route::get('changes-in-equity', [StatementController::class, 'changesInEquity'])->name($name('statements.changes-in-equity'));
        Route::get('cash-flow', [StatementController::class, 'cashFlow'])->name($name('statements.cash-flow'));
        Route::get('trial-balance', [StatementController::class, 'trialBalance'])->name($name('statements.trial-balance'));
        Route::get('general-ledger', [StatementController::class, 'generalLedger'])->name($name('statements.general-ledger'));
        Route::get('general-journal', [StatementController::class, 'generalJournal'])->name($name('statements.general-journal'));
        Route::get('category-tree', [StatementController::class, 'categoryTree'])->name($name('statements.category-tree')); // 5.4
    });

    // Account roles (Pemetaan Akun)
    Route::get($prefix.'account-roles', [AccountRoleController::class, 'index'])->name($name('account-roles.index'))->middleware($can('roles.view'));
    Route::put($prefix.'account-roles/{role}', [AccountRoleController::class, 'update'])->name($name('account-roles.update'))->middleware($can('roles.edit'));

    // Tax (5.0 G3): date-effective tax codes and tax reports; format=csv additionally checks tax_reports.export
    Route::get($prefix.'tax-codes', [TaxCodeController::class, 'index'])->name($name('tax-codes.index'))->middleware($can('tax_codes.view'));
    Route::post($prefix.'tax-codes', [TaxCodeController::class, 'store'])->name($name('tax-codes.store'))->middleware($can('tax_codes.create'));
    Route::get($prefix.'tax-codes/{id}', [TaxCodeController::class, 'show'])->name($name('tax-codes.show'))->middleware($can('tax_codes.view'));
    Route::match(['put', 'patch'], $prefix.'tax-codes/{id}', [TaxCodeController::class, 'update'])->name($name('tax-codes.update'))->middleware($can('tax_codes.edit'));
    Route::prefix($prefix.'tax/reports')->middleware($can('tax_reports.view'))->group(function () use ($name) {
        Route::get('ppn-masa', [TaxReportController::class, 'ppnMasa'])->name($name('tax.reports.ppn-masa'));
        Route::get('pph-masa', [TaxReportController::class, 'pphMasa'])->name($name('tax.reports.pph-masa'));
        Route::get('bupot', [TaxReportController::class, 'bupotRegister'])->name($name('tax.reports.bupot'));
        Route::get('fiscal-reconciliation', [TaxReportController::class, 'fiscalReconciliation'])->name($name('tax.reports.fiscal-reconciliation'));
        Route::get('calendar', [TaxReportController::class, 'calendar'])->name($name('tax.reports.calendar'));
    });

    // AR/AP subledger (5.1 G5b): aging, Kartu Piutang/Utang, open items, allocations; format=csv also checks reports.export
    Route::get($prefix.'receivables/aging', [SubledgerController::class, 'receivableAging'])->name($name('receivables.aging'))->middleware($can('receivables.view'));
    Route::get($prefix.'receivables/statement', [SubledgerController::class, 'receivableStatement'])->name($name('receivables.statement'))->middleware($can('receivables.view'));
    Route::get($prefix.'receivables/open-items', [SubledgerController::class, 'receivableItems'])->name($name('receivables.open-items'))->middleware($can('receivables.view'));
    Route::get($prefix.'payables/aging', [SubledgerController::class, 'payableAging'])->name($name('payables.aging'))->middleware($can('payables.view'));
    Route::get($prefix.'payables/statement', [SubledgerController::class, 'payableStatement'])->name($name('payables.statement'))->middleware($can('payables.view'));
    Route::get($prefix.'payables/open-items', [SubledgerController::class, 'payableItems'])->name($name('payables.open-items'))->middleware($can('payables.view'));
    Route::post($prefix.'open-items/allocations', [SubledgerController::class, 'allocate'])->name($name('open-items.allocate'))->middleware($can('open_items.allocate'));
    Route::post($prefix.'open-items/allocations/{id}/release', [SubledgerController::class, 'release'])->name($name('open-items.release'))->middleware($can('open_items.allocate'));
    Route::patch($prefix.'open-items/{id}', [SubledgerController::class, 'updateItem'])->name($name('open-items.update'))->middleware($can('open_items.allocate'));

    // Bank reconciliation (5.1 G5b)
    Route::get($prefix.'bank-reconciliations', [BankReconciliationController::class, 'index'])->name($name('bank-reconciliations.index'))->middleware($can('bank_reconciliations.view'));
    Route::post($prefix.'bank-reconciliations', [BankReconciliationController::class, 'store'])->name($name('bank-reconciliations.store'))->middleware($can('bank_reconciliations.create'));
    Route::get($prefix.'bank-reconciliations/{id}', [BankReconciliationController::class, 'show'])->name($name('bank-reconciliations.show'))->middleware($can('bank_reconciliations.view'));
    Route::get($prefix.'bank-reconciliations/{id}/report', [BankReconciliationController::class, 'report'])->name($name('bank-reconciliations.report'))->middleware($can('bank_reconciliations.view'));
    Route::patch($prefix.'bank-reconciliations/{id}', [BankReconciliationController::class, 'update'])->name($name('bank-reconciliations.update'))->middleware($can('bank_reconciliations.update')); // 5.4
    Route::put($prefix.'bank-reconciliations/{id}/statement-lines/{lineId}', [BankReconciliationController::class, 'updateLine'])->name($name('bank-reconciliations.lines.update'))->middleware($can('bank_reconciliations.update')); // 5.4
    Route::delete($prefix.'bank-reconciliations/{id}/statement-lines/{lineId}', [BankReconciliationController::class, 'deleteLine'])->name($name('bank-reconciliations.lines.destroy'))->middleware($can('bank_reconciliations.update')); // 5.4
    Route::post($prefix.'bank-reconciliations/{id}/statement-lines', [BankReconciliationController::class, 'import'])->name($name('bank-reconciliations.import'))->middleware($can('bank_reconciliations.create'));
    Route::post($prefix.'bank-reconciliations/{id}/auto-match', [BankReconciliationController::class, 'autoMatch'])->name($name('bank-reconciliations.auto-match'))->middleware($can('bank_reconciliations.match'));
    Route::post($prefix.'bank-reconciliations/{id}/matches', [BankReconciliationController::class, 'match'])->name($name('bank-reconciliations.match'))->middleware($can('bank_reconciliations.match'));
    Route::delete($prefix.'bank-reconciliations/{id}/matches/{matchId}', [BankReconciliationController::class, 'unmatch'])->name($name('bank-reconciliations.unmatch'))->middleware($can('bank_reconciliations.match'));
    Route::post($prefix.'bank-reconciliations/{id}/adjustments', [BankReconciliationController::class, 'adjust'])->name($name('bank-reconciliations.adjust'))->middleware([...$can('bank_reconciliations.match'), ...$can('journals.create')]);
    Route::post($prefix.'bank-reconciliations/{id}/close', [BankReconciliationController::class, 'close'])->name($name('bank-reconciliations.close'))->middleware($can('bank_reconciliations.close'));
    Route::post($prefix.'bank-reconciliations/{id}/reopen', [BankReconciliationController::class, 'reopen'])->name($name('bank-reconciliations.reopen'))->middleware($can('bank_reconciliations.reopen'));
    // Budgets (Anggaran, 5.1 G5c)
    Route::get($prefix.'budgets', [BudgetController::class, 'index'])->name($name('budgets.index'))->middleware($can('budgets.view'));
    Route::post($prefix.'budgets', [BudgetController::class, 'store'])->name($name('budgets.store'))->middleware($can('budgets.create'));
    Route::post($prefix.'budgets/copy', [BudgetController::class, 'copy'])->name($name('budgets.copy'))->middleware($can('budgets.create'));
    Route::get($prefix.'budgets/{id}', [BudgetController::class, 'show'])->name($name('budgets.show'))->middleware($can('budgets.view'));
    Route::match(['put', 'patch'], $prefix.'budgets/{id}', [BudgetController::class, 'update'])->name($name('budgets.update'))->middleware($can('budgets.edit'));
    Route::delete($prefix.'budgets/{id}', [BudgetController::class, 'destroy'])->name($name('budgets.destroy'))->middleware($can('budgets.delete'));
    Route::put($prefix.'budgets/{id}/lines', [BudgetController::class, 'lines'])->name($name('budgets.lines'))->middleware($can('budgets.edit'));
    Route::post($prefix.'budgets/{id}/import', [BudgetController::class, 'import'])->name($name('budgets.import'))->middleware($can('budgets.edit'));
    Route::get($prefix.'budgets/{id}/export', [BudgetController::class, 'export'])->name($name('budgets.export'))->middleware($can('budgets.view'));
    Route::post($prefix.'budgets/{id}/approve', [BudgetController::class, 'approve'])->name($name('budgets.approve'))->middleware($can('budgets.approve'));
    Route::post($prefix.'budgets/{id}/lock', [BudgetController::class, 'lock'])->name($name('budgets.lock'))->middleware($can('budgets.approve'));
    Route::get($prefix.'budgets/{id}/report', [BudgetController::class, 'report'])->name($name('budgets.report'))->middleware($can('budgets.view'));

    // Exchange rates and FX revaluation (5.1 G5c)
    Route::get($prefix.'exchange-rates', [ExchangeRateController::class, 'index'])->name($name('exchange-rates.index'))->middleware($can('exchange_rates.view'));
    Route::get($prefix.'exchange-rates/lookup', [ExchangeRateController::class, 'lookup'])->name($name('exchange-rates.lookup'))->middleware($can('exchange_rates.view'));
    Route::post($prefix.'exchange-rates', [ExchangeRateController::class, 'store'])->name($name('exchange-rates.store'))->middleware($can('exchange_rates.create'));
    Route::match(['put', 'patch'], $prefix.'exchange-rates/{id}', [ExchangeRateController::class, 'update'])->name($name('exchange-rates.update'))->middleware($can('exchange_rates.edit'));
    Route::delete($prefix.'exchange-rates/{id}', [ExchangeRateController::class, 'destroy'])->name($name('exchange-rates.destroy'))->middleware($can('exchange_rates.delete'));
    Route::post($prefix.'fx/revaluations', [FxRevaluationController::class, 'store'])->name($name('fx.revaluations.store'))->middleware($can('fx.revalue'));
    // Coretax import XML (5.1 G5d): e-Faktur keluaran, e-Bupot BPPU / BP21 / BPMP
    Route::get($prefix.'tax/exports/coretax/{form}', [CoretaxExportController::class, 'show'])->name($name('tax.exports.coretax'))
        ->whereIn('form', ['efaktur', 'bppu', 'bp21', 'bpmp'])->middleware($can('tax_reports.export'));
};

// Combined (cross-tenant) reports, 5.2 G7a: central only (no {tenantId}/ variant); tenants via ConsolidationScope.
$defineCombinedRoutes = function () use ($can) {
    Route::middleware($can('consolidated_reports.view'))->group(function () {
        Route::get('consolidated/tenants', [ConsolidatedReportController::class, 'tenants'])->name('consolidated.tenants');
        Route::get('consolidated/financial-position', [ConsolidatedReportController::class, 'financialPosition'])->name('consolidated.financial-position');
        Route::get('consolidated/profit-or-loss', [ConsolidatedReportController::class, 'profitOrLoss'])->name('consolidated.profit-or-loss');
        Route::get('consolidated/trial-balance', [ConsolidatedReportController::class, 'trialBalance'])->name('consolidated.trial-balance');
        Route::get('summary/profit-or-loss', [ConsolidatedReportController::class, 'summary'])->name('summary.profit-or-loss');
        Route::get('summary/profit-or-loss/{tenant}', [ConsolidatedReportController::class, 'summaryDetail'])->name('summary.profit-or-loss.show');
        Route::get('summary/account-breakdown', [ConsolidatedReportController::class, 'accountBreakdown'])->name('summary.account-breakdown');
    });
};

// routes.enabled / routes.prefix are read by PackageRoutes; the exceptions middleware is always appended.
PackageRoutes::api('accounting', function () use ($defineRoutes, $defineCombinedRoutes) {
    $defineRoutes(false);
    $defineRoutes(true);
    $defineCombinedRoutes();
}, [
    'middleware' => array_values(array_unique(array_merge(
        (array) config('accounting.routes.middleware', ['api', 'auth:api']),
        ['accounting.api.exceptions']
    ))),
]);
