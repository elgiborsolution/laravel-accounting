<?php

namespace ESolution\LaravelAccounting\Support\Legacy;

use ESolution\LaravelAccounting\Contracts\LegacyJournalSource;
use ESolution\LaravelAccounting\Support\Csv;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * Legacy journals from a CSV with one row per journal line: legacy_id, date (Y-m-d), account_code, debit, credit,
 * optional description (journal), line_description, entity_id, branch_id, project_id, cost_center_id,
 * counterparty_type, counterparty_id. Rows of one legacy_id need not be adjacent.
 */
class CsvLegacyJournalSource implements LegacyJournalSource
{
    /** $name: stable source id (not the file name: a renamed export must not import everything again). */
    public function __construct(protected string $path, protected string $name) {}

    public function name(): string
    {
        return $this->name;
    }

    public function journals(?string $from = null, ?string $to = null): iterable
    {
        // shortcut: the whole file is grouped in memory; stream it for files beyond a few hundred thousand lines.
        $groups = [];
        foreach (Csv::read($this->path, ['legacy_id', 'date', 'account_code', 'debit', 'credit']) as $line => $row) {
            $date = Csv::date($row['date']);
            if ($row['legacy_id'] === '' || $date === null) {
                throw new InvalidArgumentException(Trans::get('integration.legacy.csv_row_invalid', ['line' => $line]));
            }
            // Same amount rules as opening balances: plain digits, '.' decimals, no thousands separator.
            foreach (['debit', 'credit'] as $column) {
                $amount = Csv::amount($row[$column]);
                if ($amount === null) {
                    throw new InvalidArgumentException(Trans::get('integration.csv.thousands', ['line' => $line, 'value' => $row[$column]]));
                }
                $row[$column] = $amount;
            }
            $groups[$row['legacy_id']] ??= ['date' => $date, 'description' => $row['description'] ?? null, 'entity' => $row['entity_id'] ?? null, 'branch' => $row['branch_id'] ?? null, 'lines' => []];
            $groups[$row['legacy_id']]['lines'][] = [
                'account_code' => $row['account_code'],
                'debit' => $row['debit'],
                'credit' => $row['credit'],
                'description' => ($row['line_description'] ?? '') ?: null,
                'project_id' => ($row['project_id'] ?? '') ?: null,
                'cost_center_id' => ($row['cost_center_id'] ?? '') ?: null,
                'counterparty_type' => ($row['counterparty_type'] ?? '') ?: null,
                'counterparty_id' => ($row['counterparty_id'] ?? '') ?: null,
            ];
        }

        uksort($groups, fn ($a, $b) => [$groups[$a]['date'], (string) $a] <=> [$groups[$b]['date'], (string) $b]);

        foreach ($groups as $id => $group) {
            if (($from !== null && $group['date'] < Carbon::parse($from)->toDateString()) || ($to !== null && $group['date'] > Carbon::parse($to)->toDateString())) {
                continue;
            }

            yield new LegacyJournal((string) $id, $group['date'], $group['description'] ?: null, $group['lines'], $group['entity'] ?: null, $group['branch'] ?: null);
        }
    }
}
