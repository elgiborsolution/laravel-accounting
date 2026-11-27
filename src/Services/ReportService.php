<?php

namespace ESolution\LaravelAccounting\Services;

use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Models\FiscalPeriod;
use ESolution\LaravelAccounting\Models\MonthlyBalance;
use ESolution\LaravelAccounting\Repositories\AccountCategoryRepository;
use ESolution\LaravelAccounting\Repositories\AccountRepository;
use ESolution\LaravelAccounting\Repositories\ServiceAccountRepository;
use ESolution\LaravelAccounting\Repositories\ServiceRepository;
use ESolution\LaravelAccounting\Support\AccountingTableResolver;
use ESolution\LaravelAccounting\Support\AccountingConnectionResolver;
use ESolution\LaravelAccounting\Support\CashFlowCalculator;
use ESolution\LaravelAccounting\Support\CentralReportContext;
use ESolution\LaravelAccounting\Support\ProfitLossSummaryCalculator;
use ESolution\LaravelAccounting\Support\TenantReportRunner;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReportService
{
    /** Existing closing service codes (AccountingServiceCode) used as profit-transfer markers. */
    protected const DEFAULT_PROFIT_LOSS_DETAIL_MARKERS = [
        'closing_service_codes' => ['MONTH_END_CLOSING', 'YEAR_END_CLOSING'],
        'closing_source_types' => ['MONTH_END_CLOSING', 'YEAR_END_CLOSING'],
    ];

    public function __construct(
        protected AccountCategoryTreeService $treeService,
        protected AccountCategoryRepository $categories,
        protected AccountRepository $accounts,
        protected AccountingTableResolver $tables
    ) {
    }

    /**
     * General Ledger summary for legacy custom date-range callers.
     */
    public function generalLedger($accountId, $startDate, $endDate)
    {
        $account = $this->accounts->findById($accountId);

        if (! $account) {
            abort(404);
        }

        $category = $this->categories->findById($account->category_id);
        $transactionConnection = $this->transactionConnection();

        $startYear = date('Y', strtotime($startDate));
        $startMonth = date('m', strtotime($startDate));

        $openingBalance = MonthlyBalance::on($transactionConnection)
            ->where('account_id', $accountId)
            ->where('fiscal_year', $startYear)
            ->where('fiscal_month', (int) $startMonth)
            ->value('opening_balance') ?? 0;

        if (date('d', strtotime($startDate)) != '01') {
            $tablePrefix = $this->tables->tablePrefix();
            $rawTable = $this->tables->rawTable('journal_entry_details', $transactionConnection);

            $prevTransactions = DB::connection($transactionConnection)->table($tablePrefix.'journal_entry_details')
                ->join($tablePrefix.'journal_entries', $tablePrefix.'journal_entries.id', '=', $tablePrefix.'journal_entry_details.journal_entry_id')
                ->where($tablePrefix.'journal_entry_details.account_id', $accountId)
                ->where($tablePrefix.'journal_entries.trx_date', '>=', sprintf('%s-%s-01', $startYear, $startMonth))
                ->where($tablePrefix.'journal_entries.trx_date', '<', $startDate)
                ->where($tablePrefix.'journal_entries.status', 'posted')
                ->select(DB::raw("SUM({$rawTable}.debit) as total_debit, SUM({$rawTable}.credit) as total_credit"))
                ->first();

            if (in_array($category->type ?? 'ASSET', ['ASSET', 'EXPENSE'], true)) {
                $openingBalance += ($prevTransactions->total_debit ?? 0) - ($prevTransactions->total_credit ?? 0);
            } else {
                $openingBalance += ($prevTransactions->total_credit ?? 0) - ($prevTransactions->total_debit ?? 0);
            }
        }

        return [
            'account' => array_merge(
                $account->toArray(),
                [
                    'category_path' => $category ? $this->categories->buildLineage($category)->map(fn ($node) => $node->category_name)->all() : [],
                ]
            ),
            'opening_balance' => $openingBalance,
        ];
    }

    /**
     * Trial Balance Report
     * Menampilkan saldo semua account pada periode tertentu.
     */
    public function trialBalance($year, $month)
    {
        $tree = $this->buildTreeWithBalances($year, $month);

        return [
            'data' => $tree,
            'total_assets' => $this->sumByTypes($tree, ['ASSET']),
            'total_liabilities' => $this->sumByTypes($tree, ['LIABILITY']),
            'total_equity' => $this->sumByTypes($tree, ['EQUITY']),
        ];
    }

    /**
     * Profit & Loss Report
     * Menghitung laba/rugi perusahaan.
     */
    public function profitLoss($year, $month, ?array $tenantIds = null)
    {
        if ($tenantIds !== null) {
            return app(TenantReportRunner::class)->runReports($tenantIds, fn () => $this->profitLoss($year, $month));
        }

        $tree = $this->buildTreeWithBalances($year, $month);

        $revenue = $this->pickRootNodesByType($tree, ['REVENUE']);
        $expense = $this->pickRootNodesByType($tree, ['EXPENSE']);

        return [
            'data' => [
                'revenue' => $revenue,
                'expense' => $expense,
            ],
            'net_income' => $this->sumNodes($revenue) - $this->sumNodes($expense),
        ];
    }

    /**
     * Profit/loss movements for inclusive calendar months, without snapshots.
     */
    public function profitLossRange(array $range, ?array $tenantIds = null): array
    {
        $period = $this->profitLossRangePeriod($range);
        if ($tenantIds !== null) {
            $reports = app(TenantReportRunner::class)->runReports(
                $tenantIds, fn () => $this->buildProfitLossRangeReport($period)
            );

            return [
                'tenant_ids' => array_column($reports, 'tenant_id'),
                'period' => $period,
                'reports' => $reports,
            ];
        }

        return ['period' => $period, 'report' => $this->buildProfitLossRangeReport($period)];
    }

    public function profitLossRangePeriod(array $range): array
    {
        $validated = validator($range, [
            'start_year' => ['required', 'integer', 'min:1'],
            'start_month' => ['required', 'integer', 'between:1,12'],
            'end_year' => ['required', 'integer', 'min:1'],
            'end_month' => ['required', 'integer', 'between:1,12'],
        ])->validate();
        $normalized = array_map(fn ($value) => (int) $value, $validated);
        if ([$normalized['start_year'], $normalized['start_month']] > [$normalized['end_year'], $normalized['end_month']]) {
            throw ValidationException::withMessages([
                'end_month' => ['The end period must be on or after the start period.'],
            ]);
        }

        return [
            'year' => $normalized['end_year'],
            'month' => $normalized['end_month'],
        ] + $normalized;
    }

    /**
     * Balance Sheet Report
     * Menampilkan posisi keuangan perusahaan.
     */
    public function balanceSheet($year, $month, ?array $tenantIds = null)
    {
        if ($tenantIds !== null) {
            return app(TenantReportRunner::class)->runReports($tenantIds, fn () => $this->balanceSheet($year, $month));
        }

        $tree = $this->buildTreeWithBalances($year, $month);

        $asset = $this->pickRootNodesByType($tree, ['ASSET']);
        $liability = $this->pickRootNodesByType($tree, ['LIABILITY']);
        $equity = $this->pickRootNodesByType($tree, ['EQUITY']);

        return [
            'data' => [
                'asset' => $asset,
                'liability' => $liability,
                'equity' => $equity,
            ],
            'total_assets' => $this->sumNodes($asset),
            'total_liabilities' => $this->sumNodes($liability),
            'total_equity' => $this->sumNodes($equity),
        ];
    }

    /**
     * Informational profit/loss for a balance-sheet month, from posted revenue/expense movements:
     * everything dated before the month (all prior fiscal years included) and within the month.
     * Opening-balance and profit-transfer closing journals are excluded, so closing transfers into
     * equity do not erase the figures. Never added to balance-sheet equity.
     */
    public function profitLossDetail($year, $month, ?array $tenantIds = null): array
    {
        $period = app(ProfitLossSummaryCalculator::class)->period($year, $month);
        $markers = $this->profitLossDetailMarkers();
        if ($tenantIds !== null) {
            return app(TenantReportRunner::class)->runReports($tenantIds, fn () => $this->buildProfitLossDetail($period, $markers));
        }

        return $this->buildProfitLossDetail($period, $markers);
    }

    /**
     * Validated journal markers treated as profit transfers: service codes (journalByMapping
     * service_id) and source_type values, in addition to the opening-balance source types.
     */
    public function profitLossDetailMarkers(): array
    {
        $configured = config('accounting.profit_loss_detail', []);
        $markers = [];
        foreach (self::DEFAULT_PROFIT_LOSS_DETAIL_MARKERS as $key => $defaults) {
            // A missing key keeps the defaults (older published configs); an explicit [] disables it.
            $values = is_array($configured) ? (array_key_exists($key, $configured) ? $configured[$key] : $defaults) : null;
            if (! is_array($values) || array_filter($values, fn ($value) => ! is_string($value) || trim($value) === '') !== []) {
                throw ValidationException::withMessages([
                    'profit_loss_detail' => ['accounting.profit_loss_detail.'.$key.' must be a list of non-empty strings.'],
                ]);
            }
            $markers[$key] = array_values(array_unique($values));
        }

        return $markers;
    }

    protected function buildProfitLossDetail(array $period, array $markers): array
    {
        $types = $this->categories->allOrdered()->pluck('type', 'id');
        $normal = [];
        foreach ($this->accounts->allOrdered() as $account) {
            $type = $types->get($account->category_id);
            if (in_array($type, ['REVENUE', 'EXPENSE'], true)) {
                $normal[$account->id] = $type;
            }
        }
        // Services are master data: resolve ids through the repository, never by cross-connection join.
        $serviceIds = $markers['closing_service_codes'] === [] ? [] : app(ServiceRepository::class)->all()
            ->filter(fn ($service) => in_array($service->service_code, $markers['closing_service_codes'], true))
            ->modelKeys();
        $start = Carbon::create($period['year'], $period['month'], 1);
        $profit = function (?string $from, string $to, bool $inclusive) use ($normal, $serviceIds, $markers) {
            $total = 0.0;
            // Revenue (credit-normal) minus expense (debit-normal) = credit - debit across both.
            foreach ($this->profitLossDetailMovements(array_keys($normal), $from, $to, $inclusive, $serviceIds, $markers['closing_source_types']) as $movement) {
                $total += (float) $movement->total_credit - (float) $movement->total_debit;
            }

            return round($total, 2);
        };

        return [
            'prior_months_profit_loss' => $profit(null, $start->toDateString(), false),
            'current_month_profit_loss' => $profit($start->toDateString(), $start->copy()->endOfMonth()->toDateString(), true),
        ];
    }

    protected function profitLossDetailMovements(
        array $accountIds, ?string $from, string $to, bool $inclusive, array $serviceIds, array $closingSourceTypes
    ): Collection {
        if ($accountIds === []) {
            return collect();
        }

        [$query, $details, $journals, $grammar] = $this->movementQuery();
        $excludedSourceTypes = array_values(array_unique(array_merge(
            ['OPENING_BALANCE', AccountOpeningBalanceService::SOURCE_TYPE], $closingSourceTypes
        )));

        return $query
            ->whereIn($details.'.account_id', $accountIds)
            ->when($from !== null, fn ($query) => $query->whereDate($journals.'.trx_date', '>=', $from))
            ->whereDate($journals.'.trx_date', $inclusive ? '<=' : '<', $to)
            ->where($journals.'.status', JournalStatus::POSTED->value)
            ->where(fn ($query) => $query->whereNull($journals.'.source_type')
                ->orWhereNotIn($journals.'.source_type', $excludedSourceTypes))
            ->when($serviceIds !== [], fn ($query) => $query->where(fn ($inner) => $inner->whereNull($journals.'.service_id')
                ->orWhereNotIn($journals.'.service_id', $serviceIds)))
            ->groupBy($details.'.account_id')
            ->select($details.'.account_id')
            ->selectRaw('SUM('.$grammar->wrap($details.'.debit').') as total_debit')
            ->selectRaw('SUM('.$grammar->wrap($details.'.credit').') as total_credit')
            ->get()
            ->keyBy('account_id');
    }

    /**
     * Cash Flow Report
     * Menampilkan pergerakan kas.
     */
    public function cashFlow($year, $month)
    {
        $tree = $this->buildTreeWithBalances($year, $month);

        $operating = $this->pickRootNodesByType($tree, ['REVENUE', 'EXPENSE']);
        $investing = $this->pickNodesByCategoryCodes($tree, ['FIXED_ASSET', 'OTHER_ASSET']);
        $financing = $this->pickRootNodesByType($tree, ['LIABILITY', 'EQUITY']);

        return [
            'data' => [
                'operating' => $operating,
                'investing' => $investing,
                'financing' => $financing,
            ],
            'net_cash_flow' => $this->sumNodes($operating) + $this->sumNodes($investing) + $this->sumNodes($financing),
        ];
    }

    /**
     * Direct-method cash-flow statement for an inclusive date range, from posted journals (open
     * months included). Options: format summary (default) | detail, include_zero. Without
     * $tenantIds: the active context, {period, format, sections, summary, ...}. With $tenantIds:
     * {tenant_ids, period, reports: [{tenant_id, report}]}, one separate statement per tenant
     * (consolidation: ConsolidatedReportService::cashFlowStatement()). cashFlow() is unchanged.
     */
    public function cashFlowStatement(array $range, array $options = [], ?array $tenantIds = null): array
    {
        $calculator = app(CashFlowCalculator::class);
        $period = $calculator->period($range);
        $options = $calculator->options($options);
        if ($tenantIds !== null) {
            $sources = $this->cashFlowTenantSources($period, $tenantIds);

            return [
                'tenant_ids' => array_column($sources, 'tenant_id'),
                'period' => $period,
                'reports' => array_map(fn (array $source) => [
                    'tenant_id' => $source['tenant_id'],
                    'report' => $calculator->statement([$source], $options) + $calculator->status([$source]),
                ], $sources),
            ];
        }
        $source = $this->cashFlowSource($period);

        return ['period' => $period]
            + $calculator->statement([$source], $options)
            + $calculator->status([$source]);
    }

    /** Opening, external movement, internal transfers and closing per cash account of the active context. */
    public function cashFlowReconciliation(array $range): array
    {
        $calculator = app(CashFlowCalculator::class);
        $period = $calculator->period($range);
        $source = $this->cashFlowSource($period);

        return ['period' => $period]
            + $calculator->cashAccounts([$source])
            + $calculator->status([$source]);
    }

    /**
     * Paginated cash-touching journals behind one counter account's figure in the active context.
     * Options: page, per_page (max 100), line (an AK code; omitted means every line of the account).
     * total_cash_effect covers all pages and equals the account's statement amount exactly.
     */
    public function cashFlowAccountJournals(array $range, string $accountCode, array $options = []): array
    {
        $calculator = app(CashFlowCalculator::class);
        $period = $calculator->period($range);
        $options = $calculator->options($options);
        $result = $this->cashFlowAccountEntries($period, $accountCode, $options['line']);

        return $this->paginateCashFlowEntries($result['account'], $period, $options, $result['rows']);
    }

    /**
     * Building block for cash-flow reports: the current context's calculation input for the
     * period; amounts are integer cents.
     */
    public function cashFlowSource(array $period): array
    {
        return [
            'tenant_id' => $this->cashFlowTenantId(),
            'current' => $this->cashFlowDataset($period, $this->cashFlowChart()),
        ];
    }

    /**
     * Validate closing markers and cash rules before any tenant runs, then build each selected
     * tenant's source once through the runner (live or central read source, context restored).
     */
    public function cashFlowTenantSources(array $period, array $tenantIds): array
    {
        $this->profitLossDetailMarkers();
        app(CashFlowCalculator::class)->cashAccountRules();
        $runs = app(TenantReportRunner::class)->runReports($tenantIds, fn () => $this->cashFlowSource($period));

        return array_map(fn (array $run) => ['tenant_id' => $run['tenant_id'], 'current' => $run['report']['current']], $runs);
    }
    /**
     * Cash-touching journal rows of one account (all pages); used by the drill-down methods. With
     * $allowMissing an account this context cannot reach returns {error: missing_account} instead of
     * throwing, so a tenant-list drill-down can still cover the tenants that use the account.
     */
    public function cashFlowAccountEntries(array $period, string $accountCode, ?string $line, bool $allowMissing = false): array
    {
        $chart = $this->cashFlowChart();
        $account = $this->accounts->findByCode($accountCode);
        $meta = $account ? ($chart['accounts'][(string) $account->id] ?? null) : null;
        // Reachable when visible to the reporting tenant or used by this context's own journals in
        // the period (so every statement row drills down); another tenant's local account is not.
        if ($meta !== null && ! $meta['is_visible'] && $this->cashFlowJournalIds($period, [$meta['id']]) === []) {
            $meta = null;
        }
        if ($meta === null) {
            if ($allowMissing) {
                return ['error' => 'missing_account'];
            }
            throw ValidationException::withMessages(['account_code' => ['Account ['.$accountCode.'] was not found.']]);
        }
        if ($meta['is_cash']) {
            throw ValidationException::withMessages(['account_code' => ['Account ['.$accountCode.'] is a cash account; cash accounts are reconciled, not attributed.']]);
        }

        $journals = $this->cashFlowJournals($period, $chart, $meta['id']);
        $attribution = app(CashFlowCalculator::class)->attribute($journals, $chart, $this->profitLossDetailMarkers());
        $entries = array_values(array_filter($attribution['entries'], fn (array $entry) => $entry['account_id'] === $meta['id']
            && ($line === null || $entry['line'] === $line)));
        $headers = $this->cashFlowJournalHeaders(array_column($entries, 'journal_id'));
        $services = $this->cashFlowServiceCodes();
        $calculator = app(CashFlowCalculator::class);
        $rows = array_map(function (array $entry) use ($headers, $services, $calculator) {
            $header = $headers[$entry['journal_id']] ?? [];

            return [
                'journal_id' => $entry['journal_id'],
                'journal_no' => $header['journal_no'] ?? null,
                'trx_date' => substr((string) ($header['trx_date'] ?? ''), 0, 10),
                'description' => $header['description'] ?? null,
                'service_code' => $services[(string) ($header['service_id'] ?? '')] ?? null,
                'source_type' => $header['source_type'] ?? null,
                'is_reversal' => (bool) ($header['is_reversal'] ?? false),
                'reversal_of_id' => $header['reversal_of_id'] ?? null,
                'line' => $entry['line'],
                'section' => $calculator->lineSection($entry['line']),
                'cents' => $entry['amount'],
            ];
        }, $entries);

        return [
            'account' => [
                'code' => $meta['code'], 'name' => $meta['name'], 'category_code' => $meta['category_code'],
                'is_local' => $meta['is_local'], 'tenant_id' => $meta['tenant_id'],
            ],
            'rows' => $rows,
        ];
    }

    /** Sort rows by date and journal number, then return one page plus the all-page total. */
    public function paginateCashFlowEntries(array $account, array $period, array $options, array $rows): array
    {
        usort($rows, fn (array $a, array $b) => [$a['trx_date'], (string) $a['journal_no'], $a['tenant_id'] ?? '', $a['journal_id'], $a['line']]
            <=> [$b['trx_date'], (string) $b['journal_no'], $b['tenant_id'] ?? '', $b['journal_id'], $b['line']]);
        $calculator = app(CashFlowCalculator::class);
        $total = array_sum(array_column($rows, 'cents'));
        $perPage = $options['per_page'];
        $lastPage = max(1, (int) ceil(count($rows) / $perPage));
        $page = array_map(function (array $row) use ($calculator) {
            $row['cash_effect'] = $calculator->amount($row['cents']);
            unset($row['cents']);

            return $row;
        }, array_slice($rows, ($options['page'] - 1) * $perPage, $perPage));

        return [
            'account' => $account,
            'period' => $period,
            'line' => $options['line'],
            'total_cash_effect' => $calculator->amount($total),
            'data' => $page,
            'current_page' => $options['page'],
            'per_page' => $perPage,
            'total' => count($rows),
            'last_page' => $lastPage,
        ];
    }

    /** One tenant dataset: flows by line and account key, cash accounts, checks, months and coverage. */
    protected function cashFlowDataset(array $period, array $chart): array
    {
        $calculator = app(CashFlowCalculator::class);
        $journals = $this->cashFlowJournals($period, $chart);
        $attribution = $calculator->attribute($journals, $chart, $this->profitLossDetailMarkers());

        $flows = [];
        $accounts = [];
        foreach ($attribution['entries'] as $entry) {
            $meta = $chart['accounts'][$entry['account_id']];
            $flows[$entry['line']][$meta['key']] = ($flows[$entry['line']][$meta['key']] ?? 0) + $entry['amount'];
            $accounts[$meta['key']] ??= $this->cashFlowAccountDefinition($meta);
        }
        $zero = [];
        foreach ($chart['accounts'] as $meta) {
            if ($meta['is_visible'] && ! $meta['is_cash']) {
                $zero[$meta['default_line']][$meta['key']] = true;
                $accounts[$meta['key']] ??= $this->cashFlowAccountDefinition($meta);
            }
        }

        $cashIds = array_keys(array_filter($chart['accounts'], fn (array $meta) => $meta['is_cash']));
        $before = $this->cashFlowCashTotals($cashIds, fn ($query, $journals) => $query->whereDate($journals.'.trx_date', '<', $period['start_date']));
        $ledger = $this->cashFlowCashTotals($cashIds, fn ($query, $journals) => $query->whereDate($journals.'.trx_date', '<=', $period['end_date']));
        $cashAccounts = [];
        $opening = 0;
        $ledgerClosing = 0;
        foreach ($cashIds as $id) {
            $meta = $chart['accounts'][$id];
            $moves = $attribution['cash'][$id] ?? ['opening' => 0, 'external' => 0, 'internal' => 0, 'excluded' => 0];
            $accountOpening = ($before[$id] ?? 0) + $moves['opening'];
            $closing = $ledger[$id] ?? 0;
            $opening += $accountOpening;
            $ledgerClosing += $closing;
            if (! $meta['is_visible'] && $accountOpening === 0 && $closing === 0 && $moves === array_fill_keys(array_keys($moves), 0)) {
                continue;
            }
            $cashAccounts[$meta['key']] = $this->cashFlowAccountDefinition($meta) + [
                'opening' => $accountOpening, 'external' => $moves['external'], 'internal' => $moves['internal'],
                'excluded' => $moves['excluded'], 'closing' => $closing,
            ];
        }

        $flowTotals = [];
        foreach ($flows as $line => $amounts) {
            $flowTotals[$line] = array_sum($amounts);
        }

        return [
            'period' => $period,
            'flows' => $flows,
            'accounts' => $accounts,
            'zero' => $zero,
            'labels' => $chart['labels'],
            'cash_accounts' => $cashAccounts,
            'opening_cash' => $opening,
            'ledger_closing_cash' => $ledgerClosing,
            'external_cash' => $attribution['external_cash'],
            'internal_debit' => $attribution['internal_debit'],
            'internal_credit' => $attribution['internal_credit'],
            'opening_journals' => $attribution['opening_journals'],
            'excluded_journals' => $attribution['excluded_journals'],
            'activity' => count($journals),
            'cash_accounts_found' => $chart['cash_accounts_found'],
            'snapshot' => $this->cashFlowSnapshotCheck($period, $cashIds, $ledgerClosing),
            'months' => $this->cashFlowMonths($period),
            'coverage' => $this->central()->coverage() ?? ['read_source' => 'live', 'as_of' => now()->toDateTimeString(), 'lag_seconds' => null],
        ];
    }

    protected function cashFlowAccountDefinition(array $meta): array
    {
        return [
            'code' => $meta['code'], 'name' => $meta['name'], 'category_code' => $meta['category_code'],
            'is_local' => $meta['is_local'], 'tenant_id' => $meta['tenant_id'],
        ];
    }

    /** Master chart with cash accounts, default lines and the accounts visible to the reporting tenant. */
    protected function cashFlowChart(): array
    {
        $visible = $this->accounts->visibleOrdered($this->cashFlowTenantId())
            ->mapWithKeys(fn ($account) => [(string) $account->id => true])->all();

        return app(CashFlowCalculator::class)->chart(
            $this->categories->allOrdered(),
            $this->accounts->allOrdered(),
            app(ServiceAccountRepository::class)->accountIdsForKeys(CashFlowCalculator::SALES_DEDUCTION_MAPPING_KEYS),
            $visible
        );
    }

    /**
     * Posted journals dated in the period with at least one cash line (and, for a drill-down, a line
     * on $accountId), with every line in cents. Draft journals never count; the package keeps
     * reversed originals posted and posts reversals as separate journals dated when reversed.
     */
    protected function cashFlowJournals(array $period, array $chart, ?string $accountId = null): array
    {
        $cashIds = array_keys(array_filter($chart['accounts'], fn (array $meta) => $meta['is_cash']));
        $ids = $this->cashFlowJournalIds($period, $cashIds);
        if ($accountId !== null && $ids !== []) {
            $ids = array_values(array_intersect($ids, $this->cashFlowJournalIds($period, [$accountId])));
        }
        $services = $this->cashFlowServiceCodes();
        $journals = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            [$query, $details, $headers] = $this->movementQuery();
            $rows = $query->whereIn($details.'.journal_entry_id', $chunk)
                ->orderBy($details.'.journal_entry_id')->orderBy($details.'.id')
                ->get([
                    $details.'.journal_entry_id as journal_entry_id', $details.'.account_id as account_id',
                    $details.'.debit as debit', $details.'.credit as credit', $headers.'.trx_date as trx_date',
                    $headers.'.service_id as service_id', $headers.'.source_type as source_type',
                ]);
            foreach ($rows as $row) {
                $id = (string) $row->journal_entry_id;
                $journals[$id] ??= [
                    'id' => $id,
                    'trx_date' => substr((string) $row->trx_date, 0, 10),
                    'service_code' => $services[(string) $row->service_id] ?? null,
                    'source_type' => $row->source_type,
                    'lines' => [],
                ];
                $journals[$id]['lines'][] = [
                    'account_id' => (string) $row->account_id,
                    'debit' => CashFlowCalculator::cents($row->debit),
                    'credit' => CashFlowCalculator::cents($row->credit),
                ];
            }
        }
        uasort($journals, fn (array $a, array $b) => [$a['trx_date'], $a['id']] <=> [$b['trx_date'], $b['id']]);

        return array_values($journals);
    }

    protected function cashFlowJournalIds(array $period, array $accountIds): array
    {
        $ids = [];
        foreach (array_chunk($accountIds, 500) as $chunk) {
            [$query, $details, $journals] = $this->movementQuery();
            $ids = array_merge($ids, $query->whereIn($details.'.account_id', $chunk)
                ->whereDate($journals.'.trx_date', '>=', $period['start_date'])
                ->whereDate($journals.'.trx_date', '<=', $period['end_date'])
                ->where($journals.'.status', JournalStatus::POSTED->value)
                ->distinct()->pluck($details.'.journal_entry_id')->map(fn ($id) => (string) $id)->all());
        }

        return array_values(array_unique($ids));
    }

    /** Posted debit - credit cents per cash account under an extra date constraint. */
    protected function cashFlowCashTotals(array $cashIds, callable $constrain): array
    {
        $totals = [];
        foreach (array_chunk($cashIds, 500) as $chunk) {
            [$query, $details, $journals, $grammar] = $this->movementQuery();
            $constrain($query, $journals);
            $rows = $query->whereIn($details.'.account_id', $chunk)
                ->where($journals.'.status', JournalStatus::POSTED->value)
                ->groupBy($details.'.account_id')
                ->select($details.'.account_id')
                ->selectRaw('SUM('.$grammar->wrap($details.'.debit').') as total_debit')
                ->selectRaw('SUM('.$grammar->wrap($details.'.credit').') as total_credit')
                ->get();
            foreach ($rows as $row) {
                $totals[(string) $row->account_id] = CashFlowCalculator::cents($row->total_debit) - CashFlowCalculator::cents($row->total_credit);
            }
        }

        return $totals;
    }

    /** Journal headers by id: central copies in central mode, otherwise the transaction connection. */
    protected function cashFlowJournalHeaders(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $central = $this->central()->journalHeaders($ids);
        if ($central !== null) {
            return $central->all();
        }
        $headers = [];
        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            DB::connection($this->transactionConnection())->table($this->tables->table('journal_entries'))
                ->whereIn('id', $chunk)
                ->get(['id', 'journal_no', 'trx_date', 'description', 'service_id', 'source_type', 'is_reversal', 'reversal_of_id'])
                ->each(function ($row) use (&$headers) {
                    $headers[(string) $row->id] = (array) $row;
                });
        }

        return $headers;
    }

    /** Service id => service_code from the master services (never joined across connections). */
    protected function cashFlowServiceCodes(): array
    {
        return app(ServiceRepository::class)->all()
            ->mapWithKeys(fn ($service) => [(string) $service->id => (string) $service->service_code])->all();
    }

    /** Fiscal status of every month in the range: closed, open, or reopened (open with retained snapshots). */
    protected function cashFlowMonths(array $period): array
    {
        $periods = ($this->central()->fiscalPeriods() ?? FiscalPeriod::query()->get())
            ->keyBy(fn ($row) => sprintf('%04d-%02d', $row->year, $row->month));
        $snapshots = ($this->central()->snapshotCounts() ?? MonthlyBalance::query()
            ->selectRaw('fiscal_year, fiscal_month, COUNT(*) as snapshot_count')
            ->groupBy('fiscal_year', 'fiscal_month')->get())
            ->mapWithKeys(fn ($row) => [sprintf('%04d-%02d', $row->fiscal_year, $row->fiscal_month) => (int) $row->snapshot_count]);
        $months = [];
        for ($month = Carbon::parse($period['start_date'])->startOfMonth(); $month->lte(Carbon::parse($period['end_date'])); $month->addMonthNoOverflow()) {
            $key = $month->format('Y-m');
            $fiscal = $periods->get($key);
            $status = $fiscal && $fiscal->is_closed ? 'closed' : ($snapshots->get($key, 0) > 0 ? 'reopened' : 'open');
            $months[] = ['year' => (int) $month->year, 'month' => (int) $month->month, 'status' => $status];
        }

        return $months;
    }

    /** RC-05: a range ending on the last day of a closed month must match the cash snapshot total. */
    protected function cashFlowSnapshotCheck(array $period, array $cashIds, int $ledgerClosing): array
    {
        $end = Carbon::parse($period['end_date']);
        if (! $end->isSameDay($end->copy()->endOfMonth())) {
            return ['status' => 'not_applicable', 'difference' => null];
        }
        $fiscal = ($this->central()->fiscalPeriods() ?? FiscalPeriod::query()->get())
            ->first(fn ($row) => (int) $row->year === $end->year && (int) $row->month === $end->month);
        if (! $fiscal || ! $fiscal->is_closed) {
            return ['status' => 'not_applicable', 'difference' => null];
        }
        $rows = $this->central()->monthlyBalances($end->year, $end->month)
            ?? MonthlyBalance::query()->where('fiscal_year', $end->year)->where('fiscal_month', $end->month)->get()->keyBy('account_id');
        if ($rows->isEmpty()) {
            return ['status' => 'not_applicable', 'difference' => null];
        }
        $snapshot = 0;
        foreach ($cashIds as $id) {
            $snapshot += CashFlowCalculator::cents($rows->get($id)?->ending_balance);
        }
        $difference = $ledgerClosing - $snapshot;

        return ['status' => $difference === 0 ? 'matched' : 'mismatched', 'difference' => $difference];
    }

    /** The tenant whose accounts are visible: the central tenant, else the initialized tenant, else none. */
    protected function cashFlowTenantId(): ?string
    {
        return $this->central()->tenantId() ?? app(TenantReportRunner::class)->initializedTenantId();
    }

    protected function buildProfitLossRangeReport(array $period): array
    {
        $tree = $this->buildTreeWithMovements($period);
        $revenue = $this->pickRootNodesByType($tree, ['REVENUE']);
        $expense = $this->pickRootNodesByType($tree, ['EXPENSE']);

        return [
            'data' => ['revenue' => $revenue, 'expense' => $expense],
            'net_income' => round($this->sumNodes($revenue) - $this->sumNodes($expense), 2),
        ];
    }

    protected function buildTreeWithMovements(array $period): Collection
    {
        $categories = $this->categories->allOrdered();
        $accounts = $this->accounts->allOrdered();
        $movements = $this->profitLossRangeMovements($accounts->pluck('id')->all(), $period);
        $types = $categories->pluck('type', 'id');
        $balances = $accounts->mapWithKeys(function ($account) use ($movements, $types) {
            $movement = $movements->get($account->id);
            $debit = (float) ($movement->total_debit ?? 0);
            $credit = (float) ($movement->total_credit ?? 0);
            $debitNormal = in_array($types->get($account->category_id), ['ASSET', 'EXPENSE'], true);

            // Adapt period movement to the existing tree balance attachment;
            // this value contains neither a snapshot nor an opening balance.
            return [$account->id => (object) [
                'ending_balance' => round($debitNormal ? $debit - $credit : $credit - $debit, 2),
            ]];
        });

        return $this->applyBalances($this->treeService->getTree($categories, $accounts), $balances);
    }

    protected function profitLossRangeMovements(array $accountIds, array $period): Collection
    {
        if ($accountIds === []) {
            return collect();
        }

        $start = Carbon::create($period['start_year'], $period['start_month'], 1)->toDateString();
        $end = Carbon::create($period['end_year'], $period['end_month'], 1)->endOfMonth()->toDateString();
        [$query, $details, $journals, $grammar] = $this->movementQuery();

        return $query
            ->whereIn($details.'.account_id', $accountIds)
            ->whereDate($journals.'.trx_date', '>=', $start)
            ->whereDate($journals.'.trx_date', '<=', $end)
            ->where($journals.'.status', JournalStatus::POSTED->value)
            ->where(function ($query) use ($journals) {
                $query->whereNull($journals.'.source_type')
                    ->orWhereNotIn($journals.'.source_type', ['OPENING_BALANCE', AccountOpeningBalanceService::SOURCE_TYPE]);
            })
            ->groupBy($details.'.account_id')
            ->select($details.'.account_id')
            ->selectRaw('SUM('.$grammar->wrap($details.'.debit').') as total_debit')
            ->selectRaw('SUM('.$grammar->wrap($details.'.credit').') as total_credit')
            ->get()
            ->keyBy('account_id');
    }

    protected function buildTreeWithBalances($year, $month): Collection
    {
        $accounts = $this->accounts->allOrdered();
        $balances = $this->central()->monthlyBalances((int) $year, (int) $month)
            ?? MonthlyBalance::on($this->transactionConnection())
                ->where('fiscal_year', $year)
                ->where('fiscal_month', $month)
                ->get()
                ->keyBy('account_id');

        $tree = $this->treeService->getTree(
            $this->categories->allOrdered(),
            $accounts
        );

        return $this->applyBalances(collect($tree), $balances);
    }

    protected function applyBalances(Collection $nodes, Collection $balancesByAccountId): Collection
    {
        return $nodes->map(function (array $node) use ($balancesByAccountId) {
            $children = $this->applyBalances(collect($node['children'] ?? []), $balancesByAccountId);

            $accounts = collect($node['accounts'] ?? [])->map(function (array $account) use ($balancesByAccountId, $node) {
                $endingBalance = (float) ($balancesByAccountId->get($account['id'])->ending_balance ?? 0);

                return $account + [
                    'balance' => $endingBalance,
                    'category_path' => $node['path'] ?? [],
                ];
            })->values();

            $node['children'] = $children->values()->all();
            $node['accounts'] = $accounts->all();
            $node['balance'] = $accounts->sum('balance') + $children->sum('balance');

            return $node;
        });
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

    protected function sumByTypes(Collection $tree, array $types): float
    {
        return $this->sumNodes($this->pickRootNodesByType($tree, $types));
    }

    protected function sumNodes(array $nodes): float
    {
        return array_reduce($nodes, function ($carry, $node) {
            return $carry + (float) ($node['balance'] ?? 0);
        }, 0.0);
    }

    protected function transactionConnection(): ?string
    {
        return app(AccountingConnectionResolver::class)->resolveTransactionDataConnection();
    }

    /** Central tenant copies while a central-mode tenant report runs; master data is always read live. */
    protected function central(): CentralReportContext
    {
        return app(CentralReportContext::class);
    }

    /** Posted-movement base query: details joined to headers on the transaction or central connection. */
    protected function movementQuery(): array
    {
        if ($central = $this->central()->movementQuery()) {
            return $central;
        }

        $connection = DB::connection($this->transactionConnection());
        $details = $this->tables->table('journal_entry_details');
        $journals = $this->tables->table('journal_entries');

        return [
            $connection->table($details)->join($journals, $journals.'.id', '=', $details.'.journal_entry_id'),
            $details,
            $journals,
            $connection->getQueryGrammar(),
        ];
    }
}
