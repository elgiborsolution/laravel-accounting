<?php

use ESolution\LaravelAccounting\Support\Coa\AccountAttributes;
use ESolution\LaravelAccounting\Traits\HandlesMasterConnection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * 5.0 account classification (compliance reference §1.4, §2.1, §3.6): explicit account type and normal balance,
 * current/non-current class, cash-flow activity + tag, expense function + nature, OCI recycling, fiscal
 * treatment + line, PSAK 118 category, SAK tier visibility, template key; per-category defaults for new accounts.
 *
 * Non-destructive: nullable columns only. Existing (4.x) rows are back-filled where still empty, from their
 * category lineage and the 4.x cash_flow config semantics, so 4.x ledgers report the same way after upgrade.
 * Nothing is renumbered or moved; remap explicitly with `accounting:coa:migrate`.
 */
return new class extends Migration
{
    use HandlesMasterConnection;

    private const ACCOUNT_COLUMNS = [
        'account_type', 'normal_balance', 'is_contra', 'current_class', 'cash_flow_activity', 'cash_flow_tag',
        'expense_function', 'expense_nature', 'oci_recycle', 'fiscal_treatment', 'fiscal_line', 'psak118_category',
        'sak_tiers', 'template_key',
    ];

    public function up()
    {
        $prefix = config('accounting.table_prefix', 'acc_');
        $accounts = $prefix.'accounts';
        $categories = $prefix.'account_categories';

        if ($this->tableExists($categories) && ! $this->columnExists($categories, 'account_defaults')) {
            $this->schema()->table($categories, function (Blueprint $table) {
                $table->json('account_defaults')->nullable();
            });
        }

        if ($this->tableExists($accounts) && ! $this->columnExists($accounts, 'account_type')) {
            $this->schema()->table($accounts, function (Blueprint $table) {
                $table->string('account_type', 30)->nullable();
                $table->string('normal_balance', 6)->nullable();
                $table->boolean('is_contra')->default(false);
                $table->string('current_class', 20)->nullable();
                $table->string('cash_flow_activity', 20)->nullable();
                $table->string('cash_flow_tag', 40)->nullable();
                $table->string('expense_function', 30)->nullable();
                $table->string('expense_nature', 40)->nullable();
                $table->boolean('oci_recycle')->nullable();
                $table->string('fiscal_treatment', 30)->nullable();
                $table->string('fiscal_line', 60)->nullable();
                $table->string('psak118_category', 20)->nullable();
                $table->json('sak_tiers')->nullable();
                $table->string('template_key', 80)->nullable();
                $table->index('account_type');
            });
        }

        $this->backfill($accounts, $categories);
    }

    public function down()
    {
        $prefix = config('accounting.table_prefix', 'acc_');
        $accounts = $prefix.'accounts';

        if ($this->tableExists($accounts) && $this->columnExists($accounts, 'account_type')) {
            $this->schema()->table($accounts, function (Blueprint $table) use ($accounts) {
                $table->dropIndex($accounts.'_account_type_index');
                $table->dropColumn(self::ACCOUNT_COLUMNS);
            });
        }

        if ($this->tableExists($prefix.'account_categories') && $this->columnExists($prefix.'account_categories', 'account_defaults')) {
            $this->schema()->table($prefix.'account_categories', function (Blueprint $table) {
                $table->dropColumn('account_defaults');
            });
        }
    }

    /** 4.x rows: classify from the category lineage (4.x seed codes) and the 4.x cash_flow config defaults. */
    private function backfill(string $accounts, string $categories): void
    {
        $db = $this->schema()->getConnection();

        // 4.x seed categories get defaults for accounts created after the upgrade.
        foreach (AccountAttributes::LEGACY_CATEGORY_DEFAULTS as $code => $defaults) {
            $db->table($categories)->where('category_code', $code)->whereNull('account_defaults')->update(['account_defaults' => json_encode($defaults)]);
        }

        $cats = $db->table($categories)->get()->keyBy('id');
        $config = (array) config('accounting.cash_flow', []);
        $cashCategories = (array) ($config['cash_categories'] ?? ['CASH_CASH_EQUIVALENT']);
        $currentAssets = (array) ($config['current_asset_categories'] ?? ['CURRENT_ASSET']);
        $currentLiabilities = (array) ($config['current_liability_categories'] ?? ['CURRENT_LIABILITY']);
        $noncash = (array) ($config['noncash_adjustment_accounts'] ?? ['1251', '1252']);

        $db->table($accounts)->whereNull('account_type')->orderBy('id')->chunk(500, function ($rows) use ($db, $accounts, $cats, $cashCategories, $currentAssets, $currentLiabilities, $noncash) {
            foreach ($rows as $row) {
                $lineage = [];
                $category = $cats->get($row->category_id);
                for ($current = $category; $current && ! in_array($current->category_code, $lineage, true); $current = $current->parent_id ? $cats->get($current->parent_id) : null) {
                    $lineage[] = $current->category_code;
                }
                $element = strtolower((string) ($category->type ?? 'asset'));
                $in = fn (array $codes) => array_intersect($lineage, $codes) !== [];
                // 4.x seed: Diskon/Retur Penjualan (5601/5701) sat in OTHER_REVENUE but are contra revenue.
                $legacyContra = $element === 'revenue' && preg_match('/(diskon|retur|potongan|discount|return)/i', (string) $row->name) === 1;

                $type = match (true) {
                    $element === 'revenue' && $in(['OTHER_REVENUE']) && ! $legacyContra => 'other_income',
                    $element === 'revenue' => 'revenue',
                    $element === 'expense' && $in(['COST_OF_GOODS_SOLD']) => 'cost_of_revenue',
                    $element === 'expense' && $in(['OTHER_EXPENSE']) => 'other_expense',
                    $element === 'expense' => 'operating_expense',
                    default => $element,
                };
                $isDebit = in_array($element, ['asset', 'expense'], true);
                $isContra = $legacyContra || ($element === 'asset' && in_array($row->code, $noncash, true));

                [$activity, $tag] = match (true) {
                    $element === 'asset' && $in($cashCategories) => [null, 'cash'],
                    in_array($row->code, $noncash, true) => ['operating', 'depreciation'],
                    $element === 'asset' && preg_match('/ppn|vat/i', (string) $row->name) === 1 => ['operating', 'vat'],
                    $element === 'asset' && $in($currentAssets) => ['operating', 'other_current_assets'],
                    $element === 'liability' && $in($currentLiabilities) => ['operating', 'other_current_liabilities'],
                    $element === 'asset' => ['investing', 'other_investing'],
                    $element === 'liability' || $element === 'equity' => ['financing', 'other_financing'],
                    default => ['operating', match ($type) {
                        'revenue' => 'revenue',
                        'cost_of_revenue' => 'cost_of_revenue',
                        'other_income' => 'other_income',
                        'other_expense' => 'other_expense',
                        default => 'operating_expense',
                    }],
                };

                $currentClass = match (true) {
                    $element === 'asset' => ($in($currentAssets) || $in($cashCategories) || $tag === 'vat') ? 'lancar' : 'tidak_lancar',
                    $element === 'liability' => $in($currentLiabilities) ? 'lancar' : 'tidak_lancar',
                    default => null,
                };

                $db->table($accounts)->where('id', $row->id)->update([
                    'account_type' => $type,
                    'normal_balance' => ($isDebit xor $isContra) ? 'debit' : 'credit',
                    'is_contra' => $isContra,
                    'current_class' => $currentClass,
                    'cash_flow_activity' => $activity,
                    'cash_flow_tag' => $tag,
                    'expense_function' => match ($type) {
                        'cost_of_revenue' => 'cost_of_sales',
                        'operating_expense' => 'general_admin',
                        'other_expense' => 'other',
                        default => null,
                    },
                    'fiscal_treatment' => match ($element) {
                        'revenue' => 'taxable',
                        'expense' => 'deductible',
                        default => null,
                    },
                ]);
            }
        });
    }
};
