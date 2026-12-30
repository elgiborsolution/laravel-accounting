<?php

namespace ESolution\LaravelAccounting\Support\Exports;

use ESolution\LaravelAccounting\Contracts\TaxExportDataProvider;
use ESolution\LaravelAccounting\Models\JournalTaxLine;

/**
 * Default TaxExportDataProvider: taxpayer from `accounting.exports.taxpayer` (per entity under `entities.<id>`),
 * per-line defaults from `accounting.exports.coretax.defaults.<form>` (the same for every line of the form).
 */
class ConfigTaxExportDataProvider implements TaxExportDataProvider
{
    public function taxpayer(?string $entityId): array
    {
        $taxpayer = (array) config('accounting.exports.taxpayer', []);
        $entity = $entityId !== null ? (array) ($taxpayer['entities'][$entityId] ?? []) : [];

        return array_merge(array_intersect_key($taxpayer, array_flip(['name', 'npwp', 'nitku'])), $entity);
    }

    public function lineDetails(JournalTaxLine $line, string $form): array
    {
        return (array) config("accounting.exports.coretax.defaults.{$form}", []);
    }
}
