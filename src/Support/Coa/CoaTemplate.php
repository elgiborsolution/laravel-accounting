<?php

namespace ESolution\LaravelAccounting\Support\Coa;

use ESolution\LaravelAccounting\Enums\AccountType;
use ESolution\LaravelAccounting\Enums\CashFlowTag;
use InvalidArgumentException;
use LogicException;

/**
 * One resolved Indonesian standard CoA template: industry x entity x tier (compliance reference §2.3).
 * Data: database/seeders/data/coa/{template,roles,services}.php; names: lang/{locale}/coa.php, roles.php,
 * services.php. Pure data, no database access.
 */
class CoaTemplate
{
    public const INDUSTRIES = ['dagang', 'jasa', 'manufaktur'];

    public const ENTITIES = ['pt', 'cv', 'ud', 'koperasi'];

    public const TIERS = ['sak_indonesia', 'sak_ep', 'sak_emkm'];

    /** Attributes copied from template rows onto accounts. */
    public const ATTRIBUTES = ['account_type', 'normal_balance', 'is_contra', 'current_class', 'cash_flow_activity', 'cash_flow_tag', 'expense_function', 'expense_nature', 'oci_recycle', 'fiscal_treatment', 'fiscal_line', 'psak118_category', 'sak_tiers'];

    protected array $categories = [];

    /** @var array<string, array> template accounts keyed by code */
    protected array $accounts = [];

    /** @var array<string, array{account: string, type: string, required: bool}> role => account code */
    protected array $roles = [];

    protected array $services = [];

    public function __construct(
        public readonly string $industry = 'dagang',
        public readonly string $entity = 'pt',
        public readonly string $tier = 'sak_ep',
        public readonly string $locale = 'id',
    ) {
        foreach (['industry' => self::INDUSTRIES, 'entity' => self::ENTITIES, 'tier' => self::TIERS, 'locale' => ['id', 'en']] as $option => $allowed) {
            if (! in_array($this->{$option}, $allowed, true)) {
                throw new InvalidArgumentException(__('accounting::messages.template.invalid_option', [
                    'option' => $option, 'value' => $this->{$option}, 'allowed' => implode(', ', $allowed),
                ]));
            }
        }

        $this->resolve();
    }

    /** Template from config('accounting.coa') overridden by $options (industry, entity, tier, locale). */
    public static function make(array $options = []): self
    {
        $config = (array) config('accounting.coa', []);
        $language = strtolower((string) config('accounting.default_language', 'id'));

        return new self(
            (string) ($options['industry'] ?? $config['industry'] ?? 'dagang'),
            (string) ($options['entity'] ?? $config['entity'] ?? 'pt'),
            (string) ($options['tier'] ?? $config['tier'] ?? 'sak_ep'),
            (string) ($options['locale'] ?? (in_array($language, ['id', 'en'], true) ? $language : 'id')),
        );
    }

    public function id(): string
    {
        return "{$this->industry}.{$this->entity}.{$this->tier}";
    }

    /** @return list<array{code: string, key: string, name: string, type: string, parent: ?string, defaults: array}> */
    public function categories(): array
    {
        return $this->categories;
    }

    /** @return array<string, array> code => account row (code, key, name, name_en, parent, category, is_postable, attributes) */
    public function accounts(): array
    {
        return $this->accounts;
    }

    public function account(string $code): ?array
    {
        return $this->accounts[$code] ?? null;
    }

    /** @return array<string, array{account: string, type: string, required: bool}> */
    public function roles(): array
    {
        return $this->roles;
    }

    /** @return array<string, array{name: string, description: string, module: string, lines: list<array>}> */
    public function services(): array
    {
        return $this->services;
    }

    public static function data(string $file): array
    {
        return require dirname(__DIR__, 3).'/database/seeders/data/coa/'.$file.'.php';
    }

    protected function resolve(): void
    {
        $data = self::data('template');
        $included = fn (array $row) => in_array($this->industry, $row['industries'] ?? [$this->industry], true)
            && in_array($this->entity, $row['entities'] ?? [$this->entity], true)
            && in_array($this->tier, $row['tiers'] ?? [$this->tier], true);

        $categories = [];
        foreach ($data['categories'] as $row) {
            $categories[$row['code']] = $row + ['name' => $this->trans("coa.categories.{$row['key']}")];
        }
        $this->categories = array_values($categories);

        // Rows under an excluded header are excluded with it (e.g. the OCI sub-accounts under SAK EMKM).
        $rows = [];
        $kept = [];
        foreach ($data['accounts'] as $row) {
            if ($included($row) && (isset($categories[$row['parent']]) || isset($kept[$row['parent']]))) {
                $rows[] = $row;
                $kept[$row['code']] = true;
            }
        }
        $childCount = [];
        foreach ($rows as $row) {
            $childCount[$row['parent']] = ($childCount[$row['parent']] ?? 0) + 1;
        }

        foreach ($rows as $row) {
            if (isset($this->accounts[$row['code']])) {
                throw new LogicException("Duplicate account code {$row['code']} in template {$this->id()}.");
            }
            $parent = $this->accounts[$row['parent']] ?? null;
            $categoryCode = $parent['category'] ?? $row['parent'];
            $category = $categories[$categoryCode];
            $inherit = fn (string $attribute, ?string $rowKey = null) => $row[$rowKey ?? $attribute] ?? $parent['attributes'][$attribute] ?? $category['defaults'][$attribute] ?? null;

            $type = $inherit('account_type', 'type');
            $contra = (bool) ($row['contra'] ?? $parent['attributes']['is_contra'] ?? false);
            $tag = $inherit('cash_flow_tag', 'tag');
            $tagEnum = CashFlowTag::from($tag);
            $typeEnum = AccountType::from($type);
            $normal = $typeEnum->normalBalance()->value;
            $element = $typeEnum->element();
            $isPl = $typeEnum->isProfitOrLoss();

            $this->accounts[$row['code']] = [
                'code' => $row['code'],
                'key' => $row['key'],
                'name' => $this->trans("coa.accounts.{$row['key']}"),
                'parent' => $parent ? $row['parent'] : null,
                'category' => $categoryCode,
                'is_postable' => ! isset($childCount[$row['code']]),
                'attributes' => [
                    'account_type' => $type,
                    'normal_balance' => $contra ? ($normal === 'debit' ? 'credit' : 'debit') : $normal,
                    'is_contra' => $contra,
                    'current_class' => in_array($element, ['asset', 'liability'], true) ? $inherit('current_class') : null,
                    'cash_flow_activity' => $tag === 'cash' ? null : ($row['activity'] ?? (($parent['attributes']['cash_flow_tag'] ?? null) === $tag ? $parent['attributes']['cash_flow_activity'] : null) ?? $tagEnum->defaultActivity()),
                    'cash_flow_tag' => $tag,
                    'expense_function' => $element === 'expense' ? $inherit('expense_function', 'function') : null,
                    'expense_nature' => $element === 'expense' ? $inherit('expense_nature', 'nature') : null,
                    'oci_recycle' => $element === 'equity' ? ($row['oci_recycle'] ?? $parent['attributes']['oci_recycle'] ?? null) : null,
                    'fiscal_treatment' => $isPl ? ($inherit('fiscal_treatment', 'fiscal') ?? ($element === 'revenue' ? 'taxable' : 'deductible')) : null,
                    'fiscal_line' => $isPl ? $inherit('fiscal_line') : null,
                    'psak118_category' => $isPl ? $inherit('psak118_category', 'psak118') : null,
                    'sak_tiers' => $row['tiers'] ?? $parent['attributes']['sak_tiers'] ?? null,
                ],
            ];
        }

        $byKey = array_column($this->accounts, 'code', 'key');
        foreach (self::data('roles') as $role => $definition) {
            $account = $definition['account'];
            if (is_array($account)) {
                $account = $account[$this->industry] ?? $account[$this->entity] ?? null;
            }
            if ($account !== null && isset($byKey[$account])) {
                $this->roles[$role] = ['account' => $byKey[$account], 'type' => $definition['type'], 'required' => (bool) ($definition['required'] ?? false)];
            }
        }

        foreach (self::data('services') as $code => $service) {
            $lines = [];
            foreach ($service['lines'] as [$key, $position, $role, $dynamic, $required]) {
                $lines[] = ['mapping_key' => $key, 'position' => $position, 'role' => $role, 'is_dynamic' => $dynamic, 'is_required' => $required];
            }
            // A service is only part of the template when every role it names is.
            if (array_diff(array_column($lines, 'role'), array_keys($this->roles)) !== []) {
                continue;
            }
            $this->services[$code] = [
                'name' => $this->trans("services.{$code}.name"),
                'description' => $this->trans("services.{$code}.description"),
                'module' => $service['module'],
                'lines' => $lines,
            ];
        }
    }

    public function roleLabel(string $role): string
    {
        return $this->trans("roles.{$role}");
    }

    protected function trans(string $key): string
    {
        return (string) __('accounting::'.$key, [], $this->locale);
    }
}
