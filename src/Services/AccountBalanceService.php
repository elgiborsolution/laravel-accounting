<?php

namespace ESolution\LaravelAccounting\Services;

use ESolution\LaravelAccounting\Support\DateRange;
use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Repositories\AccountRepository;
use ESolution\LaravelAccounting\Models\MonthlyBalance;
use ESolution\LaravelAccounting\Repositories\AccountCategoryRepository;
use ESolution\LaravelAccounting\Repositories\FiscalPeriodRepository;
use ESolution\LaravelAccounting\Support\AccountingConnectionResolver;
use ESolution\LaravelAccounting\Support\AccountingTableResolver;
use ESolution\LaravelAccounting\Support\AccountingTenancy;
use ESolution\LaravelAccounting\Support\Dimensions;
use ESolution\LaravelAccounting\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AccountBalanceService
{
    public function __construct(
        protected AccountCategoryRepository $categories,
        protected AccountRepository $accounts,
        protected FiscalPeriodRepository $periods,
        protected AccountingConnectionResolver $connections,
        protected AccountingTableResolver $tables
    ) {
    }

    /**
     * Balances per account for a month as exact decimal strings (API output); same as getExactBalances().
     */
    public function getBalances(array $accountIds, ?int $year = null, ?int $month = null, array $filters = []): Collection
    {
        return $this->getExactBalances($accountIds, $year, $month, $filters);
    }

    /**
     * Balances per account for a month as decimal strings:
     * opening_balance, total_debit, total_credit, ending_balance (normal-side signed).
     * Uses the closed monthly snapshot when present, otherwise the latest earlier
     * snapshot plus posted journal lines, so open months are always current.
     *
     * $filters (dimension column => value, see Support\Dimensions::filters()): balances of that slice only,
     * from acc_daily_balances (or journal lines for untracked dimensions); monthly snapshots are per account
     * and are not used then.
     *
     * @return Collection<string, array{opening_balance: string, total_debit: string, total_credit: string, ending_balance: string}>
     */
    public function getExactBalances(array $accountIds, ?int $year = null, ?int $month = null, array $filters = []): Collection
    {
        $accountIds = collect($accountIds)
            ->filter()
            ->map(fn ($id) => (string) $id)
            ->unique()
            ->values();

        if ($accountIds->isEmpty()) {
            return collect();
        }

        [$year, $month] = $this->resolvePeriod($year, $month);
        $periodStart = Carbon::create($year, $month, 1)->startOfDay();
        $periodEnd = Carbon::create($year, $month, 1)->endOfMonth()->endOfDay();

        $accountRecords = $this->accounts->findManyByIds($accountIds);
        $categoryTypes = $this->categories->allOrdered()->pluck('type', 'id');

        if (($filters = Dimensions::onlyKnown($filters)) !== []) {
            return $this->filteredBalances($accountIds, $accountRecords, $categoryTypes, $periodStart, $periodEnd, $filters);
        }

        $currentBalances = MonthlyBalance::query()
            ->whereIn('account_id', $accountIds)
            ->where('fiscal_year', $year)
            ->where('fiscal_month', $month)
            ->get()
            ->keyBy('account_id');

        $missingIds = $accountIds->reject(fn (string $accountId) => $currentBalances->has($accountId))->values();
        $previousBalances = $this->loadPreviousBalances($missingIds, $year, $month);
        $currentTotals = $this->loadJournalTotals($missingIds->all(), $periodStart, $periodEnd);

        $carryForwardTotals = collect();
        $latestJournalDate = $this->periods->resolveEarliestJournalDate();
        $carryStartFallback = $latestJournalDate ?: $periodStart;
        $carryEnd = $periodStart->copy()->subDay()->endOfDay();

        if ($missingIds->isNotEmpty() && $carryStartFallback->lte($carryEnd)) {
            $carryGroups = $this->groupMissingAccountsByPreviousPeriod($missingIds, $previousBalances);

            foreach ($carryGroups as $group) {
                $startDate = $group['start_date'];
                if ($startDate->lte($carryEnd)) {
                    $totals = $this->loadJournalTotals($group['account_ids'], $startDate, $carryEnd);
                    $carryForwardTotals = $carryForwardTotals->merge($totals);
                }
            }
        }

        return $accountIds->mapWithKeys(function (string $accountId) use (
            $accountRecords,
            $currentBalances,
            $previousBalances,
            $currentTotals,
            $carryForwardTotals,
            $categoryTypes,
            $periodStart,
            $periodEnd
        ) {
            $currentBalance = $currentBalances->get($accountId);

            if ($currentBalance) {
                return [$accountId => $this->formatMonthlyBalance($currentBalance)];
            }

            $categoryId = $accountRecords->get($accountId)?->category_id;
            $categoryType = $this->normalizeCategoryType($categoryTypes->get($categoryId, 'ASSET'));
            $isDebitNormal = in_array($categoryType, ['ASSET', 'EXPENSE'], true);

            $openingBalance = Money::of(0);
            $previousBalance = $previousBalances->get($accountId);

            if ($previousBalance) {
                $openingBalance = Money::of($previousBalance->getRawOriginal('ending_balance') ?? 0);
            }

            $carryTotals = $carryForwardTotals->get($accountId);
            if ($carryTotals) {
                $openingBalance = Money::applyMovement(
                    $openingBalance,
                    Money::of($carryTotals->total_debit ?? 0),
                    Money::of($carryTotals->total_credit ?? 0),
                    $isDebitNormal
                );
            }

            $periodTotals = $currentTotals->get($accountId);
            $totalDebit = Money::of($periodTotals->total_debit ?? 0);
            $totalCredit = Money::of($periodTotals->total_credit ?? 0);

            $endingBalance = Money::applyMovement($openingBalance, $totalDebit, $totalCredit, $isDebitNormal);

            return [$accountId => [
                'opening_balance' => $openingBalance,
                'total_debit' => $totalDebit,
                'total_credit' => $totalCredit,
                'ending_balance' => $endingBalance,
            ]];
        });
    }

    /**
     * Balances of a dimension slice: everything from movement totals, no snapshots.
     *
     * @return Collection<string, array{opening_balance: string, total_debit: string, total_credit: string, ending_balance: string}>
     */
    protected function filteredBalances(Collection $accountIds, Collection $accountRecords, Collection $categoryTypes, Carbon $periodStart, Carbon $periodEnd, array $filters): Collection
    {
        $earliest = $this->periods->resolveEarliestJournalDate();
        $before = $earliest && $earliest->lt($periodStart)
            ? $this->loadJournalTotals($accountIds->all(), $earliest, $periodStart->copy()->subDay()->endOfDay(), [], $filters)
            : collect();
        $current = $this->loadJournalTotals($accountIds->all(), $periodStart, $periodEnd, [], $filters);

        return $accountIds->mapWithKeys(function (string $accountId) use ($accountRecords, $categoryTypes, $before, $current) {
            $isDebitNormal = in_array($this->normalizeCategoryType($categoryTypes->get($accountRecords->get($accountId)?->category_id, 'ASSET')), ['ASSET', 'EXPENSE'], true);
            $prior = $before->get($accountId);
            $now = $current->get($accountId);

            $opening = Money::applyMovement(Money::of(0), Money::of($prior->total_debit ?? 0), Money::of($prior->total_credit ?? 0), $isDebitNormal);
            $debit = Money::of($now->total_debit ?? 0);
            $credit = Money::of($now->total_credit ?? 0);

            return [$accountId => [
                'opening_balance' => $opening,
                'total_debit' => $debit,
                'total_credit' => $credit,
                'ending_balance' => Money::applyMovement($opening, $debit, $credit, $isDebitNormal),
            ]];
        });
    }

    protected function loadPreviousBalances(Collection $accountIds, int $year, int $month): Collection
    {
        if ($accountIds->isEmpty()) {
            return collect();
        }

        return MonthlyBalance::query()
            ->whereIn('account_id', $accountIds)
            ->where(function ($query) use ($year, $month) {
                $query->where('fiscal_year', '<', $year)
                    ->orWhere(function ($subQuery) use ($year, $month) {
                        $subQuery->where('fiscal_year', $year)
                            ->where('fiscal_month', '<', $month);
                    });
            })
            ->orderByDesc('fiscal_year')
            ->orderByDesc('fiscal_month')
            ->get()
            ->groupBy('account_id')
            ->map(fn (Collection $rows) => $rows->first());
    }

    protected function groupMissingAccountsByPreviousPeriod(Collection $accountIds, Collection $previousBalances): array
    {
        $groups = [];

        foreach ($accountIds as $accountId) {
            $previous = $previousBalances->get($accountId);

            if ($previous) {
                $key = $previous->fiscal_year.'-'.str_pad((string) $previous->fiscal_month, 2, '0', STR_PAD_LEFT);
                $startDate = Carbon::create($previous->fiscal_year, $previous->fiscal_month, 1)->endOfMonth()->addDay()->startOfDay();
            } else {
                $key = '__earliest__';
                $startDate = $this->periods->resolveEarliestJournalDate() ?: Carbon::now()->startOfDay();
            }

            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'account_ids' => [],
                    'start_date' => $startDate,
                ];
            }

            $groups[$key]['account_ids'][] = $accountId;
            if ($startDate->lt($groups[$key]['start_date'])) {
                $groups[$key]['start_date'] = $startDate;
            }
        }

        return $groups;
    }

    /**
     * Posted (incl. reversed) debit/credit sums per account in a date range, from acc_daily_balances.
     * $excludeSourceTypes drops journals by source_type (e.g. YEAR_END_CLOSING for P&L / cash flow); any other
     * type than YEAR_END_CLOSING, or a filter on an untracked dimension, reads journal lines instead.
     * $filters: dimension column => value (Support\Dimensions::filters()).
     */
    public function loadJournalTotals(array $accountIds, Carbon $startDate, Carbon $endDate, array $excludeSourceTypes = [], array $filters = []): Collection
    {
        $accountIds = array_values(array_unique(array_filter($accountIds)));

        if ($accountIds === [] || $startDate->gt($endDate)) {
            return collect();
        }

        $filters = Dimensions::onlyKnown($filters);

        if (array_diff($excludeSourceTypes, [ClosingService::CLOSING_SOURCE_TYPE]) === []) {
            $daily = app(DailyBalanceService::class)->totals($accountIds, $startDate, $endDate, $filters, $excludeSourceTypes !== []);
            if ($daily !== null) {
                return $daily;
            }
        }

        return $this->loadLineTotals($accountIds, $startDate, $endDate, $excludeSourceTypes, $filters);
    }

    /** Same sums read from journal lines (sargable date range on trx_date). */
    protected function loadLineTotals(array $accountIds, Carbon $startDate, Carbon $endDate, array $excludeSourceTypes, array $filters): Collection
    {
        $tablePrefix = $this->tables->tablePrefix();
        $rawTable = $this->tables->rawTable('journal_entry_details', $this->transactionConnection());
        $headers = $tablePrefix.'journal_entries';
        $lines = $tablePrefix.'journal_entry_details';

        $query = DB::connection($this->transactionConnection())
            ->table($lines)
            ->join($headers, $headers.'.id', '=', $lines.'.journal_entry_id')
            ->whereIn($lines.'.account_id', $accountIds)
            ->whereIn($headers.'.status', JournalStatus::ledgerValues());
        DateRange::apply($query, $headers.'.trx_date', $startDate, $endDate);

        foreach ($filters as $column => $value) {
            $query->where((Dimensions::level($column) === 'header' ? $headers : $lines).'.'.$column, $value);
        }

        return AccountingTenancy::scope($query, $headers)
            ->when($excludeSourceTypes !== [], fn ($query) => $query->where(function ($q) use ($tablePrefix, $excludeSourceTypes) {
                $q->whereNull($tablePrefix.'journal_entries.source_type')
                    ->orWhereNotIn($tablePrefix.'journal_entries.source_type', $excludeSourceTypes);
            }))
            ->groupBy($tablePrefix.'journal_entry_details.account_id')
            ->select([
                $tablePrefix.'journal_entry_details.account_id',
                DB::raw('SUM('.$rawTable.'.debit) as total_debit'),
                DB::raw('SUM('.$rawTable.'.credit) as total_credit'),
            ])
            ->get()
            ->keyBy('account_id');
    }

    protected function formatMonthlyBalance(MonthlyBalance $balance): array
    {
        // Raw DB values: the decimal cast stringifies driver floats (SQLite) at `precision` (14 digits).
        return [
            'opening_balance' => Money::of($balance->getRawOriginal('opening_balance') ?? 0),
            'total_debit' => Money::of($balance->getRawOriginal('total_debit') ?? 0),
            'total_credit' => Money::of($balance->getRawOriginal('total_credit') ?? 0),
            'ending_balance' => Money::of($balance->getRawOriginal('ending_balance') ?? 0),
        ];
    }

    protected function resolvePeriod(?int $year, ?int $month): array
    {
        $now = now();
        $year = $year && $year > 0 ? $year : (int) $now->year;
        $month = $month && $month >= 1 && $month <= 12 ? $month : (int) $now->month;

        return [$year, $month];
    }

    protected function normalizeCategoryType(?string $type): string
    {
        return strtoupper($type ?: 'ASSET');
    }

    protected function transactionConnection(): ?string
    {
        return $this->connections->resolveTransactionDataConnection();
    }
}
