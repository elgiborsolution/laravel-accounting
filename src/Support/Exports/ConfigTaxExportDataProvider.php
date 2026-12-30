<?php

namespace ESolution\LaravelAccounting\Support\Exports;

use ESolution\LaravelAccounting\Contracts\TaxExportDataProvider;
use ESolution\LaravelAccounting\Models\JournalTaxLine;
use ESolution\LaravelAccounting\Support\AccountingTenancy;

/**
 * Default TaxExportDataProvider, reading `accounting.exports`. Fails closed (returns no identity) rather than lending
 * one company's NPWP to another:
 * - multi-tenant (column tenancy, or an initialized stancl tenant): only `exports.tenants.<tenant key>` is read,
 *   never the global `exports.taxpayer`;
 * - when the taxpayer config has `entities`, only `entities.<entity_id>` is used and entity_id is required.
 * Per-line defaults: `accounting.exports.coretax.defaults.<form>` (the same for every line of the form).
 * Production apps should bind their own provider reading the company / entity master.
 */
class ConfigTaxExportDataProvider implements TaxExportDataProvider
{
    public function taxpayer(?string $entityId): array
    {
        $tenant = AccountingTenancy::current();
        $taxpayer = $tenant !== null && $tenant !== ''
            ? (array) (config('accounting.exports.tenants', [])[$tenant] ?? [])
            : (array) config('accounting.exports.taxpayer', []);

        $entities = (array) ($taxpayer['entities'] ?? []);
        if ($entities !== []) {
            return $entityId !== null ? array_intersect_key((array) ($entities[$entityId] ?? []), array_flip(['name', 'npwp', 'nitku'])) : [];
        }

        return array_intersect_key($taxpayer, array_flip(['name', 'npwp', 'nitku']));
    }

    public function lineDetails(JournalTaxLine $line, string $form): array
    {
        return (array) config("accounting.exports.coretax.defaults.{$form}", []);
    }
}
