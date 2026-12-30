<?php

namespace ESolution\LaravelAccounting\Console;

use ESolution\LaravelAccounting\Console\Concerns\RunsForTenant;
use ESolution\LaravelAccounting\Contracts\LegacyChartSource;
use ESolution\LaravelAccounting\Services\ChartImportService;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * 5.2: adopt an existing chart of accounts with its own codes (after `accounting:install --chart=none`).
 * Exit 1 when any row is invalid (nothing is written then). See docs/coa.md "Bring your own chart".
 */
class ImportCoaCommand extends Command
{
    use RunsForTenant;

    protected $signature = 'accounting:coa:import
        {source : A CSV file (code, name, account_type, parent_code, ...) or a LegacyChartSource class}
        {--format=csv : Format of a file source (csv)}
        {--update : Also update accounts whose code already exists (default: insert missing only)}
        {--suggest-names : List every name that uses a legacy term, with the SAK name to use}
        {--rename-legacy-terms : Write the suggested SAK names instead of the imported ones}
        {--dry-run : Validate and show the result, write nothing}
        {--tenant= : Tenant id (stancl/tenancy or column tenancy)}';

    protected $description = 'Import an existing chart of accounts (keeps your codes): validate all, upsert by code, never restate posted accounts.';

    public function handle(ChartImportService $importer): int
    {
        return $this->forTenant($this->option('tenant'), function () use ($importer) {
            try {
                $rows = $this->rows($importer, (string) $this->argument('source'));
            } catch (InvalidArgumentException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            $report = $importer->import($rows, [
                'update' => (bool) $this->option('update'),
                'dry_run' => (bool) $this->option('dry-run'),
                'rename_legacy_terms' => (bool) $this->option('rename-legacy-terms'),
            ]);

            foreach ($report['errors'] as $error) {
                $this->error($error);
            }
            foreach ($report['locked'] as $locked) {
                $this->warn(Trans::get('adoption.import.locked', ['code' => $locked['code'], 'fields' => implode(', ', $locked['fields'])]));
            }
            if ($report['naming'] !== []) {
                if ($this->option('suggest-names') || $this->option('rename-legacy-terms')) {
                    $this->table(['code', 'name', 'SAK'], array_map(fn ($n) => [$n['code'], $n['name'], $n['suggestion']], $report['naming']));
                }
                $this->warn(Trans::get('adoption.import.naming', ['count' => count($report['naming'])]));
            }
            $this->info(Trans::get('adoption.import.summary', [
                'created' => count($report['created']), 'updated' => count($report['updated']), 'unchanged' => count($report['unchanged']),
                'locked' => count($report['locked']), 'errors' => count($report['errors']),
            ]));

            if ($report['errors'] !== []) {
                $this->error(Trans::get('adoption.import.nothing_written'));

                return self::FAILURE;
            }
            $this->line(Trans::get($report['written'] ? 'adoption.import.next' : 'adoption.import.dry_run'));

            return self::SUCCESS;
        });
    }

    protected function rows(ChartImportService $importer, string $source): array
    {
        if (is_file($source)) {
            if (strtolower((string) $this->option('format')) !== 'csv') {
                throw new InvalidArgumentException(Trans::get('adoption.import.format_unknown', ['format' => (string) $this->option('format')]));
            }

            return $importer->readCsv($source);
        }
        if (class_exists($source) && is_subclass_of($source, LegacyChartSource::class)) {
            return $importer->readSource(app($source));
        }

        throw new InvalidArgumentException(Trans::get('adoption.import.source_unknown', ['source' => $source]));
    }
}
