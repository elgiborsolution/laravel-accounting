<?php

namespace ESolution\LaravelAccounting\Support\Legacy;

/**
 * One legacy journal. Lines: list of [account_code (legacy code), debit, credit, description?, project_id?,
 * cost_center_id?, counterparty_type?, counterparty_id?]; amounts are decimal strings in the book currency.
 */
final class LegacyJournal
{
    /** @param  list<array<string, string|null>>  $lines */
    public function __construct(
        public readonly string $id,
        public readonly string $date,
        public readonly ?string $description,
        public readonly array $lines,
        public readonly ?string $entityId = null,
        public readonly ?string $branchId = null,
    ) {}
}
