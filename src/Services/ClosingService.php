<?php

namespace ESolution\LaravelAccounting\Services;

use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\FiscalPeriod;
use ESolution\LaravelAccounting\Models\MonthlyBalance;
use ESolution\LaravelAccounting\Repositories\AccountCategoryRepository;
use ESolution\LaravelAccounting\Support\AccountingConnectionResolver;
use ESolution\LaravelAccounting\Support\AccountingTableResolver;
use ESolution\LaravelAccounting\Support\Money;
use Exception;
use Illuminate\Support\Carbon;
use ESolution\LaravelAccounting\Support\AccountingCache;
use Illuminate\Support\Facades\DB;

class ClosingService
{
    public function __construct(
        protected AccountCategoryRepository $categories,
        protected AccountingTableResolver $tables
    ) {}

    protected function journalTable(): string
    {
        return $this->tables->table('journal_entries');
    }

    protected function journalDetailTable(): string
    {
        return $this->tables->table('journal_entry_details');
    }

    protected function journalTableRaw(): string
    {
        return $this->tables->connectionTable('journal_entries', $this->transactionConnection());
    }

    protected function journalDetailTableRaw(): string
    {
        return $this->tables->connectionTable('journal_entry_details', $this->transactionConnection());
    }

    protected function wrapTable(string $table): string
    {
        return DB::connection($this->transactionConnection())->getQueryGrammar()->wrapTable($table);
    }

    /**
     * Perform monthly closing.
     */
    public function closeMonth($year, $month, $userId = null)
    {
        return DB::connection($this->transactionConnection())->transaction(function () use ($year, $month, $userId) {
            app(FiscalPeriodService::class)->ensureForDate(Carbon::create($year, $month, 1));

            // 1. Validate fiscal period exists
            // Row lock: postings into this period wait until the close commits.
            $period = FiscalPeriod::where('year', $year)
                ->where('month', $month)
                ->lockForUpdate()
                ->first();

            if (! $period) {
                throw new Exception("Fiscal period {$year}-{$month} not found");
            }

            if ($period->is_closed) {
                throw new Exception("Fiscal period {$year}-{$month} is already closed");
            }

            // 2. Validate journals are balanced
            $journalTable = $this->journalTable();
            $detailTable = $this->journalDetailTable();
            $journalTableWrapped = $this->wrapTable($this->journalTableRaw());
            $detailTableWrapped = $this->wrapTable($this->journalDetailTableRaw());

            $db = DB::connection($this->transactionConnection());

            $totals = $db->table($journalTable)
                ->join($detailTable, "{$journalTable}.id", '=', "{$detailTable}.journal_entry_id")
                ->whereYear("{$journalTable}.trx_date", $year)
                ->whereMonth("{$journalTable}.trx_date", $month)
                ->where("{$journalTable}.status", JournalStatus::POSTED->value)
                ->select(
                    DB::raw("SUM({$detailTableWrapped}.debit) as total_debit"),
                    DB::raw("SUM({$detailTableWrapped}.credit) as total_credit")
                )
                ->first();

            $totalDebit = Money::of($totals->total_debit ?? 0);
            $totalCredit = Money::of($totals->total_credit ?? 0);

            if (Money::cmp($totalDebit, $totalCredit) !== 0) {
                throw new Exception("Journals are not balanced for the period {$year}-{$month}. Total Debit: {$totalDebit}, Total Credit: {$totalCredit}");
            }

            // 3. Get all accounts with their category types
            $accounts = Account::query()->get();
            $categoryTypes = $this->categories->allOrdered()->pluck('type', 'id');

            // 4. Opening balances: previous snapshot plus any posted lines since it
            //    (correct even when the previous month was never closed).
            $prevBalances = app(AccountBalanceService::class)
                ->getExactBalances($accounts->pluck('id')->map(fn ($id) => (string) $id)->all(), (int) $year, (int) $month)
                ->map(fn (array $balance) => $balance['opening_balance']);

            // 5. Get current month activity grouped by account
            $activities = $db->table($journalTable)
                ->join($detailTable, "{$journalTable}.id", '=', "{$detailTable}.journal_entry_id")
                ->whereYear("{$journalTable}.trx_date", $year)
                ->whereMonth("{$journalTable}.trx_date", $month)
                ->where("{$journalTable}.status", JournalStatus::POSTED->value)
                ->groupBy("{$detailTable}.account_id")
                ->select(
                    "{$detailTable}.account_id",
                    DB::raw("SUM({$detailTableWrapped}.debit) as debit"),
                    DB::raw("SUM({$detailTableWrapped}.credit) as credit"),
                    DB::raw("COUNT(DISTINCT {$journalTableWrapped}.id) as journal_count")
                )
                ->get()
                ->keyBy('account_id');

            // 6. Calculate and Upsert Monthly Balances
            foreach ($accounts as $account) {
                $opening = Money::of($prevBalances[$account->id] ?? 0);
                $activity = $activities[$account->id] ?? (object) ['debit' => 0, 'credit' => 0, 'journal_count' => 0];

                $debit = Money::of($activity->debit ?? 0);
                $credit = Money::of($activity->credit ?? 0);

                // Determine normal balance from category type (accessor returns upper-case)
                $type = strtoupper((string) $categoryTypes->get($account->category_id, 'ASSET'));
                $isDebitNormal = in_array($type, ['ASSET', 'EXPENSE'], true);

                $ending = Money::applyMovement($opening, $debit, $credit, $isDebitNormal);

                MonthlyBalance::updateOrCreate(
                    [
                        'fiscal_year' => $year,
                        'fiscal_month' => $month,
                        'account_id' => $account->id,
                    ],
                    [
                        'opening_balance' => $opening,
                        'total_debit' => $debit,
                        'total_credit' => $credit,
                        'ending_balance' => $ending,
                        'journal_count' => $activity->journal_count ?? 0,
                        'closed_at' => now(),
                        'closed_by' => $userId === null ? null : (string) $userId,
                    ]
                );
            }

            // 7. Mark period as closed
            $period->update([
                'is_closed' => true,
                'closed_at' => now(),
                'closed_by' => $userId === null ? null : (string) $userId,
            ]);

            $this->clearCache();

            return $period;
        });
    }

    /**
     * Close all open fiscal periods up to the current month.
     */
    public function closeThroughCurrentMonth($userId = null)
    {
        return DB::connection($this->transactionConnection())->transaction(function () use ($userId) {
            $periods = app(FiscalPeriodService::class)->ensureThroughCurrentMonth();

            $periods = $periods->filter(fn (FiscalPeriod $period) => ! $period->is_closed);

            if ($periods->isEmpty()) {
                return collect();
            }

            $closedPeriods = collect();

            foreach ($periods as $period) {
                $closedPeriods->push($this->closeMonth($period->year, $period->month, $userId));
            }

            return $closedPeriods;
        });
    }

    /**
     * Alias for closing all open periods up to the current month.
     */
    public function closeUntilCurrentMonth($userId = null)
    {
        return $this->closeThroughCurrentMonth($userId);
    }

    /**
     * Reopen a closed month.
     */
    public function reopenMonth($year, $month, $userId = null)
    {
        return DB::connection($this->transactionConnection())->transaction(function () use ($year, $month) {
            $period = FiscalPeriod::where('year', $year)
                ->where('month', $month)
                ->first();

            if (! $period) {
                throw new Exception("Fiscal period {$year}-{$month} not found");
            }

            if (! $period->is_closed) {
                throw new Exception("Fiscal period {$year}-{$month} is not closed");
            }

            // Check if any subsequent months are closed
            $subsequentClosed = FiscalPeriod::where(function ($query) use ($year, $month) {
                $query->where('year', '>', $year)
                    ->orWhere(function ($q) use ($year, $month) {
                        $q->where('year', $year)->where('month', '>', $month);
                    });
            })->where('is_closed', true)->exists();

            if ($subsequentClosed) {
                throw new Exception('Cannot reopen this month because subsequent months are already closed. Please reopen them first.');
            }

            $period->update([
                'is_closed' => false,
                'closed_at' => null,
                'closed_by' => null,
            ]);

            // Snapshots of this and later months are stale once postings are allowed again;
            // balances fall back to posted lines until the month is closed again.
            MonthlyBalance::query()
                ->where(function ($query) use ($year, $month) {
                    $query->where('fiscal_year', '>', $year)
                        ->orWhere(fn ($q) => $q->where('fiscal_year', $year)->where('fiscal_month', '>=', $month));
                })
                ->delete();

            $this->clearCache();

            return $period;
        });
    }

    protected function transactionConnection(): ?string
    {
        return app(AccountingConnectionResolver::class)->resolveTransactionDataConnection();
    }

    protected function clearCache(): void
    {
        $tags = ['acc_journals'];
        $tenantId = $this->getTenantId();

        if ($tenantId) {
            $tags[] = 'acc_journals_tenant_'.$tenantId;
        }

        AccountingCache::flush($tags);
    }

    protected function getTenantId(): ?string
    {
        if (function_exists('tenancy') && tenancy()->initialized) {
            return tenancy()->tenant->id;
        }

        return null;
    }
}
