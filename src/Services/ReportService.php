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
        [$start, $end] = $this->resolveRange($year, $month, $startDate, $endDate);

        // Year-end closing journals zero revenue/expense; they are not period performance.
        $tree = $this->buildTreeWithBalances($this->movementBalances($start, $end, [ClosingService::CLOSING_SOURCE_TYPE]));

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
     * Profit and loss not yet moved into equity by a year-end close is shown as
     * retained_earnings (unclosed, before the current fiscal year) and
     * current_year_earnings; both are included in total_equity. Closed years
     * are already in the retained-earnings equity account (closing journals are
     * dated on the fiscal year's last day), so nothing is counted twice.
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
     * Cash Flow Report (indirect method) for a date range (default: the given month).
     *
     * Net income + changes in non-cash working capital (+ non-cash adjustments)
     * = operating; non-current assets = investing; non-current liabilities and
     * equity = financing. Year-end closing journals are excluded (they move
     * profit into equity and never touch cash). The reconciliation compares
     * opening cash + net change with the cash accounts' actual closing balance.
     */
    public function cashFlow($year, $month, $startDate = null, $endDate = null)
    {
        [$start, $end] = $this->resolveRange($year, $month, $startDate, $endDate);
        $config = (array) config('accounting.cash_flow', []);

        $accounts = $this->accounts->allOrdered();
        $categories = $this->categories->allOrdered()->keyBy('id');
        $totals = $this->balances()->loadJournalTotals(
            $accounts->pluck('id')->map(fn ($id) => (string) $id)->all(),
            $start,
            $end,
            [ClosingService::CLOSING_SOURCE_TYPE]
        );

        $netIncome = Money::of(0);
        $sections = ['operating' => [], 'investing' => [], 'financing' => []];
        $cashIds = [];

        foreach ($accounts as $account) {
            $codes = $this->categoryLineageCodes($categories, $account->category_id);
            $type = strtoupper((string) $categories->get($account->category_id)?->type);
            $row = $totals->get($account->id);
            $movement = Money::sub(Money::of($row->total_debit ?? 0), Money::of($row->total_credit ?? 0)); // debit-positive

            if (array_intersect($codes, (array) ($config['cash_categories'] ?? [])) !== []) {
                $cashIds[] = (string) $account->id;

                continue;
            }

            if (Money::isZero($movement)) {
                continue;
            }

            if (in_array($type, ['REVENUE', 'EXPENSE'], true)) {
                $netIncome = Money::sub($netIncome, $movement);

                continue;
            }

            $section = match (true) {
                in_array($account->code, (array) ($config['noncash_adjustment_accounts'] ?? []), true) => 'operating',
                $type === 'ASSET' && array_intersect($codes, (array) ($config['current_asset_categories'] ?? [])) !== [] => 'operating',
                $type === 'LIABILITY' && array_intersect($codes, (array) ($config['current_liability_categories'] ?? [])) !== [] => 'operating',
                $type === 'ASSET' => 'investing',
                default => 'financing',
            };

            // An increase in a non-cash asset uses cash; an increase in a liability/equity provides it.
            $sections[$section][] = [
                'account_id' => $account->id,
                'code' => $account->code,
                'name' => $account->name,
                'amount' => Money::sub(Money::of(0), $movement),
            ];
        }

        $sum = fn (array $items) => Money::sum(array_column($items, 'amount'));
        $operating = Money::add($netIncome, $sum($sections['operating']));
        $investing = $sum($sections['investing']);
        $financing = $sum($sections['financing']);
        $netChange = Money::add(Money::add($operating, $investing), $financing);

        $openingCash = Money::sum($this->balancesBefore($cashIds, $start));
        // Independent of the classification above: the cash accounts' own balance at the end
        // date (closed snapshots + posted lines). A mismatch flags misclassified or unexplained entries.
        $closingCash = Money::sum($this->balancesBefore($cashIds, $end->copy()->addDay()->startOfDay()));
        $difference = Money::sub($closingCash, Money::add($openingCash, $netChange));

        return $this->floatify([
            'method' => 'indirect',
            'period' => ['start_date' => $start->toDateString(), 'end_date' => $end->toDateString()],
            'data' => [
                'operating' => ['net_income' => $netIncome, 'adjustments' => $sections['operating'], 'total_operating' => $operating],
                'investing' => ['items' => $sections['investing'], 'total_investing' => $investing],
                'financing' => ['items' => $sections['financing'], 'total_financing' => $financing],
            ],
            'net_change_in_cash' => $netChange,
            'reconciliation' => [
                'opening_cash' => $openingCash,
                'net_change_in_cash' => $netChange,
                'closing_cash' => $closingCash,
                'difference' => $difference,
                'is_reconciled' => Money::isZero($difference),
            ],
        ]);
    }

    /** @return array{0: Carbon, 1: Carbon} */
    protected function resolveRange($year, $month, $startDate, $endDate): array
    {
        $start = $startDate ? Carbon::parse($startDate)->startOfDay() : Carbon::create((int) $year, (int) $month, 1)->startOfDay();
        $end = $endDate ? Carbon::parse($endDate)->endOfDay() : $start->copy()->endOfMonth()->endOfDay();

        return [$start, $end];
    }

    /** Category code plus all ancestor codes. */
    protected function categoryLineageCodes(Collection $categoriesById, $categoryId): array
    {
        $codes = [];
        $current = $categoriesById->get($categoryId);

        while ($current && ! in_array($current->category_code, $codes, true)) {
            $codes[] = $current->category_code;
            $current = $current->parent_id ? $categoriesById->get($current->parent_id) : null;
        }

        return $codes;
    }

    /** account_id => normal-side balance at the end of the day before $date. */
    protected function balancesBefore(array $accountIds, Carbon $date): array
    {
        if ($accountIds === []) {
            return [];
        }

        $types = $this->categories->allOrdered()->pluck('type', 'id');
        $accounts = $this->accounts->findManyByIds($accountIds);
        $opening = $this->balances()->getExactBalances($accountIds, $date->year, $date->month);
        $movement = $date->day === 1 ? collect() : $this->balances()->loadJournalTotals(
            $accountIds,
            $date->copy()->startOfMonth(),
            $date->copy()->subDay()->endOfDay()
        );

        $result = [];
        foreach ($accountIds as $id) {
            $row = $movement->get($id);
            $result[$id] = Money::applyMovement(
                $opening->get($id)['opening_balance'] ?? Money::of(0),
                Money::of($row->total_debit ?? 0),
                Money::of($row->total_credit ?? 0),
                $this->isDebitNormal($types->get($accounts->get($id)?->category_id, 'ASSET'))
            );
        }

        return $result;
    }

    /** account_id => ending balance (string) at the end of the month. */
    protected function endingBalances(int $year, int $month): Collection
    {
        $ids = $this->accounts->allOrdered()->pluck('id')->map(fn ($id) => (string) $id)->all();

        return $this->balances()->getExactBalances($ids, $year, $month)
            ->map(fn (array $balance) => $balance['ending_balance']);
    }

    /** account_id => posted movement (string, normal-side signed) within the range. */
    protected function movementBalances(Carbon $start, Carbon $end, array $excludeSourceTypes = []): Collection
    {
        $accounts = $this->accounts->allOrdered();
        $types = $this->categories->allOrdered()->pluck('type', 'id');
        $totals = $this->balances()->loadJournalTotals($accounts->pluck('id')->map(fn ($id) => (string) $id)->all(), $start, $end, $excludeSourceTypes);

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
            } elseif (is_string($value) && is_string($key) && ($key === 'balance' || str_starts_with($key, 'total_') || in_array($key, ['net_income', 'retained_earnings', 'current_year_earnings', 'amount', 'net_change_in_cash', 'opening_cash', 'closing_cash', 'difference'], true))) {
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
