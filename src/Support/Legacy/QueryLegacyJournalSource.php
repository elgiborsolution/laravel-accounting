<?php

namespace ESolution\LaravelAccounting\Support\Legacy;

use ESolution\LaravelAccounting\Contracts\LegacyJournalSource;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Legacy journals read from two tables (header + lines) of any connection, described in
 * config('accounting.legacy_sources.<name>'):
 *
 *   'connection' => 'legacy',
 *   'journals' => ['table' => 'es_journals', 'id' => 'id', 'date' => 'trx_date', 'description' => 'description',
 *                  'entity_id' => 'perusahaan_id', 'branch_id' => 'cabang_id', 'soft_delete' => 'deleted_at'],
 *   'lines' => ['table' => 'es_journal_details', 'journal_id' => 'journals_id', 'account_code' => 'gl_account_code',
 *               'debit' => 'total_debit', 'credit' => 'total_kredit', 'description' => 'description',
 *               'project_id' => 'project_id', 'soft_delete' => 'deleted_at'],
 *
 * Table and column names come from config only (never from input). Optional keys may be omitted.
 */
class QueryLegacyJournalSource implements LegacyJournalSource
{
    protected const HEADER = ['id', 'date', 'description', 'entity_id', 'branch_id'];

    protected const LINE = ['journal_id', 'account_code', 'debit', 'credit', 'description', 'project_id', 'cost_center_id', 'counterparty_type', 'counterparty_id'];

    public function __construct(protected string $name, protected array $config, protected int $chunk = 500)
    {
        foreach (['journals' => ['table', 'id', 'date'], 'lines' => ['table', 'journal_id', 'account_code', 'debit', 'credit']] as $part => $keys) {
            foreach ($keys as $key) {
                if (! is_string($config[$part][$key] ?? null) || $config[$part][$key] === '') {
                    throw new InvalidArgumentException(Trans::get('integration.legacy.source_config', ['source' => $name, 'key' => "{$part}.{$key}"]));
                }
            }
        }
    }

    public function name(): string
    {
        return substr($this->name, 0, 40);
    }

    public function journals(?string $from = null, ?string $to = null): iterable
    {
        $db = DB::connection($this->config['connection'] ?? null);
        $h = $this->config['journals'];
        $l = $this->config['lines'];

        $headers = $db->table($h['table'])->select($this->columns($h, self::HEADER))
            ->when($h['soft_delete'] ?? null, fn ($q, $column) => $q->whereNull($column))
            ->when($from, fn ($q) => $q->whereDate($h['date'], '>=', Carbon::parse($from)->toDateString()))
            ->when($to, fn ($q) => $q->whereDate($h['date'], '<=', Carbon::parse($to)->toDateString()));

        // Keyset paging on the legacy id (no OFFSET scans on a big ledger); journals come in legacy id order.
        foreach ($headers->lazyById($this->chunk, $h['id'], 'id')->chunk($this->chunk) as $chunk) {
            $lines = $db->table($l['table'])->select($this->columns($l, self::LINE))
                ->whereIn($l['journal_id'], $chunk->pluck('id')->all())
                ->when($l['soft_delete'] ?? null, fn ($q, $column) => $q->whereNull($column))
                ->get()->groupBy(fn ($line) => (string) $line->journal_id);

            foreach ($chunk as $header) {
                yield new LegacyJournal(
                    (string) $header->id,
                    Carbon::parse($header->date)->toDateString(),
                    isset($header->description) ? (string) $header->description : null,
                    $lines->get((string) $header->id, collect())->map(fn ($line) => array_map(
                        fn ($v) => $v === null ? null : (string) $v,
                        array_diff_key((array) $line, ['journal_id' => true])
                    ))->values()->all(),
                    isset($header->entity_id) ? (string) $header->entity_id : null,
                    isset($header->branch_id) ? (string) $header->branch_id : null,
                );
            }
        }
    }

    /** "column as alias" for the configured keys. */
    protected function columns(array $map, array $keys): array
    {
        $columns = [];
        foreach ($keys as $key) {
            if (is_string($map[$key] ?? null) && $map[$key] !== '') {
                $columns[] = $map[$key].' as '.$key;
            }
        }

        return $columns;
    }
}
