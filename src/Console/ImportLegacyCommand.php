<?php

namespace ESolution\LaravelAccounting\Console;

use ESolution\LaravelAccounting\Console\Concerns\RunsForTenant;
use ESolution\LaravelAccounting\Contracts\LegacyJournalSource;
use ESolution\LaravelAccounting\Services\LegacyImportService;
use ESolution\LaravelAccounting\Support\Legacy\CsvLegacyJournalSource;
use ESolution\LaravelAccounting\Support\Legacy\QueryLegacyJournalSource;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class ImportLegacyCommand extends Command
{
    use RunsForTenant;

    protected $signature = 'accounting:import-legacy
        {source : A .csv file (one row per line), a name in accounting.legacy_sources, or a LegacyJournalSource class}
        {--map= : CSV mapping legacy account codes to package accounts (legacy_code, account_code)}
        {--from= : First journal date (YYYY-MM-DD)}
        {--to= : Last journal date (YYYY-MM-DD)}
        {--source-name= : Stable id of a CSV source (required for CSV; part of every idempotency key, so keep it when the file is renamed)}
        {--force : Also post legacy ids already imported under another source name (they stay reported as duplicates)}
        {--dry-run : Validate and report, write nothing}
        {--json : Print the full report as JSON}
        {--tenant= : Tenant id to run in (stancl/tenancy or column tenancy)}';

    protected $description = 'Import a legacy ledger: balanced journals once each (resumable), report unbalanced/unmapped, verify per period.';

    public function handle(LegacyImportService $importer): int
    {
        return $this->forTenant($this->option('tenant'), function () use ($importer) {
            try {
                if (! $this->option('map')) {
                    throw new InvalidArgumentException(Trans::get('integration.legacy.map_required'));
                }
                $source = $this->source((string) $this->argument('source'));
                $map = $importer->loadMap((string) $this->option('map'));
                $report = $importer->import($source, $map, $this->option('from'), $this->option('to'), (bool) $this->option('dry-run'), (bool) $this->option('force'));
            } catch (ValidationException $e) {
                collect($e->errors())->flatten()->each(fn ($message) => $this->error($message));

                return self::FAILURE;
            } catch (InvalidArgumentException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            $mismatched = array_values(array_filter($report['verification'], fn ($p) => ! $p['ok']));
            $this->print($report, $mismatched);

            return $report['unbalanced'] === [] && $report['unmapped'] === [] && $report['failed'] === [] && $mismatched === [] ? self::SUCCESS : self::FAILURE;
        });
    }

    protected function source(string $source): LegacyJournalSource
    {
        if (str_ends_with(strtolower($source), '.csv')) {
            $name = trim((string) $this->option('source-name'));
            if ($name === '' || strlen($name) > 40) {
                throw new InvalidArgumentException(Trans::get('integration.legacy.source_name_required'));
            }

            return new CsvLegacyJournalSource($source, $name);
        }
        if (is_array($config = config("accounting.legacy_sources.{$source}"))) {
            return new QueryLegacyJournalSource($source, $config);
        }
        if (class_exists($source) && is_subclass_of($source, LegacyJournalSource::class)) {
            return app($source);
        }

        throw new InvalidArgumentException(Trans::get('integration.legacy.source_unknown', ['source' => $source]));
    }

    protected function print(array $report, array $mismatched): void
    {
        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return;
        }

        $this->info(Trans::get('integration.legacy.'.($report['dry_run'] ? 'summary_dry_run' : 'summary'), [
            'source' => $report['source'], 'imported' => $report['imported'], 'existing' => $report['existing'],
            'unbalanced' => count($report['unbalanced']), 'unmapped' => count($report['unmapped']), 'failed' => count($report['failed']),
        ]));

        if ($report['unbalanced'] !== []) {
            $this->table(['legacy_id', 'date', 'debit', 'credit', 'difference'], array_slice($report['unbalanced'], 0, 50));
        }
        if ($report['unmapped'] !== []) {
            $this->table(['legacy_id', 'date', 'codes'], array_map(fn ($r) => [$r['legacy_id'], $r['date'], implode(', ', $r['codes'])], array_slice($report['unmapped'], 0, 50)));
        }
        if ($report['failed'] !== []) {
            $this->table(['legacy_id', 'date', 'message'], array_slice($report['failed'], 0, 50));
        }
        if ($report['duplicates'] !== []) {
            $this->warn(Trans::get('integration.legacy.duplicates', ['count' => count($report['duplicates'])]));
            $this->table(['legacy_id', 'date', 'source', 'posted'], array_map(fn ($r) => [$r['legacy_id'], $r['date'], $r['source'], $r['posted'] ? 'yes' : 'no'], array_slice($report['duplicates'], 0, 50)));
        }
        if ($report['last'] !== null && ! $report['dry_run']) {
            $this->line(Trans::get('integration.legacy.resume', ['id' => $report['last']['legacy_id'], 'date' => $report['last']['date']]));
        }

        $this->table(['period', 'legacy D', 'legacy K', 'package D', 'package K', 'status'], array_map(fn ($p) => [
            $p['period'], $p['legacy_debit'], $p['legacy_credit'], $p['package_debit'], $p['package_credit'],
            $p['ok'] ? 'OK' : implode("\n", array_merge(
                array_map(fn ($d) => "{$d['account_code']}: {$d['legacy']} vs {$d['package']}", $p['differences']),
                array_map(fn ($x) => "{$x['legacy_id']}: {$x['problem']}", $p['problems']),
            )),
        ], $report['verification']));

        $mismatched === []
            ? $this->info(Trans::get('integration.legacy.verification_ok'))
            : $this->warn(Trans::get('integration.legacy.verification_failed', ['count' => count($mismatched)]));
    }
}
