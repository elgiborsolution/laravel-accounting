<?php

namespace ESolution\LaravelAccounting\Services;

use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\JournalEntryDetail;
use ESolution\LaravelAccounting\Repositories\AccountCategoryRepository;
use ESolution\LaravelAccounting\Repositories\AccountRepository;
use ESolution\LaravelAccounting\Repositories\JournalRepository;
use ESolution\LaravelAccounting\Support\AccountingTableResolver;
use ESolution\LaravelAccounting\Support\AccountingConnectionResolver;
use ESolution\LaravelAccounting\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class ReportService
{
    public function __construct(
        protected AccountCategoryTreeService $treeService,
        protected AccountCategoryRepository $categories,
        protected AccountRepository $accounts,
        protected JournalRepository $journals,
        protected AccountingTableResolver $tables
    ) {
    }

    /**
     * General Ledger Report
     * Menampilkan mutasi detail per GL account.
     */
    public function generalLedger($accountId, $startDate, $endDate)
    {
        $account = $this->accounts->findById($accountId);

        if (! $account) {
            abort(404);
        }

        $category = $this->categories->findById($account->category_id);

        $start = Carbon::parse($startDate)->startOfDay();
        $isDebitNormal = $this->isDebitNormal($category->type ?? 'ASSET');

        // Opening of the start month (closed snapshot or computed from posted lines) ...
        $openingBalance = $this->balances()
            ->getExactBalances([$accountId], $start->year, $start->month)
            ->get($accountId)['opening_balance'] ?? Money::of(0);

        // ... plus posted movement from the 1st of that month up to the day before start_date.
        if ($start->day !== 1) {
            $movement = $this->balances()->loadJournalTotals(
                [$accountId],
                $start->copy()->startOfMonth(),
                $start->copy()->subDay()->endOfDay()
            )->get($accountId);

            $openingBalance = Money::applyMovement(
                $openingBalance,
                Money::of($movement->total_debit ?? 0),
                Money::of($movement->total_credit ?? 0),
                $isDebitNormal
            );
        }

        $details = $this->journals->getPostedDetailsByAccount($accountId, $startDate, $endDate);

        return [
            'account' => array_merge(
                $account->toArray(),
                [
                    'category_path' => $category ? $this->categories->buildLineage($category)->map(fn ($node) => $node->category_name)->all() : [],
                ]
            ),
            'opening_balance' => Money::toFloat($openingBalance),
            'details' => $details,
        ];
    }

    /**
     * Trial Balance Report
     * Saldo semua akun per akhir periode (termasuk bulan berjalan yang belum ditutup).
     */
    public function trialBalance($year, $month)
    {
        $tree = $this->buildTreeWithBalances($this->endingBalances((int) $year, (int) $month));

        return $this->floatify([
            'data' => $tree->all(),
            'total_assets' => $this->sumByTypes($tree, ['ASSET']),
            'total_liabilities' => $this->sumByTypes($tree, ['LIABILITY']),
            'total_equity' => $this->sumByTypes($tree, ['EQUITY']),
        ]);
    }

    /**
     * Profit & Loss Report for a date range (default: the given month).
     */
    public function profitLoss($year, $month, $startDate = null, $endDate = null)
    {
        $start = $startDate ? Carbon::parse($startDate)->startOfDay() : Carbon::create((int) $year, (int) $month, 1)->startOfDay();
        $end = $endDate ? Carbon::parse($endDate)->endOfDay() : $start->copy()->endOfMonth()->endOfDay();

        $tree = $this->buildTreeWithBalances($this->movementBalances($start, $end));

        $revenue = $this->pickRootNodesByType($tree, ['REVENUE']);
        $expense = $this->pickRootNodesByType($tree, ['EXPENSE']);

        return $this->floatify([
            'period' => ['start_date' => $start->toDateString(), 'end_date' => $end->toDateString()],
            'data' => [
                'revenue' => $revenue,
                'expense' => $expense,
            ],
            'net_income' => Money::sub($this->sumNodes($revenue), $this->sumNodes($expense)),
        ]);
    }

    /**
     * Balance Sheet Report as of the end of the given month.
     *
     * No year-end closing entries exist, so profit and loss is not yet in the
     * equity accounts: it is shown as retained earnings (before the current
     * fiscal year) and current-year earnings, both included in total_equity.
     */
    public function balanceSheet($year, $month)
    {
        $year = (int) $year;
        $month = (int) $month;
        $tree = $this->buildTreeWithBalances($this->endingBalances($year, $month));

        $asset = $this->pickRootNodesByType($tree, ['ASSET']);
        $liability = $this->pickRootNodesByType($tree, ['LIABILITY']);
        $equity = $this->pickRootNodesByType($tree, ['EQUITY']);

        $earningsToDate = $this->netIncome($tree);

        $fiscalYearStart = $this->fiscalYearStart(Carbon::create($year, $month, 1));
        $beforeFiscalYear = $fiscalYearStart->copy()->subMonth();
        $retainedEarnings = $this->netIncome($this->buildTreeWithBalances(
            $this->endingBalances($beforeFiscalYear->year, $beforeFiscalYear->month)
        ));
        $currentYearEarnings = Money::sub($earningsToDate, $retainedEarnings);

        $totalEquity = Money::add(Money::add($this->sumNodes($equity), $retainedEarnings), $currentYearEarnings);

        return $this->floatify([
            'data' => [
                'asset' => $asset,
                'liability' => $liability,
                'equity' => $equity,
                'retained_earnings' => $retainedEarnings,
                'current_year_earnings' => $currentYearEarnings,
            ],
            'total_assets' => $this->sumNodes($asset),
            'total_liabilities' => $this->sumNodes($liability),
            'total_equity' => $totalEquity,
            'total_liabilities_and_equity' => Money::add($this->sumNodes($liability), $totalEquity),
        ]);
    }

    /**
     * Cash Flow Report: not supported.
     *
     * A correct (indirect-method) statement needs cash-account classification and
     * working-capital/investing/financing mapping that the chart of accounts does
     * not carry yet. Returning numbers derived from P&L/liability/equity balances
     * would be wrong, so this fails loudly instead.
     */
    public function cashFlow($year, $month)
    {
        throw new \LogicException('The cash flow report is not supported yet.');
    }

    /** account_id => ending balance (string) at the end of the month. */
    protected function endingBalances(int $year, int $month): Collection
    {
        $ids = $this->accounts->allOrdered()->pluck('id')->map(fn ($id) => (string) $id)->all();

        return $this->balances()->getExactBalances($ids, $year, $month)
            ->map(fn (array $balance) => $balance['ending_balance']);
    }

    /** account_id => posted movement (string, normal-side signed) within the range. */
    protected function movementBalances(Carbon $start, Carbon $end): Collection
    {
        $accounts = $this->accounts->allOrdered();
        $types = $this->categories->allOrdered()->pluck('type', 'id');
        $totals = $this->balances()->loadJournalTotals($accounts->pluck('id')->map(fn ($id) => (string) $id)->all(), $start, $end);

        return $accounts->mapWithKeys(function ($account) use ($totals, $types) {
            $row = $totals->get($account->id);

            return [(string) $account->id => Money::applyMovement(
                Money::of(0),
                Money::of($row->total_debit ?? 0),
                Money::of($row->total_credit ?? 0),
                $this->isDebitNormal($types->get($account->category_id, 'ASSET'))
            )];
        });
    }

    protected function buildTreeWithBalances(Collection $balancesByAccountId): Collection
    {
        $tree = $this->treeService->getTree(
            $this->categories->allOrdered(),
            $this->accounts->allOrdered()
        );

        return $this->applyBalances(collect($tree), $balancesByAccountId);
    }

    protected function applyBalances(Collection $nodes, Collection $balancesByAccountId): Collection
    {
        return $nodes->map(function (array $node) use ($balancesByAccountId) {
            $children = $this->applyBalances(collect($node['children'] ?? []), $balancesByAccountId);

            $accounts = collect($node['accounts'] ?? [])->map(function (array $account) use ($balancesByAccountId, $node) {
                return $account + [
                    'balance' => $balancesByAccountId->get((string) $account['id'], Money::of(0)),
                    'category_path' => $node['path'] ?? [],
                ];
            })->values();

            $node['children'] = $children->values()->all();
            $node['accounts'] = $accounts->all();
            $node['balance'] = Money::add(Money::sum($accounts->pluck('balance')), Money::sum($children->pluck('balance')));

            return $node;
        });
    }

    protected function netIncome(Collection $tree): string
    {
        return Money::sub($this->sumByTypes($tree, ['REVENUE']), $this->sumByTypes($tree, ['EXPENSE']));
    }

    protected function fiscalYearStart(Carbon $date): Carbon
    {
        $startMonth = min(12, max(1, (int) config('accounting.fiscal.start_month', 1)));
        $start = Carbon::create($date->year, $startMonth, 1)->startOfDay();

        return $start->gt($date) ? $start->subYear() : $start;
    }

    protected function isDebitNormal(?string $type): bool
    {
        return in_array(strtoupper((string) $type), ['ASSET', 'EXPENSE'], true);
    }

    protected function balances(): AccountBalanceService
    {
        return app(AccountBalanceService::class);
    }

    /** Convert every money string under a "balance"/total key to a JSON number. */
    protected function floatify(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->floatify($value);
            } elseif (is_string($value) && is_string($key) && ($key === 'balance' || str_starts_with($key, 'total_') || in_array($key, ['net_income', 'retained_earnings', 'current_year_earnings'], true))) {
                $data[$key] = Money::toFloat($value);
            }
        }

        return $data;
    }

    protected function pickRootNodesByType(Collection $tree, array $types): array
    {
        return $tree->filter(function (array $node) use ($types) {
            return in_array($node['type'], $types, true);
        })->values()->all();
    }

    protected function pickNodesByCategoryCodes(Collection $tree, array $codes): array
    {
        $matches = collect();

        $walk = function (array $node) use (&$walk, $codes, &$matches) {
            if (in_array($node['category_code'], $codes, true)) {
                $matches->push($node);
            }

            foreach ($node['children'] ?? [] as $child) {
                $walk($child);
            }
        };

        foreach ($tree as $node) {
            $walk($node);
        }

        return $matches->values()->all();
    }

    protected function sumByTypes(Collection $tree, array $types): string
    {
        return $this->sumNodes($this->pickRootNodesByType($tree, $types));
    }

    protected function sumNodes(array $nodes): string
    {
        return Money::sum(array_map(fn (array $node) => $node['balance'] ?? '0', $nodes));
    }

    protected function transactionConnection(): ?string
    {
        return app(AccountingConnectionResolver::class)->resolveTransactionDataConnection();
    }
}
