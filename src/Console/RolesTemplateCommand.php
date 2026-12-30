<?php

namespace ESolution\LaravelAccounting\Console;

use ESolution\LaravelAccounting\Console\Concerns\RunsForTenant;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Services\AccountRoleService;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Console\Command;

/**
 * 5.2: starter CSV for `accounting:roles:map`: every role with its expected account class, whether it is required
 * and its description (id/en); account_code is prefilled with the current default mapping.
 */
class RolesTemplateCommand extends Command
{
    use RunsForTenant;

    public const COLUMNS = ['role_key', 'account_code', 'entity', 'branch', 'expected_type', 'required', 'description_id', 'description_en'];

    protected $signature = 'accounting:roles:template
        {--output= : Write the CSV to this file (default: print it)}
        {--tenant= : Tenant id, to prefill the current mappings}';

    protected $description = 'Print a starter CSV of all account roles (expected class, required, description) for accounting:roles:map.';

    /** Spreadsheet formula injection: a cell starting with = + - @ tab or CR is prefixed with ' (OWASP CSV injection). */
    public static function cell(string $value): string
    {
        return $value !== '' && str_contains("=+-@\t\r", $value[0]) ? "'".$value : $value;
    }

    public function handle(AccountRoleService $roles): int
    {
        return $this->forTenant($this->option('tenant'), function () use ($roles) {
            $codes = Account::query()->pluck('code', 'id')->mapWithKeys(fn ($code, $id) => [(string) $id => (string) $code])->all();
            $output = $this->option('output');
            $handle = @fopen($output ?: 'php://temp', 'w+');
            if ($handle === false) {
                $this->error(Trans::get('adoption.import.file_missing', ['file' => (string) $output]));

                return self::FAILURE;
            }
            fputcsv($handle, self::COLUMNS, escape: '\\');
            foreach ($roles->mappings() as $row) {
                fputcsv($handle, array_map(self::cell(...), [
                    $row['role'], $row['account_id'] === null ? '' : ($codes[(string) $row['account_id']] ?? ''), '', '',
                    $row['type'], $row['required'] ? '1' : '0', $roles->label($row['role'], 'id'), $roles->label($row['role'], 'en'),
                ]), escape: '\\');
            }
            if (! $output) {
                rewind($handle);
                $this->output->write((string) stream_get_contents($handle));
            }
            fclose($handle);

            return self::SUCCESS;
        });
    }
}
