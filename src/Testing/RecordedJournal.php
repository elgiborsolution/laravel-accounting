<?php

namespace ESolution\LaravelAccounting\Testing;

use ESolution\LaravelAccounting\Support\Money;

/**
 * A journal recorded by Accounting::fake(). `service` is the service code (MANUAL_JOURNAL for journalManual());
 * each line: mapping_key (null for manual), role, account (template account code or the given account_id),
 * debit, credit, description, tax_lines (as sent), plus any line dimensions sent.
 */
final class RecordedJournal
{
    /** @param  list<array<string, mixed>>  $lines */
    public function __construct(
        public readonly string $id,
        public readonly string $journalNo,
        public readonly string $service,
        public readonly string $date,
        public string $status,
        public readonly array $lines,
        public readonly array $data,
        public readonly ?string $reversalOf = null,
    ) {}

    /** Amount of the line with this mapping key (or account code), null when absent. */
    public function amount(string $mappingKeyOrAccount): ?string
    {
        foreach ($this->lines as $line) {
            if ($line['mapping_key'] === $mappingKeyOrAccount || $line['account'] === $mappingKeyOrAccount) {
                return Money::isZero($line['debit']) ? $line['credit'] : $line['debit'];
            }
        }

        return null;
    }

    public function totalDebit(): string
    {
        return Money::sum(array_column($this->lines, 'debit'));
    }

    public function totalCredit(): string
    {
        return Money::sum(array_column($this->lines, 'credit'));
    }

    public function isBalanced(): bool
    {
        return count($this->lines) >= 2 && ! Money::isZero($this->totalDebit()) && Money::cmp($this->totalDebit(), $this->totalCredit()) === 0;
    }

    /** @return list<array<string, mixed>> */
    public function taxLines(): array
    {
        $taxLines = [];
        foreach ($this->lines as $line) {
            array_push($taxLines, ...($line['tax_lines'] ?? []));
        }

        return $taxLines;
    }
}
