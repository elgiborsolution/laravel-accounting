<?php

use ESolution\LaravelAccounting\Http\Controllers\Api\AccountCategoryController;
use ESolution\LaravelAccounting\Http\Controllers\Api\AccountController;
use ESolution\LaravelAccounting\Http\Controllers\Api\FiscalYearController;
use ESolution\LaravelAccounting\Http\Controllers\Api\JournalController;
use ESolution\LaravelAccounting\Http\Controllers\Api\ReportController;
use ESolution\LaravelAccounting\Http\Controllers\Api\ServiceController;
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
    Route::get($prefix.'journals', [JournalController::class, 'index'])->name($name('journals.index'))->middleware($can('journals.view'));
    Route::get($prefix.'journals/{id}', [JournalController::class, 'show'])->name($name('journals.show'))->middleware($can('journals.view'));
    Route::post($prefix.'journals/{id}/reverse', [JournalController::class, 'reverse'])->name($name('journals.reverse'))->middleware($can('journals.reverse'));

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
};

// routes.enabled / routes.prefix are read by PackageRoutes; the exceptions middleware is always appended.
PackageRoutes::api('accounting', function () use ($defineRoutes) {
    $defineRoutes(false);
    $defineRoutes(true);
}, [
    'middleware' => array_values(array_unique(array_merge(
        (array) config('accounting.routes.middleware', ['api', 'auth:api']),
        ['accounting.api.exceptions']
    ))),
]);
