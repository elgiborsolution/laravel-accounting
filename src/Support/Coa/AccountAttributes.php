<?php

namespace ESolution\LaravelAccounting\Support\Coa;

use ESolution\LaravelAccounting\Enums\AccountType;
use ESolution\LaravelAccounting\Enums\CashFlowTag;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\AccountCategory;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Account classification attributes (5.0): fills defaults on save and validates the combination
 * account_type <-> normal_balance (+ is_contra) <-> current_class and the P&L-only / equity-only attributes.
 *
 * Defaults come from the parent account, then the category lineage `account_defaults`, then the category
 * element; never from the account code.
 */
class AccountAttributes
{
    public const CURRENT_CLASSES = ['lancar', 'tidak_lancar'];

    public const ACTIVITIES = ['operating', 'investing', 'financing'];

    public const EXPENSE_FUNCTIONS = ['cost_of_sales', 'selling', 'general_admin', 'other', 'finance', 'income_tax'];

    public const EXPENSE_NATURES = ['changes_in_inventories', 'raw_materials', 'employee_benefits', 'depreciation', 'amortisation', 'impairment', 'rent', 'utilities', 'marketing', 'professional_fees', 'taxes_levies', 'finance_costs', 'income_tax', 'other'];

    public const INCOME_FISCAL = ['taxable', 'final_income', 'non_taxable_income'];

    public const EXPENSE_FISCAL = ['deductible', 'non_deductible', 'timing', 'partial'];

    public const FISCAL_LINES = ['peredaran_usaha', 'harga_pokok_penjualan', 'biaya_usaha_lainnya', 'penghasilan_dari_luar_usaha', 'biaya_dari_luar_usaha', 'penghasilan_final', 'pajak_penghasilan'];

    public const PSAK118 = ['operating', 'investing', 'financing', 'income_tax', 'discontinued'];

    public const TIERS = ['sak_indonesia', 'sak_ep', 'sak_emkm'];

    /** account_defaults for the 4.x seed categories (legacy seeders and the 5.0 upgrade migration). */
    public const LEGACY_CATEGORY_DEFAULTS = [
        'ASSET' => ['account_type' => 'asset'],
        'CURRENT_ASSET' => ['current_class' => 'lancar', 'cash_flow_tag' => 'other_current_assets'],
        'CASH_CASH_EQUIVALENT' => ['current_class' => 'lancar', 'cash_flow_tag' => 'cash'],
        'ACCOUNT_RECEIVABLE' => ['current_class' => 'lancar', 'cash_flow_tag' => 'receivables'],
        'INVENTORY' => ['current_class' => 'lancar', 'cash_flow_tag' => 'inventories'],
        'PREPAID_EXPENSE' => ['current_class' => 'lancar', 'cash_flow_tag' => 'prepayments'],
        'FIXED_ASSET' => ['current_class' => 'tidak_lancar', 'cash_flow_tag' => 'fixed_assets'],
        'OTHER_ASSET' => ['current_class' => 'tidak_lancar', 'cash_flow_tag' => 'other_investing'],
        'LIABILITY' => ['account_type' => 'liability'],
        'CURRENT_LIABILITY' => ['current_class' => 'lancar', 'cash_flow_tag' => 'other_current_liabilities'],
        'LONG_TERM_LIABILITY' => ['current_class' => 'tidak_lancar', 'cash_flow_tag' => 'borrowings'],
        'EQUITY' => ['account_type' => 'equity', 'cash_flow_tag' => 'equity'],
        'REVENUE' => ['account_type' => 'revenue', 'cash_flow_tag' => 'revenue'],
        'OTHER_REVENUE' => ['account_type' => 'other_income', 'cash_flow_tag' => 'other_income'],
        'EXPENSE' => ['account_type' => 'operating_expense', 'cash_flow_tag' => 'operating_expense', 'expense_function' => 'general_admin'],
        'COST_OF_GOODS_SOLD' => ['account_type' => 'cost_of_revenue', 'cash_flow_tag' => 'cost_of_revenue', 'expense_function' => 'cost_of_sales'],
        'OTHER_EXPENSE' => ['account_type' => 'other_expense', 'cash_flow_tag' => 'other_expense', 'expense_function' => 'other'],
    ];

    /**
     * 4.x seed accounts whose category alone misclassifies them, matched by code AND a seed name (id/en, incl. the
     * pre-5.0 names) so customised accounts are never reclassified implicitly (left for accounting:coa:migrate).
     */
    public const LEGACY_SEED_ACCOUNTS = [
        '1251' => [['Akumulasi Penyusutan Kendaraan', 'Accumulated Depreciation - Vehicle'], ['is_contra' => true, 'cash_flow_tag' => 'depreciation', 'cash_flow_activity' => 'operating']],
        '1252' => [['Akumulasi Penyusutan Peralatan', 'Accumulated Depreciation - Equipment'], ['is_contra' => true, 'cash_flow_tag' => 'depreciation', 'cash_flow_activity' => 'operating']],
        '1502' => [['Akumulasi Penyusutan', 'Accumulated Depreciation'], ['is_contra' => true, 'cash_flow_tag' => 'depreciation', 'cash_flow_activity' => 'operating']],
        '1601' => [['PPN Masukan', 'Input VAT'], ['current_class' => 'lancar', 'cash_flow_tag' => 'vat', 'cash_flow_activity' => 'operating']],
        '3020' => [['Prive', 'Owner Drawings'], ['is_contra' => true, 'cash_flow_tag' => 'dividends', 'cash_flow_activity' => 'financing']],
        '3030' => [['Saldo Laba Tahun Berjalan', 'Current Year Earnings'], ['cash_flow_tag' => 'retained_earnings', 'cash_flow_activity' => 'financing']],
        '3101' => [['Saldo Laba', 'Laba Ditahan', 'Retained Earnings'], ['cash_flow_tag' => 'retained_earnings', 'cash_flow_activity' => 'financing']],
        '3201' => [['Cadangan Revaluasi', 'Revaluation Reserve'], ['cash_flow_tag' => 'oci', 'cash_flow_activity' => 'financing', 'oci_recycle' => false]],
        '3301' => [['Ikhtisar Laba Rugi', 'Income Summary'], ['cash_flow_tag' => 'retained_earnings', 'cash_flow_activity' => 'financing']],
        '5601' => [['Diskon Penjualan', 'Sales Discount'], ['account_type' => 'revenue', 'is_contra' => true, 'cash_flow_tag' => 'revenue']],
        '5701' => [['Retur Penjualan', 'Sales Return'], ['account_type' => 'revenue', 'is_contra' => true, 'cash_flow_tag' => 'revenue']],
    ];

    /** Special-case attributes for an untouched 4.x seed account, or []. */
    public static function legacySeedAttributes(string $code, string $name): array
    {
        [$names, $attributes] = self::LEGACY_SEED_ACCOUNTS[$code] ?? [[], []];

        return in_array(trim($name), $names, true) ? $attributes : [];
    }

    /** Attributes inherited from the parent account / category defaults when not given. */
    protected const INHERITED = ['current_class', 'cash_flow_tag', 'expense_function', 'expense_nature', 'fiscal_line', 'psak118_category', 'fiscal_treatment'];

    /** HTTP validation rules (shape only; cross-field rules run in apply()). */
    public static function rules(): array
    {
        return [
            'parent_id' => ['nullable', 'uuid'],
            'account_type' => ['nullable', Rule::in(array_column(AccountType::cases(), 'value'))],
            'normal_balance' => ['nullable', Rule::in(['debit', 'credit'])],
            'is_contra' => ['nullable', 'boolean'],
            'current_class' => ['nullable', Rule::in(self::CURRENT_CLASSES)],
            'cash_flow_activity' => ['nullable', Rule::in(self::ACTIVITIES)],
            'cash_flow_tag' => ['nullable', Rule::in(array_column(CashFlowTag::cases(), 'value'))],
            'expense_function' => ['nullable', Rule::in(self::EXPENSE_FUNCTIONS)],
            'expense_nature' => ['nullable', Rule::in(self::EXPENSE_NATURES)],
            'oci_recycle' => ['nullable', 'boolean'],
            'fiscal_treatment' => ['nullable', Rule::in(array_merge(self::INCOME_FISCAL, self::EXPENSE_FISCAL))],
            'fiscal_line' => ['nullable', Rule::in(self::FISCAL_LINES)],
            'psak118_category' => ['nullable', Rule::in(self::PSAK118)],
            'sak_tiers' => ['nullable', 'array'],
            'sak_tiers.*' => [Rule::in(self::TIERS)],
            'is_monetary' => ['nullable', 'boolean'],
        ];
    }

    /** Fill defaults and validate; throws ValidationException (422) with Indonesian/English messages. */
    public static function apply(Account $account): void
    {
        $category = $account->category_id ? AccountCategory::query()->find($account->category_id) : null;
        $parent = $account->parent_id ? Account::query()->find($account->parent_id) : null;
        $defaults = $category ? self::categoryDefaults($category) : [];
        // Set by the caller in this save (as opposed to filled below from inheritance).
        $given = array_keys(array_filter($account->getDirty(), fn ($value) => $value !== null));
        $errors = [];

        if ($account->parent_id && ! $parent) {
            $errors['parent_id'][] = __('accounting::messages.account.parent_missing');
        }

        if (! $account->account_type) {
            $account->account_type = $parent->account_type
                ?? ($defaults['account_type'] ?? null)
                ?? ($category ? AccountType::forElement((string) $category->type)->value : null);
        }

        $type = AccountType::tryFrom((string) $account->account_type);
        if (! $type) {
            $errors['account_type'][] = __('accounting::messages.account.type_required');

            throw ValidationException::withMessages($errors);
        }

        if ($category && strtolower((string) $category->type) !== $type->element()) {
            $errors['account_type'][] = __('accounting::messages.account.type_category_mismatch', ['type' => $type->value, 'category' => strtolower((string) $category->type)]);
        }

        // A new sub-account of a contra header (e.g. accumulated depreciation) is contra unless told otherwise.
        if (! $account->exists && $account->is_contra === null && $parent) {
            $account->is_contra = (bool) $parent->is_contra;
        }
        $account->is_contra = (bool) $account->is_contra;
        $expected = $type->normalBalance()->value;
        if ($account->is_contra) {
            $expected = $expected === 'debit' ? 'credit' : 'debit';
        }
        $account->normal_balance ??= $expected;
        if ($account->normal_balance !== $expected) {
            $errors['normal_balance'][] = __('accounting::messages.account.normal_balance_mismatch', ['expected' => $expected]);
        }

        foreach (self::INHERITED as $attribute) {
            if ($account->{$attribute} === null) {
                $account->{$attribute} = $parent->{$attribute} ?? ($defaults[$attribute] ?? null);
            }
        }

        $element = $type->element();
        $isPl = $type->isProfitOrLoss();

        // Inherited values that do not apply to this type are dropped; explicit wrong ones are errors.
        self::onlyFor($account, $errors, $given, 'current_class', in_array($element, ['asset', 'liability'], true));
        self::onlyFor($account, $errors, $given, 'expense_function', $element === 'expense');
        self::onlyFor($account, $errors, $given, 'expense_nature', $element === 'expense');
        self::onlyFor($account, $errors, $given, 'fiscal_line', $isPl);
        self::onlyFor($account, $errors, $given, 'psak118_category', $isPl);
        self::onlyFor($account, $errors, $given, 'fiscal_treatment', $isPl);
        self::onlyFor($account, $errors, $given, 'oci_recycle', $element === 'equity');
        self::onlyFor($account, $errors, $given, 'is_monetary', in_array($element, ['asset', 'liability'], true));

        if ($isPl) {
            $account->fiscal_treatment ??= $element === 'revenue' ? 'taxable' : 'deductible';
            $allowed = $element === 'revenue' ? self::INCOME_FISCAL : self::EXPENSE_FISCAL;
            if (! in_array($account->fiscal_treatment, $allowed, true)) {
                $errors['fiscal_treatment'][] = __('accounting::messages.account.fiscal_treatment_invalid', ['allowed' => implode(', ', $allowed)]);
            }
        }

        $tag = $account->cash_flow_tag === null ? null : CashFlowTag::tryFrom((string) $account->cash_flow_tag);
        if ($account->cash_flow_tag !== null && ! $tag) {
            $errors['cash_flow_tag'][] = __('accounting::messages.account.invalid_value', ['attribute' => 'cash_flow_tag']);
        }
        if ($tag === CashFlowTag::CASH) {
            $account->cash_flow_activity = null;
            if ($element !== 'asset') {
                $errors['cash_flow_tag'][] = __('accounting::messages.account.cash_tag_asset_only');
            }
        } elseif ($account->cash_flow_activity === null) {
            $account->cash_flow_activity = ($parent && $parent->cash_flow_tag === $account->cash_flow_tag ? $parent->cash_flow_activity : null)
                ?? $tag?->defaultActivity();
        }

        $tiers = $account->sak_tiers;
        if ($tiers !== null && (! is_array($tiers) || array_diff($tiers, self::TIERS) !== [])) {
            $errors['sak_tiers'][] = __('accounting::messages.account.invalid_value', ['attribute' => 'sak_tiers']);
        }

        if ($parent) {
            if ((string) $parent->getKey() === (string) $account->getKey() || self::isDescendant($parent, (string) $account->getKey())) {
                $errors['parent_id'][] = __('accounting::messages.account.parent_cycle');
            } elseif ($parent->is_postable) {
                $errors['parent_id'][] = __('accounting::messages.account.parent_postable');
            } elseif (AccountType::tryFrom((string) $parent->account_type)?->element() !== $element) {
                $errors['parent_id'][] = __('accounting::messages.account.parent_type_mismatch');
            }
            $account->level = (int) $parent->level + 1;
        } else {
            $account->level = 1;
        }

        if ($account->exists && $account->is_postable && $account->isDirty('is_postable')
            && Account::query()->where('parent_id', $account->getKey())->exists()) {
            $errors['is_postable'][] = __('accounting::messages.account.header_has_children');
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** Merged `account_defaults` of the category and its ancestors (closest wins). */
    public static function categoryDefaults(AccountCategory $category): array
    {
        $defaults = [];
        $seen = [];

        for ($current = $category; $current && ! isset($seen[$current->getKey()]); $current = $current->parent_id ? AccountCategory::query()->find($current->parent_id) : null) {
            $seen[$current->getKey()] = true;
            $defaults += (array) ($current->account_defaults ?? []);
        }

        return $defaults;
    }

    protected static function onlyFor(Account $account, array &$errors, array $given, string $attribute, bool $applies): void
    {
        if ($applies || $account->{$attribute} === null) {
            return;
        }

        if (in_array($attribute, $given, true)) {
            $errors[$attribute][] = __('accounting::messages.account.attribute_not_applicable', ['attribute' => $attribute]);
        }

        $account->{$attribute} = null;
    }

    protected static function isDescendant(Account $candidate, string $ancestorId): bool
    {
        $seen = [];
        for ($current = $candidate; $current && $current->parent_id && ! isset($seen[$current->getKey()]); $current = Account::query()->find($current->parent_id)) {
            $seen[$current->getKey()] = true;
            if ((string) $current->parent_id === $ancestorId) {
                return true;
            }
        }

        return false;
    }
}
