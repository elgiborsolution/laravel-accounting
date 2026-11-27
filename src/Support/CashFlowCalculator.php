<?php

namespace ESolution\LaravelAccounting\Support;

use ESolution\LaravelAccounting\Services\AccountOpeningBalanceService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Direct-method cash-flow calculation (PRD Laporan Arus Kas): fixed-system AK line classification,
 * per-journal cash attribution to counter accounts with HPP/inventory elimination (NC-1), and
 * assembly of statements, summaries and reconciliation from one or more tenant datasets.
 *
 * Amounts are integer cents internally so totals, drill-down rows and reconciliation agree exactly;
 * they are returned as floats rounded to 2 decimals like the other reports.
 */
class CashFlowCalculator
{
    /** Default accounting.cash_flow: cash = listed account codes OR accounts under listed categories (any depth). */
    public const DEFAULT_CASH_ACCOUNT_RULES = [
        'account_codes' => [],
        'category_codes' => ['CASH_CASH_EQUIVALENT'],
    ];

    /** Both opening-balance markers the package writes (JournalService and AccountOpeningBalanceService). */
    public const OPENING_SOURCE_TYPES = ['OPENING_BALANCE', AccountOpeningBalanceService::SOURCE_TYPE];

    /** Service account mapping keys whose accounts are sales deductions (AK-03). */
    public const SALES_DEDUCTION_MAPPING_KEYS = ['sales_discount_discount_d', 'sales_return_sales_return_d'];

    /** Transit cash accounts whose closing balance should be zero (W-AK-01). */
    public const TRANSIT_ACCOUNT_CODES = ['1002'];

    public const MAX_RANGE_DAYS = 366;

    public const SECTIONS = [
        'operating' => ['AK-01', 'AK-02', 'AK-03', 'AK-04', 'AK-05', 'AK-06', 'AK-07', 'AK-08', 'AK-09', 'AK-10', 'AK-11', 'AK-12'],
        'investing' => ['AK-21', 'AK-22', 'AK-23'],
        'financing' => ['AK-31', 'AK-32', 'AK-33', 'AK-34'],
    ];

    /** Rule 1: every counter line of a journal with this service code. */
    protected const SERVICE_LINES = ['ASSET_PURCHASE' => 'AK-21', 'ASSET_DISPOSAL' => 'AK-22'];

    /** Rules 3-7: default package account codes, template (non tenant-local) accounts only. */
    protected const TEMPLATE_ACCOUNT_LINES = ['4040' => 'AK-33', '5300' => 'AK-34', '5210' => 'AK-12', '1601' => 'AK-06', '2040' => 'AK-32'];

    /** Rule 8: nearest category in the account's category path. */
    protected const CATEGORY_LINES = [
        'SALES_REVENUE' => 'AK-01', 'SERVICE_REVENUE' => 'AK-02', 'ACCOUNT_RECEIVABLE' => 'AK-04',
        'INVENTORY' => 'AK-05', 'PREPAID_EXPENSE' => 'AK-06', 'CURRENT_LIABILITY' => 'AK-07',
        'OTHER_REVENUE' => 'AK-08', 'COST_OF_GOODS_SOLD' => 'AK-09', 'OPERATING_EXPENSE' => 'AK-10',
        'OTHER_EXPENSE' => 'AK-11', 'FIXED_ASSET' => 'AK-23', 'OTHER_ASSET' => 'AK-23',
        'EQUITY' => 'AK-31', 'LONG_TERM_LIABILITY' => 'AK-32',
    ];

    /** Rule 9: fallback by root category type. */
    protected const TYPE_LINES = ['REVENUE' => 'AK-08', 'EXPENSE' => 'AK-11', 'ASSET' => 'AK-23', 'LIABILITY' => 'AK-07', 'EQUITY' => 'AK-31'];

    /** Lines labelled with the category_name of the category they follow. */
    protected const CATEGORY_LABELS = [
        'AK-01' => 'SALES_REVENUE', 'AK-02' => 'SERVICE_REVENUE', 'AK-04' => 'ACCOUNT_RECEIVABLE', 'AK-05' => 'INVENTORY',
        'AK-07' => 'CURRENT_LIABILITY', 'AK-08' => 'OTHER_REVENUE', 'AK-09' => 'COST_OF_GOODS_SOLD',
        'AK-10' => 'OPERATING_EXPENSE', 'AK-11' => 'OTHER_EXPENSE',
    ];

    protected const COGS_CATEGORY = 'COST_OF_GOODS_SOLD';

    protected const INVENTORY_CATEGORY = 'INVENTORY';

    // ---------------------------------------------------------------- input validation

    /** Inclusive Y-m-d range of at most 366 days. */
    public function period(array $range): array
    {
        $validated = validator($range, [
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ])->validate();
        $start = Carbon::createFromFormat('!Y-m-d', $validated['start_date']);
        $end = Carbon::createFromFormat('!Y-m-d', $validated['end_date']);
        if ($start->diffInDays($end) + 1 > self::MAX_RANGE_DAYS) {
            throw ValidationException::withMessages([
                'end_date' => ['The cash-flow range may not exceed '.self::MAX_RANGE_DAYS.' days.'],
            ]);
        }

        return ['start_date' => $start->toDateString(), 'end_date' => $end->toDateString()];
    }

    /**
     * Normalized options: format summary (default) | detail, include_zero, and page/per_page/line
     * for drill-down. Other periods are separate calls with their own range.
     */
    public function options(array $options): array
    {
        $validated = validator($options, [
            'format' => ['nullable', 'in:summary,detail'],
            'include_zero' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
            'line' => ['nullable', 'in:'.implode(',', array_merge(...array_values(self::SECTIONS)))],
        ])->validate();

        return [
            'format' => $validated['format'] ?? 'summary',
            'include_zero' => (bool) ($validated['include_zero'] ?? false),
            'page' => (int) ($validated['page'] ?? 1),
            'per_page' => (int) ($validated['per_page'] ?? 50),
            'line' => $validated['line'] ?? null,
        ];
    }

    /**
     * Validated accounting.cash_flow: {account_codes, category_codes} as lists of code strings.
     * A missing block or key keeps its default (older published configs); an explicit [] disables
     * that list. Anything else is rejected under cash_flow, never silently ignored.
     */
    public function cashAccountRules(): array
    {
        $configured = config('accounting.cash_flow');
        $configured ??= [];
        if (! is_array($configured)) {
            throw ValidationException::withMessages(['cash_flow' => ['accounting.cash_flow must be an array.']]);
        }
        $rules = [];
        foreach (self::DEFAULT_CASH_ACCOUNT_RULES as $key => $default) {
            $values = array_key_exists($key, $configured) ? $configured[$key] : $default;
            if (! is_array($values) || ! array_is_list($values)
                || array_filter($values, fn ($value) => (! is_string($value) && ! is_int($value)) || trim((string) $value) === '') !== []) {
                throw ValidationException::withMessages([
                    'cash_flow' => ['accounting.cash_flow.'.$key.' must be a list of non-empty codes.'],
                ]);
            }
            $rules[$key] = array_values(array_unique(array_map(fn ($value) => trim((string) $value), $values)));
        }

        return $rules;
    }

    // ---------------------------------------------------------------- chart and classification

    /**
     * Classification inputs for one tenant: category paths, cash accounts, each account's default
     * line (rules 2-9; rule 1 depends on the journal) and category-based line labels. An account is
     * cash when its code is in $cashRules['account_codes'] or any category in its path (itself or
     * an ancestor) is in $cashRules['category_codes']. Account status and postability are ignored,
     * so historical activity on inactive accounts still counts.
     *
     * @param  array<int|string, true>  $visibleIds  account ids visible to the reporting tenant
     */
    public function chart(Collection $categories, Collection $accounts, array $salesDeductionIds, array $visibleIds, ?array $cashRules = null): array
    {
        $cashRules ??= $this->cashAccountRules();
        $cashCodes = array_fill_keys($cashRules['account_codes'], true);
        $cashCategories = $cashRules['category_codes'];
        $records = $categories->keyBy(fn ($category) => (string) $category->id);
        $paths = [];
        foreach ($records as $id => $category) {
            $codes = [];
            $types = [];
            $seen = [];
            for ($node = $category; $node !== null && ! isset($seen[(string) $node->id]); $node = $node->parent_id === null ? null : $records->get((string) $node->parent_id)) {
                $seen[(string) $node->id] = true;
                $codes[] = (string) $node->category_code;
                $types[] = strtoupper((string) $node->type);
            }
            $paths[$id] = ['codes' => $codes, 'type' => end($types) ?: strtoupper((string) $category->type)];
        }

        $labels = [];
        foreach (self::CATEGORY_LABELS as $line => $code) {
            $category = $records->first(fn ($record) => (string) $record->category_code === $code);
            if ($category) {
                $labels[$line] = (string) $category->category_name;
            }
        }

        $deductions = array_fill_keys(array_map('strval', $salesDeductionIds), true);
        $meta = [];
        $cashFound = false;
        foreach ($accounts as $account) {
            $id = (string) $account->id;
            $path = $paths[(string) $account->category_id] ?? ['codes' => [], 'type' => null];
            $isCash = isset($cashCodes[(string) $account->code]) || array_intersect($cashCategories, $path['codes']) !== [];
            $cashFound = $cashFound || $isCash;
            $isLocal = $account->tenant_id !== null && $account->tenant_id !== '';
            $meta[$id] = [
                'id' => $id,
                'code' => (string) $account->code,
                'name' => (string) $account->name,
                'category_code' => $path['codes'][0] ?? null,
                'is_local' => $isLocal,
                'tenant_id' => $isLocal ? (string) $account->tenant_id : null,
                'key' => $isLocal ? $account->code.'@'.$account->tenant_id : (string) $account->code,
                'is_cash' => $isCash,
                'is_visible' => isset($visibleIds[$id]),
                'is_cogs' => in_array(self::COGS_CATEGORY, $path['codes'], true),
                'is_inventory' => in_array(self::INVENTORY_CATEGORY, $path['codes'], true),
                'default_line' => $isCash ? null : $this->defaultLine((string) $account->code, $isLocal, $path, isset($deductions[$id])),
            ];
        }
        return ['accounts' => $meta, 'labels' => $labels, 'cash_accounts_found' => $cashFound];
    }

    protected function defaultLine(string $code, bool $isLocal, array $path, bool $isDeduction): string
    {
        if ($isDeduction) {
            return 'AK-03';
        }
        if (! $isLocal && isset(self::TEMPLATE_ACCOUNT_LINES[$code])) {
            return self::TEMPLATE_ACCOUNT_LINES[$code];
        }
        foreach ($path['codes'] as $categoryCode) {
            if (isset(self::CATEGORY_LINES[$categoryCode])) {
                return self::CATEGORY_LINES[$categoryCode];
            }
        }
        // Every category sits under one of the five roots, so nothing is unclassified.
        return self::TYPE_LINES[$path['type']] ?? 'AK-23';
    }

    public function lineSection(string $line): string
    {
        foreach (self::SECTIONS as $section => $lines) {
            if (in_array($line, $lines, true)) {
                return $section;
            }
        }

        return 'operating';
    }

    // ---------------------------------------------------------------- attribution

    /**
     * Attribute every posted journal of the period that touches cash. $journals: list of
     * {id, trx_date, service_code, source_type, lines: [{account_id, debit, credit}]} with cents.
     *
     * - opening-balance journals: cash lines go to opening cash, never to flows (D-06);
     * - closing-marker journals: excluded from flows, their cash lines are reported separately;
     * - only cash lines: internal transfer, kept for reconciliation only (D-05);
     * - otherwise external: counter-line effect = credit - debit, NC-1 applied, line classified.
     */
    public function attribute(array $journals, array $chart, array $closingMarkers): array
    {
        $result = [
            'entries' => [],
            'cash' => [],
            'internal_debit' => 0,
            'internal_credit' => 0,
            'external_cash' => 0,
            'opening_journals' => [],
            'excluded_journals' => 0,
        ];
        foreach ($journals as $journal) {
            $cash = [];
            $effects = [];
            foreach ($journal['lines'] as $line) {
                $account = $chart['accounts'][(string) $line['account_id']] ?? null;
                if ($account === null) {
                    throw ValidationException::withMessages([
                        'cash_flow' => ['Journal ['.$journal['id'].'] references an account that is not in the chart.'],
                    ]);
                }
                if ($account['is_cash']) {
                    $cash[] = $line;
                } else {
                    $effects[$account['id']] = ($effects[$account['id']] ?? 0) + $line['credit'] - $line['debit'];
                }
            }
            if ($cash === []) {
                continue;
            }

            $bucket = 'external';
            if (in_array($journal['source_type'], self::OPENING_SOURCE_TYPES, true)) {
                $bucket = 'opening';
                $result['opening_journals'][] = $journal['trx_date'];
            } elseif (in_array($journal['service_code'], $closingMarkers['closing_service_codes'], true)
                || in_array($journal['source_type'], $closingMarkers['closing_source_types'], true)) {
                $bucket = 'excluded';
                $result['excluded_journals']++;
            } elseif ($effects === []) {
                $bucket = 'internal';
            }

            foreach ($cash as $line) {
                $id = (string) $line['account_id'];
                $result['cash'][$id] ??= ['opening' => 0, 'external' => 0, 'internal' => 0, 'excluded' => 0];
                $result['cash'][$id][$bucket] += $line['debit'] - $line['credit'];
                if ($bucket === 'internal') {
                    $result['internal_debit'] += $line['debit'];
                    $result['internal_credit'] += $line['credit'];
                } elseif ($bucket === 'external') {
                    $result['external_cash'] += $line['debit'] - $line['credit'];
                }
            }
            if ($bucket !== 'external') {
                continue;
            }

            $effects = $this->eliminateCostOfSales($effects, $chart['accounts']);
            $serviceLine = self::SERVICE_LINES[$journal['service_code']] ?? null;
            foreach ($effects as $accountId => $amount) {
                if ($amount === 0) {
                    continue;
                }
                $result['entries'][] = [
                    'journal_id' => (string) $journal['id'],
                    'account_id' => (string) $accountId,
                    'line' => $serviceLine ?? $chart['accounts'][$accountId]['default_line'],
                    'amount' => $amount,
                ];
            }
        }

        return $result;
    }

    /**
     * NC-1: when a journal's COGS effect and inventory effect have opposite signs, remove
     * p = min(|E_h|, |E_i|) from both, from same-signed accounts in account-code order. The two
     * reductions are equal and opposite, so the journal's total cash effect is unchanged.
     */
    protected function eliminateCostOfSales(array $effects, array $accounts): array
    {
        $cogs = 0;
        $inventory = 0;
        foreach ($effects as $id => $amount) {
            if ($accounts[$id]['is_cogs']) {
                $cogs += $amount;
            } elseif ($accounts[$id]['is_inventory']) {
                $inventory += $amount;
            }
        }
        if ($cogs === 0 || $inventory === 0 || ($cogs > 0) === ($inventory > 0)) {
            return $effects;
        }
        $eliminate = min(abs($cogs), abs($inventory));
        foreach (['is_cogs' => $cogs <=> 0, 'is_inventory' => $inventory <=> 0] as $flag => $sign) {
            $remaining = $eliminate;
            $ids = array_keys(array_filter($effects, fn ($amount, $id) => $accounts[$id][$flag]
                && ($flag === 'is_cogs' || ! $accounts[$id]['is_cogs']) && ($amount <=> 0) === $sign, ARRAY_FILTER_USE_BOTH));
            usort($ids, fn ($a, $b) => strcmp($accounts[$a]['code'], $accounts[$b]['code']));
            foreach ($ids as $id) {
                $take = min($remaining, abs($effects[$id]));
                $effects[$id] -= $sign * $take;
                $remaining -= $take;
                if ($remaining === 0) {
                    break;
                }
            }
        }

        return $effects;
    }

    // ---------------------------------------------------------------- presentation

    /**
     * One statement from one or more tenant datasets (amounts summed by line and account key).
     * Summary and detail share this calculation: a line amount is the sum of the same account
     * flows that the detail format lists, so both formats always give identical totals.
     *
     * @param  list<array{tenant_id: ?string, current: array}>  $sources
     */
    public function statement(array $sources, array $options): array
    {
        $current = $this->merge(array_column($sources, 'current'));
        $sections = [];
        $totals = [];
        foreach (self::SECTIONS as $section => $lines) {
            $rows = [];
            foreach ($lines as $line) {
                $amount = $current['lines'][$line] ?? 0;
                if (! $options['include_zero'] && $amount === 0 && ($current['flows'][$line] ?? []) === []) {
                    continue;
                }
                $row = ['code' => $line, 'label' => $current['labels'][$line] ?? trans('accounting::cash_flow.lines.'.$line), 'amount' => $this->amount($amount)];
                if ($options['format'] === 'detail') {
                    $row['accounts'] = $this->lineAccounts($current, $line, $options['include_zero']);
                }
                $rows[] = $row;
            }
            $totals[$section] = array_sum(array_map(fn ($line) => $current['lines'][$line] ?? 0, $lines));
            $sections[] = [
                'key' => $section,
                'label' => trans('accounting::cash_flow.sections.'.$section),
                'lines' => $rows,
                'amount' => $this->amount($totals[$section]),
            ];
        }
        $summary = $this->summaryValues($current, $totals);

        return [
            'format' => $options['format'],
            'sections' => $sections,
            'summary' => $this->amounts($summary),
            'reconciliation' => $this->reconciliation($current, $summary),
        ];
    }

    /** Detail rows of one line: accounts with flows (and, with include_zero, visible accounts without). */
    protected function lineAccounts(array $current, string $line, bool $includeZero): array
    {
        $keys = array_keys($current['flows'][$line] ?? []);
        if ($includeZero) {
            $keys = array_unique(array_merge($keys, array_keys($current['zero'][$line] ?? [])));
        }
        sort($keys, SORT_STRING);
        $accounts = [];
        foreach ($keys as $key) {
            $value = $current['flows'][$line][$key] ?? 0;
            if (! $includeZero && $value === 0) {
                continue;
            }
            $definition = $current['accounts'][$key];
            $accounts[] = [
                'code' => $definition['code'],
                'name' => $definition['name'],
                'category_code' => $definition['category_code'],
                'is_local' => $definition['is_local'],
                'tenant_id' => $definition['tenant_id'],
                'amount' => $this->amount($value),
            ];
        }

        return $accounts;
    }

    /** Opening, activity totals, net movement and closing cash of one or more tenant datasets. */
    public function summary(array $sources): array
    {
        $current = $this->merge(array_column($sources, 'current'));
        $summary = $this->summaryValues($current);

        return [
            'summary' => $this->amounts($summary) + ['cash_change_percent' => $this->percent($summary['closing_cash'] - $summary['opening_cash'], $summary['opening_cash'])],
            'reconciliation' => $this->reconciliation($current, $summary),
        ];
    }

    /** Per cash account opening, external movement, internal transfers, excluded movement and closing. */
    public function cashAccounts(array $sources): array
    {
        return $this->cashAccountPanel($this->merge(array_column($sources, 'current')));
    }
    protected function cashAccountPanel(array $current): array
    {
        $rows = [];
        $totals = ['opening_balance' => 0, 'external_movement' => 0, 'internal_transfer' => 0, 'excluded_movement' => 0, 'closing_balance' => 0];
        foreach ($current['cash_accounts'] as $account) {
            $values = [
                'opening_balance' => $account['opening'],
                'external_movement' => $account['external'],
                'internal_transfer' => $account['internal'],
                'excluded_movement' => $account['excluded'],
                'closing_balance' => $account['closing'],
            ];
            foreach ($values as $field => $value) {
                $totals[$field] += $value;
            }
            $rows[] = ['code' => $account['code'], 'name' => $account['name'], 'is_local' => $account['is_local'], 'tenant_id' => $account['tenant_id']]
                + $this->amounts($values);
        }
        $summary = $this->summaryValues($current);

        return [
            'accounts' => $rows,
            'totals' => $this->amounts($totals),
            'reconciliation' => $this->reconciliation($current, $summary),
        ];
    }

    /** Period status, coverage and readable warnings for one or more tenant datasets. */
    public function status(array $sources): array
    {
        $months = [];
        foreach ($sources as $source) {
            foreach ($source['current']['months'] as $month) {
                $key = sprintf('%04d-%02d', $month['year'], $month['month']);
                $months[$key] ??= ['year' => $month['year'], 'month' => $month['month'], 'statuses' => []];
                $months[$key]['statuses'][] = ['tenant_id' => $source['tenant_id'], 'status' => $month['status']];
            }
        }
        ksort($months);
        $rank = ['closed' => 0, 'open' => 1, 'reopened' => 2];
        $worst = 0;
        $warnings = [];
        $monthRows = [];
        foreach ($months as $month) {
            $statuses = array_column($month['statuses'], 'status');
            $monthWorst = max(array_map(fn ($status) => $rank[$status], $statuses));
            $worst = max($worst, $monthWorst);
            $label = sprintf('%04d-%02d', $month['year'], $month['month']);
            $notClosed = array_values(array_filter($month['statuses'], fn ($entry) => $entry['status'] !== 'closed'));
            if (count($sources) > 1 && $notClosed !== [] && count($notClosed) < count($statuses)) {
                $warnings[] = $this->warning('partial_closing', 'warning', null, [
                    'month' => $label, 'count' => count($notClosed),
                    'tenants' => implode(', ', array_map(fn ($entry) => (string) $entry['tenant_id'], $notClosed)),
                ]);
            }
            $monthRows[] = ['year' => $month['year'], 'month' => $month['month'], 'status' => array_search($monthWorst, $rank, true)]
                + (count($sources) > 1 ? ['tenants' => $month['statuses']] : []);
        }
        $status = ['final', 'provisional', 'reopened'][$worst];
        if ($status !== 'final') {
            array_unshift($warnings, $this->warning($status === 'reopened' ? 'reopened_period' : 'provisional_period', 'warning'));
        }

        $coverage = [];
        foreach ($sources as $source) {
            $data = $source['current'];
            $tenant = $source['tenant_id'];
            $coverage[] = ['tenant_id' => $tenant] + $data['coverage'];
            if (! $data['cash_accounts_found']) {
                $warnings[] = $this->warning('cash_accounts_missing', 'error', $tenant);
            }
            foreach (array_values(array_unique($data['opening_journals'])) as $date) {
                $warnings[] = $this->warning('opening_balance_journal', 'info', $tenant, ['date' => $date]);
            }
            if ($data['excluded_journals'] > 0) {
                $warnings[] = $this->warning('excluded_closing_journals', 'warning', $tenant, ['count' => $data['excluded_journals']]);
            }
            foreach ($data['cash_accounts'] as $account) {
                if (in_array($account['code'], self::TRANSIT_ACCOUNT_CODES, true) && $account['closing'] !== 0) {
                    $warnings[] = $this->warning('transit_balance', 'warning', $tenant, [
                        'code' => $account['code'], 'date' => $data['period']['end_date'], 'amount' => $this->format($account['closing']),
                    ]);
                }
            }
            $closing = $this->summaryValues($this->merge([$data]))['closing_cash'];
            if ($closing < 0) {
                $warnings[] = $this->warning('negative_closing_cash', 'warning', $tenant, ['amount' => $this->format($closing)]);
            }
            $checks = $this->checks($data, $this->summaryValues($this->merge([$data])));
            foreach ($checks as $code => $check) {
                if ($check['passed'] === false) {
                    $warnings[] = $this->warning('reconciliation_failed', 'error', $tenant, [
                        'check' => $code, 'amount' => $this->format((int) round($check['difference'] * 100)),
                    ]);
                }
            }
            if ($data['activity'] === 0) {
                $warnings[] = $this->warning('no_cash_activity', 'info', $tenant);
            }
        }

        return [
            'period_status' => ['status' => $status, 'months' => $monthRows],
            'coverage' => $coverage,
            'warnings' => $warnings,
        ];
    }

    /** Merge tenant datasets: amounts by line and account key, cash accounts by key, checks summed. */
    public function merge(array $datasets): array
    {
        $merged = [
            'flows' => [], 'lines' => [], 'accounts' => [], 'zero' => [], 'labels' => [], 'cash_accounts' => [],
            'opening_cash' => 0, 'ledger_closing_cash' => 0, 'external_cash' => 0,
            'internal_debit' => 0, 'internal_credit' => 0, 'snapshots' => [],
        ];
        foreach ($datasets as $data) {
            foreach ($data['flows'] as $line => $accounts) {
                foreach ($accounts as $key => $amount) {
                    $merged['flows'][$line][$key] = ($merged['flows'][$line][$key] ?? 0) + $amount;
                    $merged['lines'][$line] = ($merged['lines'][$line] ?? 0) + $amount;
                }
            }
            foreach ($data['zero'] as $line => $keys) {
                $merged['zero'][$line] = ($merged['zero'][$line] ?? []) + $keys;
            }
            $merged['accounts'] += $data['accounts'];
            $merged['labels'] += $data['labels'];
            foreach ($data['cash_accounts'] as $key => $account) {
                if (! isset($merged['cash_accounts'][$key])) {
                    $merged['cash_accounts'][$key] = $account;
                    continue;
                }
                foreach (['opening', 'external', 'internal', 'excluded', 'closing'] as $field) {
                    $merged['cash_accounts'][$key][$field] += $account[$field];
                }
            }
            foreach (['opening_cash', 'ledger_closing_cash', 'external_cash', 'internal_debit', 'internal_credit'] as $field) {
                $merged[$field] += $data[$field];
            }
            $merged['snapshots'][] = $data['snapshot'];
        }
        ksort($merged['cash_accounts'], SORT_STRING);

        return $merged;
    }

    protected function summaryValues(array $merged, ?array $totals = null): array
    {
        $totals ??= array_map(fn (array $lines) => array_sum(array_map(fn ($line) => $merged['lines'][$line] ?? 0, $lines)), self::SECTIONS);
        $net = $totals['operating'] + $totals['investing'] + $totals['financing'];

        return [
            'opening_cash' => $merged['opening_cash'],
            'operating' => $totals['operating'],
            'investing' => $totals['investing'],
            'financing' => $totals['financing'],
            'net_cash_flow' => $net,
            'closing_cash' => $merged['opening_cash'] + $net,
        ];
    }

    /** RC-01 (opening + net = ledger closing), RC-02 (attribution invariant), RC-03 (internal net 0), RC-05 (snapshot). */
    protected function reconciliation(array $merged, array $summary): array
    {
        $checks = $this->checks($merged, $summary);
        $snapshots = $merged['snapshots'];
        $statuses = array_column($snapshots, 'status');
        if (in_array('mismatched', $statuses, true)) {
            $snapshotStatus = 'mismatched';
        } elseif ($statuses !== [] && count(array_unique($statuses)) === 1 && $statuses[0] === 'matched') {
            $snapshotStatus = 'matched';
        } else {
            $snapshotStatus = 'not_applicable';
        }
        $checks['RC-05'] = [
            'status' => $snapshotStatus,
            'passed' => $snapshotStatus === 'not_applicable' ? null : $snapshotStatus === 'matched',
            'difference' => $snapshotStatus === 'not_applicable' ? null
                : $this->amount(array_sum(array_map(fn ($snapshot) => $snapshot['difference'] ?? 0, $snapshots))),
        ];

        return [
            'balanced' => ! in_array(false, array_column($checks, 'passed'), true),
            'ledger_closing_cash' => $this->amount($merged['ledger_closing_cash']),
            'checks' => $checks,
        ];
    }

    protected function checks(array $merged, array $summary): array
    {
        $flows = $summary['net_cash_flow'];
        $rc01 = $summary['closing_cash'] - $merged['ledger_closing_cash'];
        $rc02 = $flows - $merged['external_cash'];
        $rc03 = $merged['internal_debit'] - $merged['internal_credit'];
        $checks = [
            'RC-01' => ['passed' => $rc01 === 0, 'difference' => $this->amount($rc01)],
            'RC-02' => ['passed' => $rc02 === 0, 'difference' => $this->amount($rc02)],
            'RC-03' => ['passed' => $rc03 === 0, 'difference' => $this->amount($rc03)],
        ];
        $snapshot = $merged['snapshot'] ?? null;
        if ($snapshot !== null) {
            $checks['RC-05'] = [
                'status' => $snapshot['status'],
                'passed' => $snapshot['status'] === 'not_applicable' ? null : $snapshot['status'] === 'matched',
                'difference' => $snapshot['status'] === 'not_applicable' ? null : $this->amount($snapshot['difference']),
            ];
        }

        return $checks;
    }

    protected function amounts(array $values): array
    {
        return array_map(fn (int $value) => $this->amount($value), $values);
    }

    public function amount(int $cents): float
    {
        return round($cents / 100, 2);
    }

    /** Difference as a percentage of |base| (cash_change_percent); null when the base is zero. */
    protected function percent(int $difference, int $base): ?float
    {
        return $base === 0 ? null : round($difference / abs($base) * 100, 2);
    }

    /** Decimal string to integer cents without float accumulation. */
    public static function cents(mixed $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }

        return (int) round((float) $value * 100);
    }

    protected function format(int $cents): string
    {
        return number_format($cents / 100, 2, '.', ',');
    }

    protected function warning(string $code, string $level, ?string $tenantId = null, array $replace = []): array
    {
        return [
            'code' => $code,
            'level' => $level,
            'tenant_id' => $tenantId,
            'message' => trans('accounting::cash_flow.warnings.'.$code, $replace),
        ];
    }
}
