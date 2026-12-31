<?php

namespace ESolution\LaravelAccounting\Console;

use ESolution\LaravelAccounting\Console\Concerns\RunsForTenant;
use ESolution\LaravelAccounting\Exceptions\AccountingException;
use ESolution\LaravelAccounting\Http\Controllers\Api\StatementController;
use ESolution\LaravelAccounting\Http\Controllers\Api\TaxReportController;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * CLI twin of `?format=` on the statement and tax report endpoints (5.1 G5d, docs/exports.md): the same controller,
 * validation and rendering, without the HTTP permission check (console access is trusted, like the other commands).
 */
class ExportReportCommand extends Command
{
    use RunsForTenant;

    public const REPORTS = [
        'financial-position' => [StatementController::class, 'financialPosition'],
        'profit-or-loss' => [StatementController::class, 'profitOrLoss'],
        'changes-in-equity' => [StatementController::class, 'changesInEquity'],
        'cash-flow' => [StatementController::class, 'cashFlow'],
        'trial-balance' => [StatementController::class, 'trialBalance'],
        'general-ledger' => [StatementController::class, 'generalLedger'],
        'general-journal' => [StatementController::class, 'generalJournal'],
        'category-tree' => [StatementController::class, 'categoryTree'],
        'ppn-masa' => [TaxReportController::class, 'ppnMasa'],
        'pph-masa' => [TaxReportController::class, 'pphMasa'],
        'bupot' => [TaxReportController::class, 'bupotRegister'],
        'fiscal-reconciliation' => [TaxReportController::class, 'fiscalReconciliation'],
        'calendar' => [TaxReportController::class, 'calendar'],
    ];

    protected $signature = 'accounting:export
        {report : financial-position | profit-or-loss | changes-in-equity | cash-flow | trial-balance | general-ledger | general-journal | category-tree | ppn-masa | pph-masa | bupot | fiscal-reconciliation | calendar}
        {--format=xlsx : xlsx | pdf | csv}
        {--param=* : Endpoint parameter as key=value, e.g. --param=as_of=2026-12-31 --param=entity_id=PT1}
        {--output= : File to write (default <report>-<timestamp>.<format> in the current directory)}
        {--tenant= : Tenant id to run in (stancl/tenancy or column tenancy)}';

    protected $description = 'Export a SAK statement or tax report as XLSX, PDF or CSV (same parameters as the API endpoint).';

    public function handle(): int
    {
        $report = (string) $this->argument('report');
        $format = (string) $this->option('format');
        if (! isset(self::REPORTS[$report]) || ! in_array($format, ['xlsx', 'pdf', 'csv'], true)) {
            $this->error(Trans::get('exports.document.unknown_report', ['report' => $report.' / '.$format, 'allowed' => implode(', ', array_keys(self::REPORTS)).' (xlsx, pdf, csv)']));

            return self::FAILURE;
        }

        return $this->forTenant($this->option('tenant'), function () use ($report, $format) {
            $params = ['format' => $format];
            foreach ((array) $this->option('param') as $pair) {
                [$key, $value] = array_pad(explode('=', (string) $pair, 2), 2, '');
                $params[trim($key)] = $value;
            }
            $request = Request::create('/', 'GET', $params);
            $previousRequest = app('request');
            $previousAuthorize = config('accounting.routes.authorize');
            app()->instance('request', $request);
            config(['accounting.routes.authorize' => false]);

            try {
                [$controller, $method] = self::REPORTS[$report];
                $response = app($controller)->{$method}($request);
                ob_start();
                $response->sendContent();
                $content = (string) ob_get_clean();
            } catch (ValidationException $e) {
                foreach ($e->errors() as $messages) {
                    foreach ($messages as $message) {
                        $this->error($message);
                    }
                }

                return self::FAILURE;
            } catch (AccountingException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            } finally {
                config(['accounting.routes.authorize' => $previousAuthorize]);
                app()->instance('request', $previousRequest);
            }

            $file = (string) ($this->option('output') ?: getcwd().DIRECTORY_SEPARATOR.$report.'-'.now()->format('Ymd-His').'.'.$format);
            file_put_contents($file, $content);
            $this->info(Trans::get('exports.document.written', ['file' => $file]));

            return self::SUCCESS;
        });
    }
}
