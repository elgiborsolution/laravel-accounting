<?php

namespace ESolution\LaravelAccounting\Console;

use ESolution\LaravelAccounting\Console\Concerns\RunsForTenant;
use ESolution\LaravelAccounting\Enums\AccountType;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\AccountRole;
use ESolution\LaravelAccounting\Services\AccountRoleService;
use ESolution\LaravelAccounting\Services\ChartImportService;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * 5.2: map account roles in bulk from a CSV (role_key, account_code[, entity, branch]); the file of
 * `accounting:roles:template` works as is (extra columns are ignored, empty account_code rows skipped).
 * Every row is validated first; then all are assigned in one transaction through AccountRoleService::assign().
 */
class MapRolesCommand extends Command
{
    use RunsForTenant;

    protected $signature = 'accounting:roles:map
        {csv : CSV file with role_key, account_code and optional entity, branch columns}
        {--dry-run : Validate and report, write nothing}
        {--tenant= : Tenant id (stancl/tenancy or column tenancy)}';

    protected $description = 'Map account roles ("Pemetaan Akun") in bulk from a CSV; reports required roles still unmapped.';

    public function handle(AccountRoleService $roles): int
    {
        return $this->forTenant($this->option('tenant'), fn () => $this->map($roles));
    }

    protected function map(AccountRoleService $roles): int
    {
        $file = (string) $this->argument('csv');
        if (! is_file($file) || ($handle = fopen($file, 'r')) === false) {
            $this->error(Trans::get('adoption.import.file_missing', ['file' => $file]));

            return self::FAILURE;
        }
        $delimiter = ChartImportService::csvDelimiter($handle);
        $header = array_map(fn ($column) => strtolower(trim((string) $column, " \t\n\r\0\x0B\xEF\xBB\xBF")), (array) fgetcsv($handle, separator: $delimiter, escape: '\\'));
        if (array_diff(['role_key', 'account_code'], $header) !== []) {
            fclose($handle);
            $this->error(Trans::get('adoption.import.header_invalid', ['columns' => 'role_key, account_code']));

            return self::FAILURE;
        }

        $catalog = $roles->catalog();
        $plan = [];
        $errors = [];
        $seen = [];
        $line = 1;
        while (($values = fgetcsv($handle, separator: $delimiter, escape: '\\')) !== false) {
            $line++;
            if ($values === [null]) {
                continue;
            }
            // Undo RolesTemplateCommand::cell(): one leading ' before = + - @ tab CR is the formula-injection guard, not data.
            $data = array_combine($header, array_map(fn ($v) => preg_replace("/^'(?=[=+\\-@\t\r])/", '', trim((string) $v)), array_slice(array_pad($values, count($header), ''), 0, count($header))));
            $role = $data['role_key'];
            $code = $data['account_code'];
            if ($code === '') {
                continue; // template row left empty
            }
            $at = ['line' => $line, 'role' => $role, 'code' => $code];
            [$scopeType, $scopeId] = match (true) {
                ($data['entity'] ?? '') !== '' && ($data['branch'] ?? '') !== '' => [null, null],
                ($data['entity'] ?? '') !== '' => ['entity', $data['entity']],
                ($data['branch'] ?? '') !== '' => ['branch', $data['branch']],
                default => ['', ''],
            };

            if (! isset($catalog[$role])) {
                $errors[] = Trans::get('adoption.roles.unknown', $at);

                continue;
            }
            if ($scopeType === null) {
                $errors[] = Trans::get('adoption.roles.one_scope', $at);

                continue;
            }
            $key = $role.'|'.$scopeType.'|'.$scopeId;
            if (isset($seen[$key])) {
                $errors[] = Trans::get('adoption.roles.duplicate', $at + ['first' => $seen[$key]]);

                continue;
            }
            $seen[$key] = $line;

            $account = Account::query()->where('code', $code)->first();
            $element = AccountType::tryFrom((string) $account?->account_type)?->element();
            if (! $account) {
                $errors[] = Trans::get('adoption.roles.account_missing', $at);
            } elseif (! $account->status || ! $account->is_postable) {
                $errors[] = Trans::get('adoption.roles.account_not_postable', $at);
            } elseif ($element !== $catalog[$role]['type']) {
                $errors[] = Trans::get('adoption.roles.type_mismatch', $at + ['expected' => $catalog[$role]['type'], 'actual' => (string) ($account->account_type ?? '-')]);
            } else {
                $plan[] = [$role, (string) $account->id, $scopeType, $scopeId];
            }
        }
        fclose($handle);

        if ($errors === [] && ! $this->option('dry-run')) {
            try {
                DB::connection((new AccountRole)->getConnectionName())->transaction(function () use ($plan, $roles) {
                    foreach ($plan as [$role, $accountId, $scopeType, $scopeId]) {
                        $roles->assign($role, $accountId, $scopeType, $scopeId);
                    }
                });
            } catch (ValidationException $e) {
                $errors = collect($e->errors())->flatten()->all();
            }
        }

        foreach ($errors as $error) {
            $this->error($error);
        }

        $planned = array_map(fn ($p) => $p[0], array_filter($plan, fn ($p) => $p[2] === ''));
        $unmapped = array_values(array_filter($roles->missingRequired(), fn ($role) => ! ($this->option('dry-run') && in_array($role, $planned, true))));
        $this->info(Trans::get('adoption.roles.summary', ['mapped' => $errors === [] ? count($plan) : 0, 'errors' => count($errors)]));
        if ($unmapped !== []) {
            $this->warn(Trans::get('adoption.roles.required_unmapped', ['roles' => implode(', ', $unmapped)]));
        }
        if ($this->option('dry-run')) {
            $this->line(Trans::get('adoption.import.dry_run'));
        }

        return $errors === [] ? self::SUCCESS : self::FAILURE;
    }
}
