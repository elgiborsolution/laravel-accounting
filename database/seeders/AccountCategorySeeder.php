<?php

namespace ESolution\LaravelAccounting\Database\Seeders;

use ESolution\LaravelAccounting\Database\Seeders\Concerns\LoadsLocalizedSeederData;
use ESolution\LaravelAccounting\Models\AccountCategory;
use ESolution\LaravelAccounting\Support\Coa\AccountAttributes;
use Illuminate\Database\Seeder;

/** @deprecated 5.0: the 4.x flat seed; use AccountingSeeder (Indonesian standard CoA templates). */
class AccountCategorySeeder extends Seeder
{
    use LoadsLocalizedSeederData;

    public function run(): void
    {
        $categories = $this->loadLocalizedSeederData('account_categories.php');

        foreach ($categories as $category) {
            $parentId = $category['parent_code']
                ? AccountCategory::where('category_code', $category['parent_code'])->value('id')
                : null;

            $this->seedRow(AccountCategory::class,
                ['category_code' => $category['category_code']],
                [
                    'parent_id' => $parentId,
                    'type' => $category['type'],
                    'category_name' => $category['category_name'],
                    'report_type' => $category['report_type'],
                    'sequence_no' => $category['sequence_no'],
                    'status' => $category['status'] ?? true,
                    'account_defaults' => AccountAttributes::LEGACY_CATEGORY_DEFAULTS[$category['category_code']] ?? null,
                ]
            );
        }
    }
}
