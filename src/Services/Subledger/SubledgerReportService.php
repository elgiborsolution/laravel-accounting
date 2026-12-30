<?php

namespace ESolution\LaravelAccounting\Services\Subledger;

use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Models\JournalEntryDetail;
use ESolution\LaravelAccounting\Models\Subledger\OpenItem;
use ESolution\LaravelAccounting\Models\Subledger\OpenItemAllocation;
use ESolution\LaravelAccounting\Support\DateRange;
use ESolution\LaravelAccounting\Support\Money;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * AR/AP reports from open items (5.1 G5b): Umur Piutang / Umur Utang (aging as of a date, by counterparty), Kartu
 * Piutang / Kartu Utang (statement of account) and the subledger-vs-control-account check used by the doctor.
 * Amounts are decimal strings; a receivable balance is debit - credit, a payable balance credit - debit.
 */
class SubledgerReportService
{
    public const FILTERS = ['entity_id', 'branch_id', 'account_id', 'counterparty_type', 'counterparty_id'];

    /**
     * Aging as of $asOf: open charges bucketed by days past due (Belum Jatuh Tempo, 1-30, ...), unapplied
     * settlements (payments / credit notes not yet allocated) in their own column; total = subledger balance.
     *
     * @param  list<int|string>|null  $buckets  upper bounds in days (default accounting.subledger.aging_buckets)
     */
    public function aging(string $kind, string $asOf, array $filters = [], ?array $buckets = null, bool $detail = false): array
    {
        $kind = $this->kind($kind);
        $date = Carbon::parse($asOf)->startOfDay();
        $bounds = $this->bounds($buckets ?? (array) config('accounting.subledger.aging_buckets', [30, 60, 90]));
        $columns = $this->bucketColumns($bounds);
        $zero = array_fill_keys(array_merge(array_keys($columns), ['unapplied', 'total']), Money::of(0));

        $rows = [];
        $items = [];
        foreach ($this->openAt($kind, $date, $filters) as [$item, $open]) {
            $key = $item->counterparty_type.'|'.$item->counterparty_id;
            $rows[$key] ??= ['counterparty_type' => $item->counterparty_type, 'counterparty_id' => $item->counterparty_id] + $zero;
            $days = (int) $item->due_date->copy()->startOfDay()->diffInDays($date, false);
            $column = $item->isCharge() ? $this->bucketFor($days, $bounds) : 'unapplied';
            $signed = $item->isCharge() ? $open : Money::sub('0', $open);
            $rows[$key][$column] = Money::add($rows[$key][$column], $column === 'unapplied' ? $open : $signed);
            $rows[$key]['total'] = Money::add($rows[$key]['total'], $signed);
            if ($detail) {
                $items[] = [
                    'id' => $item->id, 'journal_entry_id' => $item->journal_entry_id, 'counterparty_type' => $item->counterparty_type,
                    'counterparty_id' => $item->counterparty_id, 'document_ref' => $item->document_ref, 'trx_date' => $item->trx_date->toDateString(),
                    'due_date' => $item->due_date->toDateString(), 'days_overdue' => max(0, $days), 'bucket' => $column, 'open_amount' => $signed,
                ];
            }
        }

        ksort($rows);
        $rows = array_values($rows);
        $totals = $zero;
        foreach ($rows as $row) {
            foreach ($totals as $column => $value) {
                $totals[$column] = Money::add($value, $row[$column]);
            }
        }

        return [
            'report' => $kind.'_aging',
            'title' => Trans::get('subledger.titles.'.$kind.'_aging'),
            'as_of' => $date->toDateString(),
            'buckets' => array_map(fn ($key, $label) => ['key' => $key, 'label' => $label], array_keys($columns), $columns),
            'rows' => $rows,
            'totals' => $totals,
        ] + ($detail ? ['items' => $items] : []);
    }

    /**
     * Kartu Piutang / Kartu Utang: saldo awal, every subledger line of the counterparty in [from, to] with a running
     * balance, saldo akhir.
     */
    public function statementOfAccount(string $kind, string $counterpartyId, string $from, string $to, array $filters = []): array
    {
        $kind = $this->kind($kind);
        $filters = ['counterparty_id' => $counterpartyId] + $filters;
        $opening = Money::of(0);
        foreach ($this->items($kind, $filters)->where('trx_date', '<', Carbon::parse($from)->toDateString())->get(['side', 'amount']) as $item) {
            $opening = Money::add($opening, $this->signed($kind, $item));
        }

        $items = DateRange::apply($this->items($kind, $filters), 'trx_date', $from, $to)->orderBy('trx_date')->orderBy('created_at')->orderBy('id')->get();
        $journals = JournalEntry::query()->whereIn('id', $items->pluck('journal_entry_id')->unique())->get(['id', 'journal_no', 'description'])->keyBy('id');
        $lines = JournalEntryDetail::query()->whereIn('id', $items->pluck('journal_entry_detail_id'))->pluck('description', 'id');

        $balance = $opening;
        $debit = $credit = Money::of(0);
        $rows = [];
        foreach ($items as $item) {
            $amount = Money::of($item->amount);
            $balance = Money::add($balance, $this->signed($kind, $item));
            $item->side === 'D' ? $debit = Money::add($debit, $amount) : $credit = Money::add($credit, $amount);
            $rows[] = [
                'trx_date' => $item->trx_date->toDateString(),
                'journal_no' => $journals->get($item->journal_entry_id)?->journal_no,
                'document_ref' => $item->document_ref,
                'description' => $lines->get($item->journal_entry_detail_id) ?? $journals->get($item->journal_entry_id)?->description,
                'due_date' => $item->isCharge() ? $item->due_date->toDateString() : null,
                'debit' => $item->side === 'D' ? $amount : Money::of(0),
                'credit' => $item->side === 'K' ? $amount : Money::of(0),
                'balance' => $balance,
                'open_amount' => Money::of($item->open_amount),
                'item_id' => $item->id,
            ];
        }

        return [
            'report' => $kind.'_statement',
            'title' => Trans::get('subledger.titles.'.$kind.'_statement'),
            'counterparty_type' => $filters['counterparty_type'] ?? null,
            'counterparty_id' => $counterpartyId,
            'from' => Carbon::parse($from)->toDateString(),
            'to' => Carbon::parse($to)->toDateString(),
            'opening_balance' => $opening,
            'rows' => $rows,
            'totals' => ['debit' => $debit, 'credit' => $credit, 'closing_balance' => $balance],
        ];
    }

    /**
     * Open-item query of a kind with filters (paginated by the controller).
     *
     * @return Builder<OpenItem>
     */
    public function items(string $kind, array $filters = []): Builder
    {
        $query = OpenItem::query();
        $query->where($query->qualifyColumn('kind'), $this->kind($kind));
        foreach (array_intersect_key($filters, array_flip(self::FILTERS)) as $column => $value) {
            if ($value !== null && $value !== '') {
                $query->where($query->qualifyColumn($column), (string) $value);
            }
        }

        return $query;
    }

    /**
     * Subledger total vs GL control account, per subledger account: open items' net open amount against the posted
     * lines' balance. A difference means lines without open items (run accounting:open-items:backfill).
     *
     * @return list<array{account_id: string, kind: string, subledger: string, ledger: string, difference: string}>
     */
    public function controlDifferences(): array
    {
        $accounts = app(OpenItemService::class)->accounts();
        if ($accounts === []) {
            return [];
        }

        $subledger = [];
        foreach (OpenItem::query()->whereIn('account_id', array_keys($accounts))->groupBy('account_id', 'side')
            ->selectRaw('account_id, side, SUM(open_amount) as total')->toBase()->get() as $row) {
            $amount = Money::of($row->total ?? 0);
            $subledger[$row->account_id] = Money::add($subledger[$row->account_id] ?? '0', $row->side === 'D' ? $amount : Money::sub('0', $amount));
        }

        $headers = (new JournalEntry)->getTable();
        $lines = (new JournalEntryDetail)->getTable();
        $query = JournalEntryDetail::query();
        $col = fn (string $column) => $query->getGrammar()->wrap($lines.'.'.$column); // applies the connection prefix
        $ledger = OpenItemService::withoutExcludedSources($query->join($headers, $headers.'.id', '=', $lines.'.journal_entry_id'), $headers)
            ->whereIn($headers.'.status', JournalStatus::ledgerValues())->whereIn($lines.'.account_id', array_keys($accounts))
            ->groupBy($lines.'.account_id')->selectRaw("{$col('account_id')} as account_id, SUM({$col('debit')}) as debit, SUM({$col('credit')}) as credit")
            ->toBase()->get()->keyBy('account_id');

        $out = [];
        foreach ($accounts as $accountId => $account) {
            $gl = Money::sub(Money::of($ledger->get($accountId)->debit ?? 0), Money::of($ledger->get($accountId)->credit ?? 0));
            $sub = $subledger[$accountId] ?? Money::of(0);
            if (Money::cmp($gl, $sub) !== 0) {
                $out[] = ['account_id' => (string) $accountId, 'kind' => $account['kind'], 'subledger' => $sub, 'ledger' => $gl, 'difference' => Money::sub($gl, $sub)];
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ internals

    /**
     * Items open at $date with their open amount then: allocations count when effective on/before the date and not
     * released by then. Only items whose open amount can differ from today's are read; allocation totals are summed
     * in SQL (joined subqueries, no id lists: bind limits) and items stream in pages of 1000.
     *
     * @return \Generator<int, array{0: OpenItem, 1: string}>
     */
    protected function openAt(string $kind, Carbon $date, array $filters): \Generator
    {
        // Half-open bounds (SQLite stores dates with a time part): "> day" is ">= next", "<= day" is "< next".
        $next = $date->copy()->addDay()->toDateString();
        $changed = fn (string $column) => OpenItemAllocation::query()->select($column)
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('effective_date', '>=', $next)->whereNull('released_on'))
                ->orWhere(fn ($q) => $q->where('released_on', '>=', $next)->where('effective_date', '<', $next)));
        $active = fn (string $column) => OpenItemAllocation::query()->where('effective_date', '<', $next)
            ->where(fn ($q) => $q->whereNull('released_on')->orWhere('released_on', '>=', $next))
            ->groupBy($column)->select($column.' as item_id')->selectRaw('SUM(amount) as allocated');

        $table = (new OpenItem)->getTable();
        $items = $this->items($kind, $filters)->where($table.'.trx_date', '<', $next)
            ->where(fn ($q) => $q->where($table.'.open_amount', '<>', 0)->orWhereIn($table.'.id', $changed('debit_item_id'))->orWhereIn($table.'.id', $changed('credit_item_id')))
            ->leftJoinSub($active('debit_item_id'), 'alloc_d', 'alloc_d.item_id', '=', $table.'.id')
            ->leftJoinSub($active('credit_item_id'), 'alloc_c', 'alloc_c.item_id', '=', $table.'.id')
            // Not selectRaw: the grammar prefixes the subquery aliases too (connection table prefix).
            ->select($table.'.*', 'alloc_d.allocated as allocated_debit', 'alloc_c.allocated as allocated_credit')
            ->orderBy($table.'.trx_date')->orderBy($table.'.id');

        foreach ($items->lazy(1000) as $item) {
            $allocated = Money::of(($item->side === 'D' ? $item->getAttribute('allocated_debit') : $item->getAttribute('allocated_credit')) ?? 0);
            $open = Money::sub(Money::of($item->amount), $allocated);
            if (! Money::isZero($open)) {
                yield [$item, $open];
            }
        }
    }

    protected function signed(string $kind, OpenItem $item): string
    {
        $amount = Money::of($item->amount);

        return ($item->side === 'D') === ($kind === OpenItem::RECEIVABLE) ? $amount : Money::sub('0', $amount);
    }

    /** @return list<int> strictly increasing positive day bounds */
    protected function bounds(array $buckets): array
    {
        $bounds = array_map(fn ($b) => is_numeric($b) ? (int) $b : 0, array_values($buckets));
        foreach ($bounds as $i => $bound) {
            if ($bound < 1 || ($i > 0 && $bound <= $bounds[$i - 1])) {
                throw ValidationException::withMessages(['buckets' => [Trans::get('subledger.errors.buckets_invalid')]]);
            }
        }
        if ($bounds === [] || count($bounds) > 12) {
            throw ValidationException::withMessages(['buckets' => [Trans::get('subledger.errors.buckets_invalid')]]);
        }

        return $bounds;
    }

    /** @return array<string, string> column key => label (not_due, d1_30, ..., over_90) */
    protected function bucketColumns(array $bounds): array
    {
        $columns = ['not_due' => Trans::get('subledger.buckets.not_due')];
        $from = 1;
        foreach ($bounds as $bound) {
            $columns["d{$from}_{$bound}"] = Trans::get('subledger.buckets.range', ['from' => $from, 'to' => $bound]);
            $from = $bound + 1;
        }
        $last = end($bounds);
        $columns["over_{$last}"] = Trans::get('subledger.buckets.over', ['days' => $last]);

        return $columns;
    }

    protected function bucketFor(int $days, array $bounds): string
    {
        if ($days <= 0) {
            return 'not_due';
        }
        $from = 1;
        foreach ($bounds as $bound) {
            if ($days <= $bound) {
                return "d{$from}_{$bound}";
            }
            $from = $bound + 1;
        }

        return 'over_'.end($bounds);
    }

    protected function kind(string $kind): string
    {
        if (! in_array($kind, [OpenItem::RECEIVABLE, OpenItem::PAYABLE], true)) {
            throw ValidationException::withMessages(['kind' => [Trans::get('subledger.errors.kind_invalid')]]);
        }

        return $kind;
    }
}
