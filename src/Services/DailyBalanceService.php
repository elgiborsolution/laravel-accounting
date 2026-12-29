<?php

namespace ESolution\LaravelAccounting\Services;

use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Models\JournalEntryDetail;
use ESolution\LaravelAccounting\Support\AccountingConnectionResolver;
use ESolution\LaravelAccounting\Support\AccountingTableResolver;
use ESolution\LaravelAccounting\Support\AccountingTenancy;
use ESolution\LaravelAccounting\Support\DateRange;
use ESolution\LaravelAccounting\Support\Dimensions;
use ESolution\LaravelAccounting\Support\Money;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * acc_daily_balances: posted debit/credit per tenant x account x date x tracked dimensions x closing flag.
 * Written when a journal becomes posted (JournalEntry "updated" hook, same transaction); reversed journals stay
 * in it (their reversal offsets them). Read by AccountBalanceService instead of scanning journal lines.
 */
class DailyBalanceService
{
    public function __construct(
        protected AccountingConnectionResolver $connections,
        protected AccountingTableResolver $tables
    ) {}

    /** Add a newly posted journal's lines. Atomic increments, safe under concurrent posting. */
    public function applyJournal(JournalEntry $journal): void
    {
        $tracked = Dimensions::tracked();
        $lines = JournalEntryDetail::query()->where('journal_entry_id', $journal->getKey())->get();
        $groups = [];

        foreach ($lines as $line) {
            $key = $this->key(
                AccountingTenancy::columnMode() ? (string) $journal->getAttribute(AccountingTenancy::COLUMN) : '',
                (string) $line->account_id,
                $journal->trx_date->toDateString(),
                ['entity' => $journal->entity_id, 'branch' => $journal->branch_id, 'project' => $line->project_id, 'cost_center' => $line->cost_center_id],
                $tracked,
                $journal->source_type === ClosingService::CLOSING_SOURCE_TYPE
            );
            $id = implode("\x1f", $key);

            $groups[$id] ??= ['key' => $key, 'debit' => Money::of(0), 'credit' => Money::of(0), 'count' => 0];
            $groups[$id]['debit'] = Money::add($groups[$id]['debit'], Money::of($line->getRawOriginal('debit') ?? 0));
            $groups[$id]['credit'] = Money::add($groups[$id]['credit'], Money::of($line->getRawOriginal('credit') ?? 0));
            $groups[$id]['count']++;
        }

        $db = $this->db();
        $table = $this->tables->table('daily_balances');
        // Same row order in every transaction: concurrent postings cannot deadlock on each other's rows (MySQL).
        ksort($groups, SORT_STRING);

        foreach ($groups as $group) {
            // insertOrIgnore: a concurrent first insert of the same key must not abort the transaction (PostgreSQL).
            $db->table($table)->insertOrIgnore($group['key'] + ['debit' => 0, 'credit' => 0, 'line_count' => 0, 'updated_at' => now()]);
            $db->table($table)->where($group['key'])->incrementEach(
                ['debit' => $group['debit'], 'credit' => $group['credit'], 'line_count' => $group['count']],
                ['updated_at' => now()]
            );
        }
    }

    /**
     * Rebuild from posted/reversed journal lines. Null dates = whole ledger. $allTenants (column mode only, e.g.
     * migrations and the rebuild command without --tenant) rebuilds every tenant; otherwise the current tenant.
     *
     * @return int rows written
     */
    public function rebuild(?Carbon $from = null, ?Carbon $to = null, bool $allTenants = false): int
    {
        $db = $this->db();
        $headers = $this->tables->table('journal_entries');
        $lines = $this->tables->table('journal_entry_details');
        $table = $this->tables->table('daily_balances');
        $scoped = AccountingTenancy::columnMode() && ! $allTenants;

        $ledger = $db->table($headers)->whereIn('status', JournalStatus::ledgerValues());
        if ($scoped) {
            AccountingTenancy::scope($ledger);
        }

        $from ??= ($min = (clone $ledger)->min('trx_date')) ? Carbon::parse($min) : null;
        $to ??= ($max = (clone $ledger)->max('trx_date')) ? Carbon::parse($max) : null;

        if (! $from || ! $to) {
            // Empty ledger: nothing may remain in the table.
            $delete = $db->table($table);
            $scoped ? AccountingTenancy::scope($delete)->delete() : $delete->delete();

            return 0;
        }

        $tracked = Dimensions::tracked();
        $grammar = $db->getQueryGrammar();
        $written = 0;

        // Month by month, each in one transaction holding the month's fiscal period row lock: posting takes the
        // same lock, so no posting lands between the delete and the insert, and a crash leaves no gap.
        for ($month = $from->copy()->startOfMonth(); $month->lte($to); $month->addMonth()) {
            $start = $month->copy()->max($from)->toDateString();
            $end = $month->copy()->endOfMonth()->min($to)->toDateString();

            $written += $db->transaction(function () use ($db, $table, $headers, $lines, $scoped, $start, $end, $month, $tracked, $grammar) {
                $this->lockPeriod($db, $month, $scoped);

                $delete = $db->table($table)->whereBetween('balance_date', [$start, $end]);
                if ($scoped) {
                    AccountingTenancy::scope($delete);
                }
                $delete->delete();

                $query = $db->table($lines)
                    ->join($headers, $headers.'.id', '=', $lines.'.journal_entry_id')
                    ->whereIn($headers.'.status', JournalStatus::ledgerValues());
                DateRange::apply($query, $headers.'.trx_date', $start, $end);
                if ($scoped) {
                    AccountingTenancy::scope($query, $headers);
                }

                $groupColumns = [$headers.'.tenant_id', $lines.'.account_id', $headers.'.trx_date', $headers.'.source_type',
                    $headers.'.entity_id', $headers.'.branch_id', $lines.'.project_id', $lines.'.cost_center_id'];

                $rows = $query->groupBy($groupColumns)
                    ->select($groupColumns)
                    ->selectRaw('SUM('.$grammar->wrap($lines.'.debit').') as sum_debit')
                    ->selectRaw('SUM('.$grammar->wrap($lines.'.credit').') as sum_credit')
                    ->selectRaw('COUNT(*) as line_count')
                    ->get();

                // Untracked dimensions and NULL vs '' collapse into one key: merge in PHP.
                $merged = [];
                foreach ($rows as $row) {
                    $key = $this->key(
                        (string) ($row->tenant_id ?? ''),
                        (string) $row->account_id,
                        Carbon::parse($row->trx_date)->toDateString(),
                        ['entity' => $row->entity_id, 'branch' => $row->branch_id, 'project' => $row->project_id, 'cost_center' => $row->cost_center_id],
                        $tracked,
                        $row->source_type === ClosingService::CLOSING_SOURCE_TYPE
                    );
                    $id = implode("\x1f", $key);
                    $merged[$id] ??= $key + ['debit' => Money::of(0), 'credit' => Money::of(0), 'line_count' => 0, 'updated_at' => now()];
                    $merged[$id]['debit'] = Money::add($merged[$id]['debit'], Money::of($row->sum_debit ?? 0));
                    $merged[$id]['credit'] = Money::add($merged[$id]['credit'], Money::of($row->sum_credit ?? 0));
                    $merged[$id]['line_count'] += (int) $row->line_count;
                }

                foreach (array_chunk(array_values($merged), 500) as $chunk) {
                    $db->table($table)->insert($chunk);
                }

                return count($merged);
            });
        }

        return $written;
    }

    /**
     * Posted totals per account from the daily table, or null when a filter is on an untracked dimension
     * (the caller then reads journal lines).
     *
     * @param  list<string>|null  $accountIds  null = every account
     * @param  array<string, string>  $filters  dimension column => value (Dimensions::filters())
     * @return Collection<array-key, \stdClass>|null rows keyed by account_id (account_id, total_debit, total_credit)
     */
    public function totals(?array $accountIds, Carbon $from, Carbon $to, array $filters = [], bool $excludeClosing = false): ?Collection
    {
        if (! Dimensions::dailyCanAnswer($filters)) {
            return null;
        }

        $db = $this->db();
        $table = $this->tables->table('daily_balances');
        $grammar = $db->getQueryGrammar();

        $query = $db->table($table)
            ->when($accountIds !== null, fn ($q) => $q->whereIn('account_id', $accountIds))
            ->whereBetween('balance_date', [$from->toDateString(), $to->toDateString()])
            ->when($excludeClosing, fn ($q) => $q->where('is_closing', false))
            ->groupBy('account_id')
            ->select('account_id')
            ->selectRaw('SUM('.$grammar->wrap('debit').') as total_debit')
            ->selectRaw('SUM('.$grammar->wrap('credit').') as total_credit');

        foreach ($filters as $column => $value) {
            $query->where($column, $value);
        }

        return AccountingTenancy::scope($query)->get()->keyBy('account_id');
    }

    /** Unique key of a daily row; untracked dimensions are ''. */
    protected function key(string $tenant, string $accountId, string $date, array $dimensions, array $tracked, bool $closing): array
    {
        $key = ['tenant_id' => $tenant, 'account_id' => $accountId, 'balance_date' => $date];

        foreach (Dimensions::COLUMNS as $dimension => [$column]) {
            $key[$column] = in_array($dimension, $tracked, true) ? (string) ($dimensions[$dimension] ?? '') : '';
        }

        return $key + ['is_closing' => $closing];
    }

    /** Lock the month's fiscal period row(s), as JournalService::checkPeriodLocked() does when posting. */
    protected function lockPeriod(Connection $db, Carbon $month, bool $scoped): void
    {
        // Posting creates the month's period row before locking it, so a month with journals has one.
        // shortcut: the very first posting into a month (row not yet created) can still race a rebuild of it.
        $periods = $db->table($this->tables->table('fiscal_periods'))->where('year', $month->year)->where('month', $month->month);
        if ($scoped) {
            AccountingTenancy::scope($periods);
        }
        $periods->lockForUpdate()->get();
    }

    protected function db(): Connection
    {
        return \Illuminate\Support\Facades\DB::connection($this->connections->resolveTransactionDataConnection());
    }
}
