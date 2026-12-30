<?php

namespace ESolution\LaravelAccounting\Contracts;

use ESolution\LaravelAccounting\Models\JournalTaxLine;

/**
 * Data the Coretax XML and the XLSX/PDF headers need but the ledger does not hold (5.1 G5d, docs/coretax.md):
 * the reporting taxpayer's identity and per-tax-line details such as faktur goods lines, the buyer's address or a
 * payee's PTKP status. Bind your own implementation to read them from your sales / payroll / master data; the
 * default (`Support\Exports\ConfigTaxExportDataProvider`) reads `accounting.exports`.
 */
interface TaxExportDataProvider
{
    /**
     * Identity of the taxpayer (PT / branch) reporting for $entityId (null = single-entity app).
     *
     * @return array{name?: ?string, npwp?: ?string, nitku?: ?string}
     */
    public function taxpayer(?string $entityId): array;

    /**
     * Extra fields for one tax line in $form (efaktur | bppu | bp21 | bpmp). Keys (all optional) are listed in
     * docs/coretax.md, e.g. efaktur `items[]`, `opt`, `unit`, `buyer_address`; bppu/bp21 `document`;
     * bp21/bpmp `ptkp_status`; bpmp `position`. Values given here win over the ones derived from the line.
     *
     * @return array<string, mixed>
     */
    public function lineDetails(JournalTaxLine $line, string $form): array;
}
