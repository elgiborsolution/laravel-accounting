<?php

namespace ESolution\LaravelAccounting\Console;

use ESolution\LaravelAccounting\Console\Concerns\RunsForTenant;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Services\AccountRoleService;
use ESolution\LaravelAccounting\Support\Coa\AccountAttributes;
use ESolution\LaravelAccounting\Support\Coa\CoaTemplate;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Remap a legacy chart of accounts onto the 5.0 classification without renumbering:
 * per existing account code, copy the attributes of a template account (template_code) and/or map account
 * roles to it. CSV columns: account_code, template_code, roles (separated by ; or |), and optional explicit
 * attribute columns (account_type, normal_balance, is_contra, current_class, cash_flow_activity,
 * cash_flow_tag, expense_function, expense_nature, oci_recycle, fiscal_treatment, fiscal_line,
 * psak118_category). All rows are validated first, then applied in one transaction.
 */
class MigrateCoaCommand extends Command
{
    use RunsForTenant;

    protected $signature = 'accounting:coa:migrate
        {--map= : CSV mapping file (see docs/coa.md; 4.x seed: database/seeders/data/coa/legacy-4x-map.csv)}
        {--industry=} {--entity=} {--tier= : Template used to resolve template_code}
        {--dry-run : Validate and show the changes without writing}
        {--tenant= : Tenant id (stancl/tenancy) to run in}';

    protected $description = 'Remap legacy accounts to 5.0 template attributes and account roles (no renumbering).';

    public function handle(AccountRoleService $roles): int
    {
        return $this->forTenant($this->option('tenant'), fn () => $this->migrateInTenant($roles));
    }

    protected function migrateInTenant(AccountRoleService $roles): int
    {
        $file = (string) $this->option('map');
        if ($file === '' || ! is_file($file)) {
            $this->error(__('accounting::messages.migrate.file_missing', ['file' => $file]));

            return self::FAILURE;
        }

        try {
            $template = CoaTemplate::make(array_filter(['industry' => $this->option('industry'), 'entity' => $this->option('entity'), 'tier' => $this->option('tier')]));
            $plan = $this->plan($file, $template, $roles);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($plan['errors'] !== []) {
            foreach ($plan['errors'] as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $this->table(['account_code', 'name', 'account_type', 'cash_flow_tag', 'roles'], array_map(fn (array $row) => [
            $row['account']->code, $row['account']->name, $row['attributes']['account_type'] ?? $row['account']->account_type,
            $row['attributes']['cash_flow_tag'] ?? $row['account']->cash_flow_tag, implode(', ', $row['roles']),
        ], $plan['rows']));

        if ($this->option('dry-run')) {
            $this->info('Dry run: nothing written.');

            return self::SUCCESS;
        }

        try {
            DB::connection((new Account)->getConnectionName())->transaction(function () use ($plan, $roles) {
                foreach ($plan['rows'] as $row) {
                    if ($row['attributes'] !== []) {
                        // Explicit reclassification from the mapping file: allowed on accounts with postings (audited).
                        Account::withoutStructureLock(fn () => $row['account']->update($row['attributes']));
                    }
                    foreach ($row['roles'] as $role) {
                        $roles->assign($role, (string) $row['account']->id);
                    }
                }
            });
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->error($field.': '.implode(' ', $messages));
            }

            return self::FAILURE;
        }

        $this->info(count($plan['rows']).' accounts remapped.');

        return self::SUCCESS;
    }

    /** @return array{rows: list<array{account: Account, attributes: array, roles: list<string>}>, errors: list<string>} */
    protected function plan(string $file, CoaTemplate $template, AccountRoleService $roles): array
    {
        $handle = fopen($file, 'r');
        $header = array_map(fn ($column) => strtolower(trim((string) $column, " \t\n\r\0\x0B\xEF\xBB\xBF")), (array) fgetcsv($handle, escape: '\\'));
        $rows = [];
        $errors = [];

        if (! in_array('account_code', $header, true) || (! in_array('template_code', $header, true) && ! in_array('roles', $header, true))) {
            fclose($handle);

            return ['rows' => [], 'errors' => [__('accounting::messages.migrate.header_invalid')]];
        }

        $catalog = $roles->catalog();
        $explicit = array_intersect(CoaTemplate::ATTRIBUTES, $header);
        $line = 1;

        while (($values = fgetcsv($handle, escape: '\\')) !== false) {
            $line++;
            if ($values === [null]) {
                continue;
            }
            $data = array_combine($header, array_pad(array_map('trim', $values), count($header), ''));
            $account = Account::query()->where('code', $data['account_code'])->first();
            if (! $account) {
                $errors[] = __('accounting::messages.migrate.account_missing', ['line' => $line, 'code' => $data['account_code']]);

                continue;
            }

            $attributes = [];
            if (($data['template_code'] ?? '') !== '') {
                $templateAccount = $template->account($data['template_code']);
                if (! $templateAccount) {
                    $errors[] = __('accounting::messages.migrate.template_missing', ['line' => $line, 'code' => $data['template_code']]);

                    continue;
                }
                $attributes = $templateAccount['attributes'];
            }
            foreach ($explicit as $attribute) {
                if ($data[$attribute] !== '') {
                    $attributes[$attribute] = in_array($attribute, ['is_contra', 'oci_recycle'], true) ? filter_var($data[$attribute], FILTER_VALIDATE_BOOLEAN) : $data[$attribute];
                }
            }

            $rowRoles = array_values(array_filter(array_map('trim', preg_split('/[;|]/', (string) ($data['roles'] ?? '')))));
            foreach ($rowRoles as $role) {
                if (! isset($catalog[$role])) {
                    $errors[] = __('accounting::messages.migrate.role_unknown', ['line' => $line, 'role' => $role]);
                }
            }

            // Validate the resulting combination now, so a bad row fails before anything is written.
            $probe = (clone $account)->fill($attributes);
            try {
                AccountAttributes::apply($probe);
            } catch (ValidationException $e) {
                $errors[] = "Line {$line} ({$account->code}): ".collect($e->errors())->flatten()->implode(' ');
            }

            $rows[] = ['account' => $account, 'attributes' => $attributes, 'roles' => $rowRoles];
        }
        fclose($handle);

        return ['rows' => $rows, 'errors' => $errors];
    }
}
