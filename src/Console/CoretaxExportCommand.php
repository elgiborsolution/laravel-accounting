<?php

namespace ESolution\LaravelAccounting\Console;

use ESolution\LaravelAccounting\Console\Concerns\RunsForTenant;
use ESolution\LaravelAccounting\Exceptions\AccountingException;
use ESolution\LaravelAccounting\Services\CoretaxExportService;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class CoretaxExportCommand extends Command
{
    use RunsForTenant;

    protected $signature = 'accounting:coretax:export
        {form : efaktur | bppu | bp21 | bpmp}
        {--masa= : Masa pajak (YYYY-MM)}
        {--entity= : Entity (legal entity / PT) id}
        {--branch= : Branch id}
        {--include-numbered : Also export lines that already have a faktur/bupot number from Coretax}
        {--part= : e-Faktur part (1000 faktur per file)}
        {--output= : File to write (default coretax-<form>-<masa>.xml in the current directory)}
        {--tenant= : Tenant id to run in (stancl/tenancy or column tenancy)}';

    protected $description = 'Write the Coretax import XML (e-Faktur keluaran, e-Bupot BPPU/BP21/BPMP) of a masa from the tax lines.';

    public function handle(CoretaxExportService $coretax): int
    {
        return $this->forTenant($this->option('tenant'), function () use ($coretax) {
            try {
                $export = $coretax->export((string) $this->argument('form'), (string) $this->option('masa'), [
                    'entity_id' => $this->option('entity'),
                    'branch_id' => $this->option('branch'),
                    'include_numbered' => (bool) $this->option('include-numbered'),
                    'part' => $this->option('part') !== null ? (int) $this->option('part') : null,
                ]);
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
            }

            $file = (string) ($this->option('output') ?: getcwd().DIRECTORY_SEPARATOR.$export['filename']);
            file_put_contents($file, $export['xml']);
            $this->info(Trans::get('exports.coretax.command.written', [
                'records' => $export['records'], 'form' => $export['form'], 'masa' => $export['masa'],
                'file' => $file, 'skipped' => $export['skipped'], 'parts' => $export['parts'],
            ]));

            return self::SUCCESS;
        });
    }
}
