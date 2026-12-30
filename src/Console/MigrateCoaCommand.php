<?php

namespace ESolution\LaravelAccounting\Console;

use ESolution\LaravelAccounting\Console\Concerns\RunsForTenant;
use ESolution\LaravelAccounting\Enums\AccountType;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\AccountCategory;
use ESolution\LaravelAccounting\Services\AccountRoleService;
use ESolution\LaravelAccounting\Services\FxRevaluationService;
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
 * psak118_category). Optional `name` renames the account (audited; only when the current name equals the optional
 * `current_name` column, so customised or English names are kept). All rows are validated first, then applied in one
 * transaction. Roles of the template's TAX_* services that are still unmapped afterwards get their template account
 * inserted (insert-missing; never on a code already used by another account) and mapped. 4.x seed categories still
 * carrying a 4.x name 5.0 no longer uses (LEGACY_CATEGORY_NAMES) are renamed (audited; customised names are kept).
 */
class MigrateCoaCommand extends Command
{
    use RunsForTenant;

    /** 4.x seed category code => [4.x name (current_name guard), 5.0 name]; decision 3 terms. */
    public const LEGACY_CATEGORY_NAMES = [
        'LIABILITY' => ['Kewajiban', 'Liabilitas'],
        'CURRENT_LIABILITY' => ['Kewajiban Lancar', 'Liabilitas Lancar'],
        'LONG_TERM_LIABILITY' => ['Kewajiban Jangka Panjang', 'Liabilitas Jangka Panjang'],
        'COST_OF_GOODS_SOLD' => ['Harga Pokok Penjualan', 'Beban Pokok Penjualan'],
        'PREPAID_EXPENSE' => ['Beban Dibayar Dimuka', 'Beban Dibayar di Muka'],
    ];

    protected $signature = 'accounting:coa:migrate
        {--map= : CSV mapping file (see docs/coa.md; 4.x seed: database/seeders/data/coa/legacy-4x-map.csv, relative paths fall back to the package)}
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
        // A relative path resolves from the app; fall back to the package so the shipped maps work as documented.
        if ($file !== '' && ! is_file($file) && is_file(dirname(__DIR__, 2).'/'.$file)) {
            $file = dirname(__DIR__, 2).'/'.$file;
        }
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
            $row['account']->code, $row['name'] === null ? $row['account']->name : $row['account']->name.' → '.$row['name'],
            $row['attributes']['account_type'] ?? $row['account']->account_type,
            $row['attributes']['cash_flow_tag'] ?? $row['account']->cash_flow_tag, implode(', ', $row['roles']),
        ], $plan['rows']));
        foreach ($plan['inserts'] as $insert) {
            $this->line(__('accounting::coa_migrate.'.($insert['account'] ? 'reused' : 'inserted'), ['code' => $insert['account']->code ?? $insert['template']['code'], 'name' => $insert['account']->name ?? $insert['template']['name'], 'role' => $insert['role']]));
        }
        foreach ($plan['skipped'] as $skipped) {
            $this->warn(__('accounting::coa_migrate.code_taken', $skipped));
        }
        $categoryRenames = $this->categoryRenames();
        foreach ($categoryRenames as [$category, $name]) {
            $this->line(__('accounting::coa_migrate.category_renamed', ['code' => $category->category_code, 'from' => $category->category_name, 'to' => $name]));
        }

        if ($this->option('dry-run')) {
            $this->info('Dry run: nothing written.');

            return self::SUCCESS;
        }

        try {
            DB::connection((new Account)->getConnectionName())->transaction(function () use ($plan, $roles, $categoryRenames) {
                foreach ($categoryRenames as [$category, $name]) {
                    // Not a structural field: allowed on used categories, written to the audit log.
                    $category->update(['category_name' => $name]);
                }
                foreach ($plan['rows'] as $row) {
                    if ($row['attributes'] !== []) {
                        // Explicit reclassification from the mapping file: allowed on accounts with postings (audited).
                        Account::withoutStructureLock(fn () => $row['account']->update($row['attributes']));
                    }
                    if ($row['name'] !== null) {
                        // Not a structural field: allowed after postings, written to the audit log like any edit.
                        $row['account']->update(['name' => $row['name']]);
                    }
                    foreach ($row['roles'] as $role) {
                        $roles->assign($role, (string) $row['account']->id);
                    }
                }
                foreach ($plan['inserts'] as $insert) {
                    // No template_key: the chart stays a 4.x chart for the installer and the doctor.
                    $account = $insert['account'] ?? Account::create([
                        'category_id' => $insert['category_id'], 'code' => $insert['template']['code'], 'name' => $insert['template']['name'],
                        'is_postable' => true, 'status' => true,
                    ] + $insert['template']['attributes']);
                    $roles->assign($insert['role'], (string) $account->id);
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

    /** @return list<array{0: AccountCategory, 1: string}> categories still named as in the 4.x seed, with the 5.0 name */
    protected function categoryRenames(): array
    {
        $renames = [];
        foreach (AccountCategory::query()->whereIn('category_code', array_keys(self::LEGACY_CATEGORY_NAMES))->get() as $category) {
            [$legacy, $name] = self::LEGACY_CATEGORY_NAMES[$category->category_code];
            if (mb_strtolower(trim((string) $category->category_name)) === mb_strtolower($legacy)) {
                $renames[] = [$category, $name];
            }
        }

        return $renames;
    }

    /** @return array{rows: list<array{account: Account, attributes: array, name: ?string, roles: list<string>}>, inserts: list<array>, skipped: list<array>, errors: list<string>} */
    protected function plan(string $file, CoaTemplate $template, AccountRoleService $roles): array
    {
        $handle = fopen($file, 'r');
        $header = array_map(fn ($column) => strtolower(trim((string) $column, " \t\n\r\0\x0B\xEF\xBB\xBF")), (array) fgetcsv($handle, escape: '\\'));
        $rows = [];
        $errors = [];

        if (! in_array('account_code', $header, true) || (! in_array('template_code', $header, true) && ! in_array('roles', $header, true))) {
            fclose($handle);

            return ['rows' => [], 'inserts' => [], 'skipped' => [], 'errors' => [__('accounting::messages.migrate.header_invalid')]];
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

            $name = ($data['name'] ?? '') === '' || $data['name'] === $account->name
                || (($data['current_name'] ?? '') !== '' && mb_strtolower($data['current_name']) !== mb_strtolower(trim($account->name))) ? null : $data['name'];

            $rows[] = ['account' => $account, 'attributes' => $attributes, 'name' => $name, 'roles' => $rowRoles];
        }
        fclose($handle);

        return ['rows' => $rows, 'errors' => $errors] + $this->planTaxAccounts($template, $roles, array_merge([], ...array_column($rows, 'roles')));
    }

    /**
     * Template accounts for the roles of the template's TAX_* services (and the 5.1 FX roles) that stay unmapped after the file (a 4.x chart
     * has no PPh / deferred-tax accounts). An existing account with the template code or name is reused only when it
     * is the same account (same name, active, postable, right type); a code taken by another account is skipped.
     *
     * @return array{inserts: list<array{role: string, template: array, account: ?Account, category_id: ?string}>, skipped: list<array>}
     */
    protected function planTaxAccounts(CoaTemplate $template, AccountRoleService $roles, array $mapped): array
    {
        $plan = ['inserts' => [], 'skipped' => []];
        $taxRoles = collect($template->services())->filter(fn ($service, $code) => str_starts_with((string) $code, 'TAX_'))
            ->flatMap(fn ($service) => array_column($service['lines'], 'role'))
            // 5.1: the FX revaluation / settlement roles (a 4.x chart only has Kerugian Selisih Kurs).
            ->merge([FxRevaluationService::ROLE_REALISED, FxRevaluationService::ROLE_UNREALISED])
            ->filter(fn ($role) => isset($template->roles()[$role]))->unique()->sort();

        foreach ($taxRoles as $role) {
            if (in_array($role, $mapped, true) || $roles->resolve($role) !== null) {
                continue;
            }
            $row = $template->account($template->roles()[$role]['account']);
            $type = AccountType::from($row['attributes']['account_type']);
            $existing = Account::query()->where('code', $row['code'])->first()
                ?? Account::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($row['name'])])->first();

            if ($existing) {
                $same = mb_strtolower(trim($existing->name)) === mb_strtolower($row['name']) && $existing->status && $existing->is_postable
                    && $existing->type()?->element() === $type->element();
                if ($same) {
                    $plan['inserts'][] = ['role' => $role, 'template' => $row, 'account' => $existing, 'category_id' => null];
                } else {
                    $plan['skipped'][] = ['role' => $role, 'code' => $row['code'], 'existing' => $existing->code.' '.$existing->name];
                }

                continue;
            }

            // Category of a legacy account with the same classification, else the root category of the element.
            $category = Account::query()->where('account_type', $type->value)->where('current_class', $row['attributes']['current_class'])->orderBy('code')->value('category_id')
                ?? AccountCategory::query()->whereNull('parent_id')->whereIn('type', [$type->element(), strtoupper($type->element())])->value('id');
            if ($category === null) {
                $plan['skipped'][] = ['role' => $role, 'code' => $row['code'], 'existing' => '-'];

                continue;
            }
            $plan['inserts'][] = ['role' => $role, 'template' => $row, 'account' => null, 'category_id' => (string) $category];
        }

        return $plan;
    }
}
