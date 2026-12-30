<?php

namespace ESolution\LaravelAccounting\Support\Coa;

use ESolution\LaravelAccounting\Exceptions\AccountingConfigurationException;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\AccountCategory;
use ESolution\LaravelAccounting\Models\AccountRole;
use ESolution\LaravelAccounting\Models\Service;
use ESolution\LaravelAccounting\Models\ServiceAccount;
use Illuminate\Support\Facades\DB;

/**
 * Installs a CoaTemplate (categories, accounts, role mappings, services and mapping lines).
 *
 * Insert-missing by default: existing rows keep their names, accounts and mappings (only empty attributes are
 * filled). `$sync = true` resets rows that came from the template (template_key) to the template values.
 * An account code already used by a non-template account is reported as a conflict and left untouched,
 * together with the template rows under it. A legacy (4.x) CoA without template rows is refused unless
 * $allowLegacy, so the two never mix silently (use `accounting:coa:migrate`).
 */
class CoaInstaller
{
    protected array $report = [];

    public function install(CoaTemplate $template, bool $sync = false, bool $allowLegacy = false): array
    {
        $this->report = ['template' => $template->id(), 'created' => [], 'updated' => [], 'conflicts' => []];

        if (! $allowLegacy && Account::query()->exists() && ! Account::query()->whereNotNull('template_key')->exists()) {
            throw new AccountingConfigurationException(__('accounting::messages.template.legacy_coa'));
        }

        DB::connection((new Account)->getConnectionName())->transaction(function () use ($template, $sync) {
            $categoryIds = $this->categories($template, $sync);
            $accountIds = $this->accounts($template, $sync, $categoryIds);
            $roleAccounts = $this->roles($template, $sync, $accountIds);
            $this->services($template, $sync, $roleAccounts);
        });

        return $this->report;
    }

    /**
     * Only the template services whose code starts with $prefix (e.g. "TAX_"), insert-missing, for a 4.x chart that
     * must not get template accounts. Lines carry their role; map the roles with accounting:coa:migrate or
     * PUT account-roles. Existing services are never touched, except that a template service which exists without
     * any mapping line (4.x shipped STOCK_TRANSFER without lines) gets the template lines.
     */
    public function installServices(CoaTemplate $template, string $prefix): array
    {
        $this->report = ['template' => $template->id(), 'created' => [], 'updated' => [], 'conflicts' => []];
        $existing = Service::query()->whereIn('service_code', array_keys($template->services()))->get(['id', 'service_code']);
        $withLines = ServiceAccount::query()->whereIn('service_id', $existing->pluck('id'))->distinct()->pluck('service_id')->map(fn ($id) => (string) $id)->all();
        $services = array_filter($template->services(), fn ($code) => str_starts_with((string) $code, $prefix), ARRAY_FILTER_USE_KEY);
        $services = array_diff_key($services, array_flip($existing->pluck('service_code')->all()))
            + array_intersect_key($template->services(), array_flip($existing->reject(fn ($s) => in_array((string) $s->id, $withLines, true))->pluck('service_code')->all()));

        DB::connection((new Account)->getConnectionName())->transaction(function () use ($template, $services) {
            $roleAccounts = AccountRole::query()->where('scope_type', '')->where('scope_id', '')->whereNotNull('account_id')
                ->pluck('account_id', 'role_key')->map(fn ($id) => (string) $id)->all();
            $this->services($template, false, $roleAccounts, $services);
        });

        return $this->report;
    }

    /** @return array<string, string> category code => id */
    protected function categories(CoaTemplate $template, bool $sync): array
    {
        $ids = [];
        foreach ($template->categories() as $index => $row) {
            $values = [
                'parent_id' => $row['parent'] === null ? null : ($ids[$row['parent']] ?? null),
                'type' => $row['type'],
                'category_name' => $row['name'],
                'report_type' => in_array($row['type'], ['asset', 'liability', 'equity'], true) ? 'BS' : 'PL',
                'sequence_no' => ($index + 1) * 10,
                'status' => true,
                'account_defaults' => $row['defaults'],
            ];
            $category = AccountCategory::query()->where('category_code', $row['code'])->first();

            if (! $category) {
                $category = AccountCategory::create($values + ['category_code' => $row['code']]);
                $this->count('created', 'categories');
            } elseif ($sync) {
                $category->update($values);
                $this->count('updated', 'categories');
            } elseif ($category->account_defaults === null) {
                $category->update(['account_defaults' => $row['defaults']]);
            }

            $ids[$row['code']] = (string) $category->id;
        }

        return $ids;
    }

    /** @return array<string, string> template code => account id (conflicting codes excluded) */
    protected function accounts(CoaTemplate $template, bool $sync, array $categoryIds): array
    {
        $ids = [];
        $skipped = [];

        foreach ($template->accounts() as $code => $row) {
            if ($row['parent'] !== null && isset($skipped[$row['parent']])) {
                $skipped[$code] = true;

                continue;
            }

            $values = [
                'category_id' => $categoryIds[$row['category']],
                'parent_id' => $row['parent'] === null ? null : $ids[$row['parent']],
                'name' => $row['name'],
                'is_postable' => $row['is_postable'],
                'template_key' => $row['key'],
            ] + $row['attributes'];
            $account = Account::query()->where('code', $code)->first();

            if (! $account) {
                $account = Account::create($values + ['code' => $code, 'status' => true]);
                $this->count('created', 'accounts');
            } elseif ($account->template_key !== $row['key']) {
                $this->report['conflicts'][] = ['code' => (string) $code, 'name' => $account->name, 'message' => __('accounting::messages.template.code_conflict', ['code' => $code, 'name' => $account->name])];
                $skipped[$code] = true;

                continue;
            } elseif ($sync) {
                $account->update($values);
                $this->count('updated', 'accounts');
            } else {
                $missing = array_filter($row['attributes'], fn ($value, $key) => $account->{$key} === null && $value !== null, ARRAY_FILTER_USE_BOTH);
                if ($missing !== []) {
                    $account->update($missing);
                }
            }

            $ids[$code] = (string) $account->id;
        }

        return $ids;
    }

    /** @return array<string, ?string> role => default account id */
    protected function roles(CoaTemplate $template, bool $sync, array $accountIds): array
    {
        $result = [];
        foreach ($template->roles() as $role => $definition) {
            $templateAccount = $accountIds[$definition['account']] ?? null;
            $mapping = AccountRole::query()->where('role_key', $role)->where('scope_type', '')->where('scope_id', '')->first();

            if (! $mapping) {
                $mapping = AccountRole::create(['role_key' => $role, 'account_id' => $templateAccount]);
                $this->count('created', 'roles');
            } elseif (($sync || $mapping->account_id === null) && $templateAccount !== null && $mapping->account_id !== $templateAccount) {
                $mapping->update(['account_id' => $templateAccount]);
                $this->count('updated', 'roles');
            }

            $result[$role] = $mapping->account_id === null ? null : (string) $mapping->account_id;
            if ($result[$role] === null && $definition['required']) {
                $this->report['conflicts'][] = ['role' => $role, 'message' => __('accounting::messages.template.required_role_unmapped', ['role' => $role])];
            }
        }

        return $result;
    }

    protected function services(CoaTemplate $template, bool $sync, array $roleAccounts, ?array $only = null): void
    {
        foreach ($only ?? $template->services() as $code => $definition) {
            $values = ['service_name' => $definition['name'], 'module_name' => $definition['module'], 'description' => $definition['description']];
            $service = Service::query()->where('service_code', $code)->first();

            if (! $service) {
                $service = Service::create($values + ['service_code' => $code, 'is_active' => true]);
                $this->count('created', 'services');
            } elseif ($sync) {
                $service->update($values);
                $this->count('updated', 'services');
            }

            foreach ($definition['lines'] as $sequence => $line) {
                $values = [
                    'service_id' => $service->id,
                    'mapping_name' => $definition['name'].' - '.$template->roleLabel($line['role']),
                    'position' => $line['position'],
                    'role_key' => $line['role'],
                    'account_id' => $roleAccounts[$line['role']] ?? null,
                    'sequence_no' => $sequence + 1,
                    'is_dynamic' => $line['is_dynamic'],
                    'is_required' => $line['is_required'],
                ];
                $mapping = ServiceAccount::query()->where('mapping_key', $line['mapping_key'])->first();

                if (! $mapping) {
                    ServiceAccount::create($values + ['mapping_key' => $line['mapping_key'], 'status' => true]);
                    $this->count('created', 'mappings');
                } elseif ((string) $mapping->service_id !== (string) $service->id) {
                    $this->report['conflicts'][] = ['mapping_key' => $line['mapping_key'], 'message' => "mapping_key {$line['mapping_key']} belongs to another service"];
                } elseif ($sync) {
                    $mapping->update($values);
                    $this->count('updated', 'mappings');
                } elseif ($mapping->role_key === null && $mapping->position === $line['position']) {
                    // Link 4.x lines to their role; their account stays as configured.
                    $mapping->update(['role_key' => $line['role']] + ($mapping->account_id === null ? ['account_id' => $values['account_id']] : []));
                }
            }
        }
    }

    protected function count(string $bucket, string $what): void
    {
        $this->report[$bucket][$what] = ($this->report[$bucket][$what] ?? 0) + 1;
    }
}
