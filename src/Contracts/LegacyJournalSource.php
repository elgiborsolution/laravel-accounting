<?php

namespace ESolution\LaravelAccounting\Contracts;

use ESolution\LaravelAccounting\Support\Legacy\LegacyJournal;

/**
 * A legacy ledger to adopt (`accounting:import-legacy`): iterates its journals with their lines. Implementations:
 * Support\Legacy\CsvLegacyJournalSource and Support\Legacy\QueryLegacyJournalSource (config accounting.legacy_sources);
 * bind your own for other shapes (pass its class name as the command's source).
 */
interface LegacyJournalSource
{
    /** Stable source name, part of every imported journal's idempotency key (e.g. "financia"). Max 40 chars. */
    public function name(): string;

    /**
     * Journals dated from..to (inclusive, Y-m-d, null = open) in a stable order (the CSV source: date then legacy id;
     * the query source: legacy id, keyset paging). Order does not change what is imported.
     *
     * @return iterable<LegacyJournal>
     */
    public function journals(?string $from = null, ?string $to = null): iterable;
}
