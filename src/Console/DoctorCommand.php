<?php

namespace ESolution\LaravelAccounting\Console;

use ESolution\LaravelAccounting\Console\Concerns\RunsForTenant;
use ESolution\LaravelAccounting\Services\DoctorService;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Console\Command;

class DoctorCommand extends Command
{
    use RunsForTenant;

    protected $signature = 'accounting:doctor
        {--json : Print the findings as JSON}
        {--deep : Compare daily balances with journal lines over the whole ledger (default: last 3 months)}
        {--tenant= : Tenant id to check (stancl/tenancy or column tenancy)}';

    protected $description = 'Check the ledger setup (roles, mappings, periods, balances, guards, tax codes). Exit 1 on errors.';

    public function handle(DoctorService $doctor): int
    {
        return $this->forTenant($this->option('tenant'), function () use ($doctor) {
            $findings = $doctor->run((bool) $this->option('deep'));
            $errors = count(array_filter($findings, fn ($f) => $f['severity'] === 'error'));
            $warnings = count(array_filter($findings, fn ($f) => $f['severity'] === 'warning'));

            if ($this->option('json')) {
                $this->line((string) json_encode(['ok' => $errors === 0, 'errors' => $errors, 'warnings' => $warnings, 'checks' => $findings], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            } else {
                $this->table(['', 'Check', 'Status'], array_map(fn ($f) => [
                    match ($f['severity']) {
                        'ok' => '✔', 'warning' => '!', default => '✘'
                    },
                    $f['code'].' · '.$f['title'],
                    $f['severity'] === 'ok' ? $f['message'] : $f['message']."\n→ ".$f['hint'],
                ], $findings));
                $line = Trans::get('integration.doctor.summary', ['errors' => $errors, 'warnings' => $warnings]);
                $errors > 0 ? $this->error($line) : ($warnings > 0 ? $this->warn($line) : $this->info($line));
            }

            return $errors > 0 ? self::FAILURE : self::SUCCESS;
        });
    }
}
