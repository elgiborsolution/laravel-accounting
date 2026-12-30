<?php

namespace ESolution\LaravelAccounting\Database\Seeders;

use ESolution\LaravelAccounting\Support\Coa\CoaInstaller;
use ESolution\LaravelAccounting\Support\Coa\CoaTemplate;
use Illuminate\Database\Seeder;

/**
 * Seeds the Indonesian standard CoA template (5.0): categories, accounts, account roles, services and their
 * mapping lines, plus the tax codes (TaxCodeSeeder). Insert-missing only: re-running never overwrites names, accounts or mappings the app changed.
 *
 * Options (default config('accounting.coa')): industry dagang|jasa|manufaktur, entity pt|cv|ud|koperasi,
 * tier sak_indonesia|sak_ep|sak_emkm, locale id|en, sync (reset template rows), allow_legacy.
 *   (new AccountingSeeder)->withOptions(['industry' => 'jasa', 'entity' => 'cv'])->run();
 *   php artisan accounting:coa:seed --industry=jasa --entity=cv --tier=sak_emkm
 * The 4.x flat seed is still available as AccountCategorySeeder/AccountSeeder/ServiceSeeder/ServiceAccountSeeder
 * (deprecated).
 */
class AccountingSeeder extends Seeder
{
    protected array $options = [];

    /** Report of the last run (created / updated / conflicts). */
    public array $report = [];

    public function withOptions(array $options): static
    {
        $this->options = $options;

        return $this;
    }

    public function run(): void
    {
        $this->report = app(CoaInstaller::class)->install(
            CoaTemplate::make($this->options),
            (bool) ($this->options['sync'] ?? false),
            (bool) ($this->options['allow_legacy'] ?? false),
        );

        // Tax codes (5.0 G3): insert-missing, independent of the CoA template.
        $taxCodes = (new TaxCodeSeeder)->withOptions(['locale' => $this->options['locale'] ?? null]);
        $taxCodes->run();
        if ($taxCodes->created > 0) {
            $this->report['created']['tax_codes'] = $taxCodes->created;
        }

        foreach ($this->report['conflicts'] as $conflict) {
            $this->command?->warn($conflict['message']);
        }
    }
}
