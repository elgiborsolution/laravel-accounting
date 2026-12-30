<?php

namespace ESolution\LaravelAccounting\Database\Seeders;

use ESolution\LaravelAccounting\Models\TaxCode;
use Illuminate\Database\Seeder;

/**
 * Seeds the Indonesian tax codes (database/seeders/data/tax/codes.php) into acc_tax_codes. Insert-missing only,
 * keyed by code + effective_from: re-running never overwrites a version the app changed or superseded.
 * Called by AccountingSeeder; option locale id|en picks the names (lang/{locale}/tax.php).
 */
class TaxCodeSeeder extends Seeder
{
    protected array $options = [];

    public int $created = 0;

    public function withOptions(array $options): static
    {
        $this->options = $options;

        return $this;
    }

    /** @return list<array<string, mixed>> seed rows mapped to acc_tax_codes columns */
    public static function rows(?string $locale = null): array
    {
        $locale ??= (string) config('accounting.default_language', 'id');
        $rows = [];
        foreach (require __DIR__.'/data/tax/codes.php' as $row) {
            $rows[] = [
                'code' => $row['code'],
                'tax_type' => $row['type'],
                'scheme' => $row['scheme'] ?? null,
                'name' => (string) __('accounting::tax.codes.'.$row['code'], [], in_array($locale, ['id', 'en'], true) ? $locale : 'id'),
                'rate' => $row['rate'] ?? null,
                'dpp_numerator' => $row['dpp'][0] ?? null,
                'dpp_denominator' => $row['dpp'][1] ?? null,
                'base_percent' => $row['base'] ?? 100,
                'no_npwp_multiplier' => $row['npwp'] ?? 1,
                'coretax_object_code' => $row['object'] ?? null,
                'kode_transaksi' => $row['kode'] ?? null,
                'document_type' => $row['doc'] ?? null,
                'ppn_creditable' => $row['creditable'] ?? null,
                'is_final' => (bool) ($row['final'] ?? false),
                'gl_role' => $row['role'] ?? null,
                'gl_role_input' => $row['role_input'] ?? null,
                'params' => $row['params'] ?? null,
                'effective_from' => $row['from'],
                'effective_to' => $row['to'] ?? null,
                'is_active' => true,
                'source' => $row['source'] ?? null,
            ];
        }

        return $rows;
    }

    public function run(): void
    {
        foreach (self::rows($this->options['locale'] ?? null) as $row) {
            $exists = TaxCode::query()->where('code', $row['code'])->whereDate('effective_from', $row['effective_from'])->exists();
            if (! $exists) {
                TaxCode::create($row);
                $this->created++;
            }
        }
    }
}
