<?php

namespace ESolution\LaravelAccounting\Console;

use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\LaravelAccounting\Console\Concerns\RunsForTenant;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Services\DoctorService;
use ESolution\LaravelAccounting\Support\AccountingTenancy;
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
        // Column mode without --tenant: check every tenant that has data instead of skipping their checks.
        if (AccountingTenancy::columnMode() && ($this->option('tenant') ?? '') === '' && ($tenants = $this->tenants()) !== []) {
            if ($this->option('json')) {
                $all = [];
                foreach ($tenants as $tenant) {
                    $all[$tenant] = app(TenantResolver::class)->runAs($tenant, fn () => $this->summary($doctor->run((bool) $this->option('deep'))));
                }
                $ok = collect($all)->every('ok');
                $this->line((string) json_encode(['ok' => $ok, 'errors' => collect($all)->sum('errors'), 'warnings' => collect($all)->sum('warnings'), 'tenants' => $all], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

                return $ok ? self::SUCCESS : self::FAILURE;
            }

            $code = self::SUCCESS;
            foreach ($tenants as $tenant) {
                $this->line(Trans::get('integration.doctor.tenant_header', ['tenant' => $tenant]));
                $code = max($code, (int) app(TenantResolver::class)->runAs($tenant, fn () => $this->report($doctor)));
            }

            return $code;
        }

        return $this->forTenant($this->option('tenant'), fn () => $this->report($doctor));
    }

    /** Tenant ids with accounts or journals (unscoped read of the tenant column). */
    protected function tenants(): array
    {
        $ids = [];
        foreach ([new Account, new JournalEntry] as $model) {
            if ($model->getConnection()->getSchemaBuilder()->hasColumn($model->getTable(), AccountingTenancy::COLUMN)) {
                $ids = array_merge($ids, $model->getConnection()->table($model->getTable())->where(AccountingTenancy::COLUMN, '!=', '')
                    ->distinct()->pluck(AccountingTenancy::COLUMN)->map(fn ($id) => (string) $id)->all());
            }
        }
        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }

    /** @return array{ok: bool, errors: int, warnings: int, checks: list<array>} */
    protected function summary(array $findings): array
    {
        $errors = count(array_filter($findings, fn ($f) => $f['severity'] === 'error'));

        return ['ok' => $errors === 0, 'errors' => $errors, 'warnings' => count(array_filter($findings, fn ($f) => $f['severity'] === 'warning')), 'checks' => $findings];
    }

    protected function report(DoctorService $doctor): int
    {
        $findings = $doctor->run((bool) $this->option('deep'));
        ['errors' => $errors, 'warnings' => $warnings] = $summary = $this->summary($findings);

        if ($this->option('json')) {
            $this->line((string) json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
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
    }
}
