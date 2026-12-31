<?php

namespace ESolution\LaravelAccounting\Services;

use ESolution\LaravelAccounting\Enums\AccountType;
use ESolution\LaravelAccounting\Enums\CashFlowTag;
use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\AccountCategory;
use ESolution\LaravelAccounting\Support\AccountingConnectionResolver;
use ESolution\LaravelAccounting\Support\Coa\CoaTemplate;
use ESolution\LaravelAccounting\Support\AccountingTenancy;
use ESolution\LaravelAccounting\Support\Money;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * SAK financial statements (compliance reference §1.3-1.4) built from account attributes, not categories:
 * Laporan Posisi Keuangan, Laporan Laba Rugi (dan Penghasilan Komprehensif Lain), Laporan Perubahan Ekuitas,
 * Laporan Arus Kas (indirect + direct), Neraca Saldo, Buku Besar, Jurnal Umum. Every statement has a
 * comparative column. Amounts are decimal strings (bcmath).
 *
 * Statement shape: {statement, title, tier, columns, filters, rows[], totals, checks}. A row is
 * {type: heading|account|total|subtotal, key?, label, code?, account_id?, level, amounts: {current, comparative}}.
 *
 * Dimension filters (entity_id, branch_id on journals; project_id, cost_center_id on lines) apply when the
 * column exists in the journal schema; a filter on a missing column is rejected (422), never ignored.
 *
 * shortcut: balances are summed from posted journal lines per request; switch totals() to the daily balance
 * table once it exists (5.0 G1) for large ledgers.
 */
class StatementService
{
    /** dimension => base table that carries the column */
    public const DIMENSIONS = [
        'entity_id' => 'journal_entries',
        'branch_id' => 'journal_entries',
        'project_id' => 'journal_entry_details',
        'cost_center_id' => 'journal_entry_details',
    ];

    public const STATEMENTS = ['financial_position', 'profit_or_loss', 'changes_in_equity', 'cash_flow', 'trial_balance', 'general_ledger', 'general_journal'];

    protected array $columnCache = [];

    /** Statements required for a reporting tier (SAK EMKM: no equity statement, no cash flow, no OCI). */
    public function statementSet(?string $tier = null): array
    {
        $tier = $this->tier($tier);
        $set = $tier === 'sak_emkm'
            ? ['financial_position', 'profit_or_loss', 'trial_balance', 'general_ledger', 'general_journal']
            : self::STATEMENTS;

        return array_map(fn (string $key) => [
            'key' => $key,
            'title' => $this->label('titles.'.($key === 'profit_or_loss' && $tier === 'sak_emkm' ? 'profit_or_loss_emkm' : $key)),
        ], $set);
    }

    // ------------------------------------------------------------------ Laporan Posisi Keuangan

    public function financialPosition(string|Carbon $asOf, string|Carbon|null $compareAsOf = null, array $filters = [], ?string $tier = null): array
    {
        $asOf = Carbon::parse($asOf)->startOfDay();
        $compareAsOf = $compareAsOf ? Carbon::parse($compareAsOf)->startOfDay() : $this->fiscalYearStart($asOf)->subDay();
        $columns = ['current' => $this->positionColumn($asOf, $filters), 'comparative' => $this->positionColumn($compareAsOf, $filters)];
        $accounts = $this->accounts();
        $rows = [];
        $totals = [];

        foreach ([
            'aset' => ['asset', ['lancar' => 'aset_lancar', 'tidak_lancar' => 'aset_tidak_lancar', '' => 'aset_tanpa_klasifikasi'], 1],
            'liabilitas' => ['liability', ['lancar' => 'liabilitas_jangka_pendek', 'tidak_lancar' => 'liabilitas_jangka_panjang', '' => 'liabilitas_tanpa_klasifikasi'], -1],
        ] as $section => [$element, $groups, $sign]) {
            $rows[] = $this->heading($section, $this->label("financial_position.{$section}"));
            $sectionTotal = $this->zero();
            foreach ($groups as $class => $group) {
                $members = $accounts->filter(fn (Account $a) => $this->element($a) === $element && (string) $a->current_class === $class);
                $lines = $this->accountRows($members, $columns, fn (array $column, string $id) => $this->signed($column['balances'][$id] ?? '0', $sign), 2);
                if ($lines === [] && $class === '') {
                    continue;
                }
                $groupLabel = $this->label("financial_position.{$group}");
                $groupTotal = $this->sumRows($lines);
                $rows[] = $this->heading($group, $groupLabel, 1);
                array_push($rows, ...$lines);
                $rows[] = $this->total($group, $this->label('financial_position.group_total', ['label' => $groupLabel]), $groupTotal, 1);
                $sectionTotal = $this->addAmounts($sectionTotal, $groupTotal);
            }
            $totals["total_{$section}"] = $sectionTotal;
            $rows[] = $this->total("total_{$section}", $this->label("financial_position.total_{$section}"), $sectionTotal);
        }

        $rows[] = $this->heading('ekuitas', $this->label('financial_position.ekuitas'));
        $equityLines = $this->accountRows($accounts->filter(fn (Account $a) => $this->element($a) === 'equity'), $columns, fn (array $column, string $id) => $this->signed($column['balances'][$id] ?? '0', -1), 1);
        array_push($rows, ...$equityLines);
        $equity = $this->sumRows($equityLines);
        foreach (['saldo_laba_belum_ditutup' => 'prior_earnings', 'laba_tahun_berjalan' => 'current_earnings'] as $key => $field) {
            $amounts = ['current' => $columns['current'][$field], 'comparative' => $columns['comparative'][$field]];
            if (! Money::isZero($amounts['current']) || ! Money::isZero($amounts['comparative'])) {
                $rows[] = ['type' => 'account', 'key' => $key, 'label' => $this->label("financial_position.{$key}"), 'level' => 1, 'amounts' => $amounts];
            }
            $equity = $this->addAmounts($equity, $amounts);
        }
        $totals['total_ekuitas'] = $equity;
        $rows[] = $this->total('total_ekuitas', $this->label('financial_position.total_ekuitas'), $equity);
        $totals['total_liabilitas_dan_ekuitas'] = $this->addAmounts($totals['total_liabilitas'], $equity);
        $rows[] = $this->total('total_liabilitas_dan_ekuitas', $this->label('financial_position.total_liabilitas_dan_ekuitas'), $totals['total_liabilitas_dan_ekuitas']);

        return $this->statement('financial_position', $tier, [
            'current' => ['label' => $this->label('columns.current'), 'as_of' => $asOf->toDateString()],
            'comparative' => ['label' => $this->label('columns.comparative'), 'as_of' => $compareAsOf->toDateString()],
        ], $filters, $rows, $totals, [
            'is_balanced' => array_map(fn ($c) => Money::cmp($totals['total_aset'][$c], $totals['total_liabilitas_dan_ekuitas'][$c]) === 0, ['current' => 'current', 'comparative' => 'comparative']),
        ]);
    }

    // ------------------------------------------------------------------ Laporan Laba Rugi (dan PKL)

    public function profitOrLoss(string|Carbon $start, string|Carbon $end, string|Carbon|null $compareStart = null, string|Carbon|null $compareEnd = null, array $filters = [], ?string $tier = null): array
    {
        $tier = $this->tier($tier);
        [$periods, $columnMeta] = $this->periods($start, $end, $compareStart, $compareEnd);
        $columns = array_map(fn (array $p) => ['movements' => $this->totals($p[0], $p[1], $filters, true)], $periods);
        $accounts = $this->accounts();
        $rows = [];
        $totals = [];

        $section = function (string $key, callable $filter, int $sign, ?array $groups = null) use (&$rows, &$totals, $accounts, $columns) {
            $members = $accounts->filter($filter);
            $amountOf = fn (array $column, string $id) => $this->signed($column['movements'][$id] ?? '0', $sign);
            $rows[] = $this->heading($key, $this->label("profit_or_loss.{$key}"));
            $sum = $this->zero();
            foreach ($groups ?? ['' => null] as $groupKey => $groupFilter) {
                $lines = $this->accountRows($groupFilter ? $members->filter($groupFilter) : $members, $columns, $amountOf, $groups ? 2 : 1);
                if ($groups && $lines !== []) {
                    $rows[] = $this->heading($groupKey, $this->label("profit_or_loss.{$groupKey}"), 1);
                }
                array_push($rows, ...$lines);
                $sum = $this->addAmounts($sum, $this->sumRows($lines));
            }
            $totals["total_{$key}"] = $sum;
            $rows[] = $this->total("total_{$key}", $this->label("profit_or_loss.total_{$key}"), $sum);

            return $sum;
        };
        $subtotal = function (string $key, array $amounts) use (&$rows, &$totals) {
            $totals[$key] = $amounts;
            $rows[] = ['type' => 'subtotal', 'key' => $key, 'label' => $this->label("profit_or_loss.{$key}"), 'level' => 0, 'amounts' => $amounts];

            return $amounts;
        };
        $is = fn (string ...$types) => fn (Account $a) => in_array($a->account_type, $types, true);

        $revenue = $section('pendapatan', $is('revenue'), -1);
        $cost = $section('beban_pokok', $is('cost_of_revenue'), 1);
        $gross = $subtotal('laba_kotor', $this->subAmounts($revenue, $cost));
        $operating = $section('beban_usaha', $is('operating_expense'), 1, [
            'beban_penjualan' => fn (Account $a) => $a->expense_function === 'selling',
            'beban_umum_dan_administrasi' => fn (Account $a) => $a->expense_function === 'general_admin',
            'beban_usaha_lainnya' => fn (Account $a) => ! in_array($a->expense_function, ['selling', 'general_admin'], true),
        ]);
        $operatingProfit = $subtotal('laba_usaha', $this->subAmounts($gross, $operating));
        $otherIncome = $section('pendapatan_lain', $is('other_income'), -1);
        $otherExpense = $section('beban_lain', fn (Account $a) => $a->account_type === 'other_expense' && $a->expense_function !== 'finance', 1);
        $finance = $section('biaya_keuangan', fn (Account $a) => $a->account_type === 'other_expense' && $a->expense_function === 'finance', 1);
        $beforeTax = $subtotal('laba_sebelum_pajak', $this->subAmounts($this->subAmounts($this->addAmounts($operatingProfit, $otherIncome), $otherExpense), $finance));
        $tax = $section('beban_pajak', $is('income_tax'), 1);
        $profit = $subtotal('laba_tahun_berjalan', $this->subAmounts($beforeTax, $tax));

        if ($tier !== 'sak_emkm') {
            $rows[] = $this->heading('pkl', $this->label('profit_or_loss.pkl'));
            $noRecycle = $section('pkl_tidak_direklasifikasi', fn (Account $a) => $this->element($a) === 'equity' && $a->oci_recycle === false, -1);
            $recycle = $section('pkl_direklasifikasi', fn (Account $a) => $this->element($a) === 'equity' && $a->oci_recycle === true, -1);
            $oci = $subtotal('total_pkl', $this->addAmounts($noRecycle, $recycle));
            $subtotal('total_penghasilan_komprehensif', $this->addAmounts($profit, $oci));
        }

        return $this->statement('profit_or_loss', $tier, $columnMeta, $filters, $rows, $totals, [], $tier === 'sak_emkm' ? 'profit_or_loss_emkm' : 'profit_or_loss');
    }

    // ------------------------------------------------------------------ Laporan Perubahan Ekuitas

    public function changesInEquity(string|Carbon $start, string|Carbon $end, string|Carbon|null $compareStart = null, string|Carbon|null $compareEnd = null, array $filters = [], ?string $tier = null): array
    {
        [$periods, $columnMeta] = $this->periods($start, $end, $compareStart, $compareEnd);
        $components = ['modal', 'saldo_laba', 'pkl'];
        $movementRows = ['laba_tahun_berjalan', 'penghasilan_komprehensif_lain', 'dividen', 'setoran_modal', 'mutasi_lainnya'];
        $result = [];
        $checks = [];

        foreach ($periods as $column => [$from, $to]) {
            $equity = $this->accounts()->filter(fn (Account $a) => $this->element($a) === 'equity');
            $open = $this->positionColumn($from->copy()->subDay(), $filters, $to);
            $close = $this->positionColumn($to, $filters);
            $movements = $this->totals($from, $to, $filters, true, null, false, true);
            $table = array_fill_keys(['saldo_awal', ...$movementRows, 'saldo_akhir'], array_fill_keys($components, '0.00'));
            $expectedClose = array_fill_keys($components, '0.00');

            foreach ($equity as $account) {
                $id = (string) $account->id;
                $component = $account->oci_recycle !== null ? 'pkl' : (in_array($account->cash_flow_tag, ['retained_earnings', 'dividends'], true) ? 'saldo_laba' : 'modal');
                $row = match (true) {
                    $component === 'pkl' => 'penghasilan_komprehensif_lain',
                    $account->cash_flow_tag === 'dividends' => 'dividen',
                    $component === 'modal' => 'setoran_modal',
                    default => 'mutasi_lainnya',
                };
                $table['saldo_awal'][$component] = Money::add($table['saldo_awal'][$component], $this->signed($open['balances'][$id] ?? '0', -1));
                $table[$row][$component] = Money::add($table[$row][$component], $this->signed($movements[$id] ?? '0', -1));
                $expectedClose[$component] = Money::add($expectedClose[$component], $this->signed($close['balances'][$id] ?? '0', -1));
            }

            $table['saldo_awal']['saldo_laba'] = Money::add($table['saldo_awal']['saldo_laba'], Money::add($open['prior_earnings'], $open['current_earnings']));
            $table['laba_tahun_berjalan']['saldo_laba'] = $this->profitOf($movements);
            $expectedClose['saldo_laba'] = Money::add($expectedClose['saldo_laba'], Money::add($close['prior_earnings'], $close['current_earnings']));
            foreach ($components as $component) {
                $table['saldo_akhir'][$component] = Money::sum(array_map(fn (string $row) => $table[$row][$component], ['saldo_awal', ...$movementRows]));
            }

            $result[$column] = $table;
            $checks['matches_financial_position'][$column] = Money::cmp(Money::sum($table['saldo_akhir']), Money::sum($expectedClose)) === 0;
        }

        $rows = [];
        foreach (array_keys($result['current']) as $rowKey) {
            $amounts = [];
            foreach ($result as $column => $table) {
                $amounts[$column] = $table[$rowKey] + ['total' => Money::sum($table[$rowKey])];
            }
            $rows[] = ['type' => in_array($rowKey, ['saldo_awal', 'saldo_akhir'], true) ? 'total' : 'account', 'key' => $rowKey, 'label' => $this->label("changes_in_equity.{$rowKey}"), 'level' => 0, 'amounts' => $amounts];
        }

        $statement = $this->statement('changes_in_equity', $tier, $columnMeta, $filters, $rows, [
            'saldo_akhir' => array_map(fn (array $table) => Money::sum($table['saldo_akhir']), $result),
        ], $checks);
        $statement['components'] = array_map(fn (string $c) => ['key' => $c, 'label' => $this->label("changes_in_equity.{$c}")], [...$components, 'total']);

        return $statement;
    }

    // ------------------------------------------------------------------ Laporan Arus Kas

    public function cashFlow(string|Carbon $start, string|Carbon $end, string $method = 'indirect', string|Carbon|null $compareStart = null, string|Carbon|null $compareEnd = null, array $filters = [], ?string $tier = null): array
    {
        $method = $method === 'direct' ? 'direct' : 'indirect';
        [$periods, $columnMeta] = $this->periods($start, $end, $compareStart, $compareEnd);
        $accounts = $this->accounts();
        $cashIds = $accounts->filter(fn (Account $a) => $a->cash_flow_tag === CashFlowTag::CASH->value)->pluck('id')->map(fn ($id) => (string) $id)->all();
        $lines = ['operating' => [], 'investing' => [], 'financing' => []];
        $columns = [];

        foreach ($periods as $column => [$from, $to]) {
            $openBalances = $this->openingTotals($from, $to, $filters);
            $closeBalances = $this->totals(null, $to, $filters);
            $columns[$column] = [
                'opening' => Money::sum(array_map(fn ($id) => $openBalances[$id] ?? '0', $cashIds)),
                'closing' => Money::sum(array_map(fn ($id) => $closeBalances[$id] ?? '0', $cashIds)),
            ];

            if ($method === 'indirect') {
                $movements = $this->totals($from, $to, $filters, true, null, false, true);
                $columns[$column]['profit'] = $this->profitOf($movements);
                foreach ($accounts as $account) {
                    $id = (string) $account->id;
                    if (in_array($id, $cashIds, true) || ! isset($movements[$id]) || $this->type($account)->isProfitOrLoss()) {
                        continue;
                    }
                    $tag = CashFlowTag::tryFrom((string) $account->cash_flow_tag);
                    $section = $account->cash_flow_activity ?? $tag?->defaultActivity() ?? ($this->element($account) === 'asset' ? 'investing' : 'financing');
                    $group = $section === 'operating' ? ($tag?->isNonCashAdjustment() ? 'penyesuaian' : 'modal_kerja') : $section;
                    $key = $tag->value ?? 'unclassified';
                    $lines[$section][$group][$key][$column] = Money::add($lines[$section][$group][$key][$column] ?? '0', $this->signed($movements[$id], -1));
                }
            } else {
                $movements = $cashIds === [] ? [] : $this->totals($from, $to, $filters, true, $cashIds, false, true);
                foreach ($accounts as $account) {
                    $id = (string) $account->id;
                    if (in_array($id, $cashIds, true) || ! isset($movements[$id])) {
                        continue;
                    }
                    [$section, $key] = CashFlowTag::tryFrom((string) $account->cash_flow_tag)?->directLine() ?? ['operating', 'other_operating'];
                    $lines[$section][$section][$key][$column] = Money::add($lines[$section][$section][$key][$column] ?? '0', $this->signed($movements[$id], -1));
                }
            }
        }

        $rows = [];
        $totals = [];
        $net = $this->zero();
        foreach (['operating', 'investing', 'financing'] as $section) {
            $rows[] = $this->heading($section, $this->label("cash_flow.{$section}"));
            $sectionTotal = $this->zero();
            if ($section === 'operating' && $method === 'indirect') {
                $profit = array_map(fn (array $c) => $c['profit'], $columns);
                $rows[] = ['type' => 'account', 'key' => 'laba_tahun_berjalan', 'label' => $this->label('cash_flow.laba_tahun_berjalan'), 'level' => 1, 'amounts' => $profit];
                $sectionTotal = $this->addAmounts($sectionTotal, $profit);
            }
            foreach ($lines[$section] as $group => $byKey) {
                if ($group !== $section) {
                    $rows[] = $this->heading($group, $this->label("cash_flow.{$group}"), 1);
                }
                foreach ($byKey as $key => $amounts) {
                    $amounts = array_map(fn ($c) => Money::of($amounts[$c] ?? 0), ['current' => 'current', 'comparative' => 'comparative']);
                    $rows[] = ['type' => 'account', 'key' => $key, 'label' => $this->label(($method === 'direct' ? 'cash_flow.lines.' : 'cash_flow.tags.').$key), 'level' => $group !== $section ? 2 : 1, 'amounts' => $amounts];
                    $sectionTotal = $this->addAmounts($sectionTotal, $amounts);
                }
            }
            $totals["net_{$section}"] = $sectionTotal;
            $rows[] = $this->total("net_{$section}", $this->label("cash_flow.net_{$section}"), $sectionTotal);
            $net = $this->addAmounts($net, $sectionTotal);
        }

        $opening = array_map(fn (array $c) => $c['opening'], $columns);
        $closing = array_map(fn (array $c) => $c['closing'], $columns);
        $totals += ['kenaikan_bersih' => $net, 'kas_awal' => $opening, 'kas_akhir' => $this->addAmounts($opening, $net)];
        $rows[] = ['type' => 'subtotal', 'key' => 'kenaikan_bersih', 'label' => $this->label('cash_flow.kenaikan_bersih'), 'level' => 0, 'amounts' => $net];
        $rows[] = ['type' => 'account', 'key' => 'kas_awal', 'label' => $this->label('cash_flow.kas_awal'), 'level' => 0, 'amounts' => $opening];
        $rows[] = ['type' => 'subtotal', 'key' => 'kas_akhir', 'label' => $this->label('cash_flow.kas_akhir'), 'level' => 0, 'amounts' => $totals['kas_akhir']];

        $statement = $this->statement('cash_flow', $tier, $columnMeta, $filters, $rows, $totals, [
            // The cash accounts' own closing balance must equal opening + net change (misclassification guard).
            'is_reconciled' => array_map(fn ($c) => Money::cmp($closing[$c], $totals['kas_akhir'][$c]) === 0, ['current' => 'current', 'comparative' => 'comparative']),
            'closing_cash' => $closing,
        ]);
        $statement['method'] = $method;
        $statement['method_label'] = $this->label("cash_flow.{$method}");

        return $statement;
    }

    // ------------------------------------------------------------------ Neraca Saldo

    public function trialBalance(string|Carbon $start, string|Carbon $end, array $filters = []): array
    {
        $start = Carbon::parse($start)->startOfDay();
        $end = Carbon::parse($end)->startOfDay();
        $opening = $this->openingTotals($start, $end, $filters, true);
        $movement = $this->totals($start, $end, $filters, false, null, true, true);
        $sumKeys = ['opening_debit', 'opening_credit', 'movement_debit', 'movement_credit', 'closing_debit', 'closing_credit'];
        $sums = array_fill_keys($sumKeys, '0.00');
        $rows = [];

        foreach ($this->accounts() as $account) {
            $id = (string) $account->id;
            if (! isset($opening[$id]) && ! isset($movement[$id])) {
                continue;
            }
            $open = Money::sub($opening[$id]['debit'] ?? '0', $opening[$id]['credit'] ?? '0');
            $debit = Money::of($movement[$id]['debit'] ?? 0);
            $credit = Money::of($movement[$id]['credit'] ?? 0);
            if (Money::isZero($open) && Money::isZero($debit) && Money::isZero($credit)) {
                continue; // e.g. a P&L account closed in an earlier year: nothing to show
            }
            $close = Money::add($open, Money::sub($debit, $credit));
            $row = [
                'account_id' => $id, 'code' => $account->code, 'name' => $account->name, 'account_type' => $account->account_type,
                'normal_balance' => $account->normal_balance,
                'opening_debit' => $this->debitSide($open), 'opening_credit' => $this->creditSide($open),
                'movement_debit' => $debit, 'movement_credit' => $credit,
                'closing_debit' => $this->debitSide($close), 'closing_credit' => $this->creditSide($close),
            ];
            foreach ($sumKeys as $key) {
                $sums[$key] = Money::add($sums[$key], $row[$key]);
            }
            $rows[] = $row;
        }

        return [
            'statement' => 'trial_balance',
            'title' => $this->label('titles.trial_balance'),
            'period' => ['start_date' => $start->toDateString(), 'end_date' => $end->toDateString()],
            'columns' => array_combine(['code', 'account', ...$sumKeys], array_map(fn ($k) => $this->label("columns.{$k}"), ['code', 'account', ...$sumKeys])),
            'filters' => $this->appliedFilters($filters),
            'rows' => $rows,
            'totals' => $sums,
            'checks' => [
                'is_balanced' => Money::cmp($sums['closing_debit'], $sums['closing_credit']) === 0
                    && Money::cmp($sums['movement_debit'], $sums['movement_credit']) === 0
                    && Money::cmp($sums['opening_debit'], $sums['opening_credit']) === 0,
            ],
        ];
    }

    // ------------------------------------------------------------------ Saldo per Kategori Akun (5.4)

    /** category type => [section key, sign (debit-positive 1 / credit-positive -1), source] */
    public const CATEGORY_SECTIONS = [
        'ASSET' => ['aset', 1, 'balances'],
        'LIABILITY' => ['liabilitas', -1, 'balances'],
        'EQUITY' => ['ekuitas', -1, 'balances'],
        'REVENUE' => ['pendapatan', -1, 'movements'],
        'EXPENSE' => ['beban', 1, 'movements'],
    ];

    /**
     * Account-category balance tree (5.4): SAK sections -> categories -> subcategories -> accounts, every category with
     * its rolled-up total (`sections`), plus the flattened statement `rows` (exports). aset/liabilitas/ekuitas are
     * balances at the end of $end (ekuitas adds the unclosed earnings, as the Laporan Posisi Keuangan); pendapatan/beban
     * are movements in [$start, $end] without year-end closing journals, as the Laporan Laba Rugi ($start default:
     * fiscal year start). Same source (totals(): daily balances or posted + reversed lines) and filters as the
     * statements. An account sits in the section of its account_type element, the statements' rule (no type = aset),
     * under its own category; a category holding accounts of another element (a legacy chart) also shows, pruned, in
     * that section. Amounts are signed to the section's normal side. Zero accounts and empty categories are left out
     * unless $includeZero (then only in the section of the category type). The P&L subtotal is `laba_periode_berjalan`
     * (pendapatan - beban of [$start, $end]); `laba_tahun_berjalan` is the equity row, fiscal year to date as in the
     * Laporan Posisi Keuangan.
     */
    public function categoryTree(string|Carbon|null $start, string|Carbon $end, array $filters = [], bool $includeZero = false): array
    {
        $end = Carbon::parse($end)->startOfDay();
        $start = $start ? Carbon::parse($start)->startOfDay() : $this->fiscalYearStart($end);
        $position = $this->positionColumn($end, $filters);
        $sources = ['balances' => $position['balances'], 'movements' => $this->totals($start, $end, $filters, true)];
        $accounts = $this->accounts()->groupBy(fn (Account $a) => (string) $a->category_id);
        $categories = AccountCategory::query()->orderBy('sequence_no')->orderBy('category_code')->get();
        $byParent = $categories->groupBy(fn (AccountCategory $c) => (string) $c->parent_id);
        $rows = [];

        // Returns the node or null (pruned); appends its rows (category, subcategories, accounts) to $rows.
        $node = function (AccountCategory $category, int $level, int $sign, array $source, string $element, bool $keepEmpty) use (&$node, &$rows, $byParent, $accounts): ?array {
            $at = count($rows);
            $rows[] = null; // placeholder keeps the category before its children
            $children = [];
            $lines = [];
            $total = Money::of(0);
            foreach ($byParent->get((string) $category->id, collect()) as $child) {
                if (($built = $node($child, $level + 1, $sign, $source, $element, $keepEmpty)) !== null) {
                    $children[] = $built;
                    $total = Money::add($total, $built['total']);
                }
            }
            foreach ($accounts->get((string) $category->id, collect())->filter(fn (Account $a) => $this->element($a) === $element) as $account) {
                $balance = $this->signed($source[(string) $account->id] ?? '0', $sign);
                if (! $keepEmpty && Money::isZero($balance)) {
                    continue;
                }
                $lines[] = ['account_id' => (string) $account->id, 'code' => $account->code, 'name' => $account->name, 'is_header' => ! $account->is_postable, 'balance' => $balance];
                $rows[] = ['type' => 'account', 'account_id' => (string) $account->id, 'code' => $account->code, 'label' => $account->name, 'level' => $level + 1, 'amounts' => ['current' => $balance]];
                $total = Money::add($total, $balance);
            }
            if (! $keepEmpty && $children === [] && $lines === []) {
                array_splice($rows, $at);

                return null;
            }
            $rows[$at] = ['type' => 'category', 'category_id' => (string) $category->id, 'code' => $category->category_code, 'label' => $category->category_name, 'level' => $level, 'amounts' => ['current' => $total]];

            return ['category_id' => (string) $category->id, 'code' => $category->category_code, 'name' => $category->category_name,
                'level' => $level, 'total' => $total, 'children' => $children, 'accounts' => $lines];
        };

        $sections = [];
        $totals = [];
        foreach (self::CATEGORY_SECTIONS as $type => [$key, $sign, $source]) {
            $rows[] = $this->heading($key, $this->label("category_tree.{$key}"));
            $nodes = [];
            $total = Money::of(0);
            foreach ($byParent->get('', collect()) as $root) {
                $keepEmpty = $includeZero && strtoupper((string) $root->type) === $type;
                if (($built = $node($root, 1, $sign, $sources[$source], strtolower($type), $keepEmpty)) !== null) {
                    $nodes[] = $built;
                    $total = Money::add($total, $built['total']);
                }
            }
            $section = ['key' => $key, 'type' => $type, 'label' => $this->label("category_tree.{$key}"), 'categories' => $nodes];
            if ($key === 'ekuitas') {
                $section['earnings'] = [];
                foreach (['saldo_laba_belum_ditutup' => 'prior_earnings', 'laba_tahun_berjalan' => 'current_earnings'] as $earningsKey => $field) {
                    if ($includeZero || ! Money::isZero($position[$field])) {
                        $section['earnings'][] = ['key' => $earningsKey, 'label' => $this->label("financial_position.{$earningsKey}"), 'balance' => $position[$field]];
                        $rows[] = ['type' => 'account', 'key' => $earningsKey, 'label' => $this->label("financial_position.{$earningsKey}"), 'level' => 1, 'amounts' => ['current' => $position[$field]]];
                    }
                    $total = Money::add($total, $position[$field]);
                }
            }
            $sections[] = $section + ['total' => $total];
            $totals["total_{$key}"] = ['current' => $total];
            $rows[] = $this->total("total_{$key}", $this->label("category_tree.total_{$key}"), ['current' => $total]);
            if ($key === 'ekuitas') {
                $totals['total_liabilitas_dan_ekuitas'] = ['current' => Money::add($totals['total_liabilitas']['current'], $total)];
                $rows[] = $this->total('total_liabilitas_dan_ekuitas', $this->label('financial_position.total_liabilitas_dan_ekuitas'), $totals['total_liabilitas_dan_ekuitas']);
            }
        }
        $totals['laba_periode_berjalan'] = ['current' => Money::sub($totals['total_pendapatan']['current'], $totals['total_beban']['current'])];
        $rows[] = ['type' => 'subtotal', 'key' => 'laba_periode_berjalan', 'label' => $this->label('category_tree.laba_periode_berjalan'), 'level' => 0, 'amounts' => $totals['laba_periode_berjalan']];

        $statement = $this->statement('category_tree', null, [
            'current' => ['label' => $this->label('columns.current'), 'start_date' => $start->toDateString(), 'end_date' => $end->toDateString()],
        ], $filters, $rows, $totals, [
            'is_balanced' => ['current' => Money::cmp($totals['total_aset']['current'], $totals['total_liabilitas_dan_ekuitas']['current']) === 0],
        ]);
        $statement['sections'] = $sections;

        return $statement;
    }

    // ------------------------------------------------------------------ Buku Besar

    public function generalLedger(string $accountId, string|Carbon $start, string|Carbon $end, int $page = 1, int $perPage = 100, array $filters = []): array
    {
        $account = $this->accounts()->get($accountId) ?? throw ValidationException::withMessages(['account_id' => [__('accounting::messages.statements.account_required')]]);
        $start = Carbon::parse($start)->startOfDay();
        $end = Carbon::parse($end)->startOfDay();
        $perPage = max(1, min($perPage, (int) config('accounting.statements.max_per_page', 500)));
        $page = max(1, $page);
        $ids = $this->descendantIds($account);
        $debitNormal = $account->normal_balance !== 'credit';
        $toBalance = fn (string $debit, string $credit) => $debitNormal ? Money::sub($debit, $credit) : Money::sub($credit, $debit);

        $openingTotals = $this->openingTotals($start, $end, $filters, true);
        $rangeTotals = $this->totals($start, $end, $filters, false, null, true, true);
        $opening = $closing = Money::of(0);
        $rangeDebit = $rangeCredit = Money::of(0);
        foreach ($ids as $id) {
            $opening = Money::add($opening, $toBalance($openingTotals[$id]['debit'] ?? '0', $openingTotals[$id]['credit'] ?? '0'));
            $rangeDebit = Money::add($rangeDebit, Money::of($rangeTotals[$id]['debit'] ?? 0));
            $rangeCredit = Money::add($rangeCredit, Money::of($rangeTotals[$id]['credit'] ?? 0));
        }
        $closing = Money::add($opening, $toBalance($rangeDebit, $rangeCredit));

        $base = fn () => $this->excludeOpening($this->linesQuery($start, $end, $filters))->whereIn($this->col('journal_entry_details.account_id'), $ids);
        $total = $base()->count();
        $ordered = fn (Builder $q) => $q->orderBy($this->col('journal_entries.trx_date'))->orderBy($this->col('journal_entries.journal_no'))->orderBy($this->col('journal_entry_details.id'));

        // Running balance at the top of the page = opening + all lines before it (same ordering).
        $before = DB::connection($this->connection())->query()->fromSub(
            $ordered($base()->select([$this->col('journal_entry_details.debit'), $this->col('journal_entry_details.credit')]))->limit(($page - 1) * $perPage),
            'previous'
        )->selectRaw('SUM(debit) as debit, SUM(credit) as credit')->first();
        $balance = Money::add($opening, $toBalance(Money::of($before->debit ?? 0), Money::of($before->credit ?? 0)));

        $rows = [];
        foreach ($ordered($base()->select([
            $this->col('journal_entries.trx_date'), $this->col('journal_entries.journal_no'), $this->col('journal_entries.reference_no'),
            $this->col('journal_entries.description as journal_description'), $this->col('journal_entry_details.description'),
            $this->col('journal_entry_details.account_id'), $this->col('journal_entry_details.debit'), $this->col('journal_entry_details.credit'),
            $this->col('journal_entry_details.journal_entry_id'),
        ]))->forPage($page, $perPage)->get() as $line) {
            $debit = Money::of($line->debit);
            $credit = Money::of($line->credit);
            $balance = Money::add($balance, $toBalance($debit, $credit));
            $rows[] = [
                'date' => substr((string) $line->trx_date, 0, 10), 'journal_entry_id' => $line->journal_entry_id, 'journal_no' => $line->journal_no,
                'reference_no' => $line->reference_no, 'account_id' => $line->account_id,
                'description' => $line->description ?: $line->journal_description, 'debit' => $debit, 'credit' => $credit, 'balance' => $balance,
            ];
        }

        return [
            'statement' => 'general_ledger',
            'title' => $this->label('titles.general_ledger'),
            'account' => ['id' => (string) $account->id, 'code' => $account->code, 'name' => $account->name, 'normal_balance' => $account->normal_balance, 'is_header' => ! $account->is_postable],
            'period' => ['start_date' => $start->toDateString(), 'end_date' => $end->toDateString()],
            'columns' => array_combine(['date', 'journal_no', 'reference_no', 'description', 'debit', 'credit', 'balance'], array_map(fn ($k) => $this->label("columns.{$k}"), ['date', 'journal_no', 'reference_no', 'description', 'debit', 'credit', 'balance'])),
            'filters' => $this->appliedFilters($filters),
            'opening_balance' => $opening,
            'closing_balance' => $closing,
            'totals' => ['debit' => $rangeDebit, 'credit' => $rangeCredit],
            'rows' => $rows,
            'meta' => ['current_page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => max(1, intdiv($total + $perPage - 1, $perPage))],
        ];
    }

    // ------------------------------------------------------------------ Jurnal Umum

    public function generalJournal(string|Carbon $start, string|Carbon $end, int $page = 1, int $perPage = 50, array $filters = []): array
    {
        $start = Carbon::parse($start)->startOfDay();
        $end = Carbon::parse($end)->startOfDay();
        $perPage = max(1, min($perPage, (int) config('accounting.statements.max_per_page', 500)));
        $page = max(1, $page);
        $journals = DB::connection($this->connection())->table($this->col('journal_entries'))
            ->whereIn($this->col('journal_entries.status'), $this->ledgerStatuses())
            ->where($this->col('journal_entries.trx_date'), '>=', $start->toDateString())
            ->where($this->col('journal_entries.trx_date'), '<', $end->copy()->addDay()->toDateString());
        AccountingTenancy::scope($journals, $this->col('journal_entries'));
        $this->applyFilters($journals, $filters, true);
        $total = (clone $journals)->count();
        $page_rows = $journals->orderBy('trx_date')->orderBy('journal_no')->forPage($page, $perPage)
            ->get(['id', 'journal_no', 'trx_date', 'reference_no', 'description', 'source_type', 'status']);

        $lines = $page_rows->isEmpty() ? collect() : DB::connection($this->connection())->table($this->col('journal_entry_details'))
            ->whereIn('journal_entry_id', $page_rows->pluck('id'))
            ->orderBy('journal_entry_id')->orderByDesc('debit')->orderBy('id')
            ->tap(fn (Builder $q) => $this->applyFilters($q, array_intersect_key($filters, array_filter(self::DIMENSIONS, fn ($t) => $t === 'journal_entry_details')), false, true))
            ->get(['journal_entry_id', 'account_id', 'description', 'debit', 'credit'])->groupBy('journal_entry_id');
        $accounts = $this->accounts();
        $sumDebit = $sumCredit = Money::of(0);

        $rows = $page_rows->map(function ($journal) use ($lines, $accounts, &$sumDebit, &$sumCredit) {
            return [
                'journal_entry_id' => $journal->id, 'journal_no' => $journal->journal_no, 'date' => substr((string) $journal->trx_date, 0, 10),
                'reference_no' => $journal->reference_no, 'description' => $journal->description, 'source_type' => $journal->source_type, 'status' => $journal->status,
                'lines' => $lines->get($journal->id, collect())->map(function ($line) use ($accounts, &$sumDebit, &$sumCredit) {
                    $account = $accounts->get((string) $line->account_id);
                    $sumDebit = Money::add($sumDebit, Money::of($line->debit));
                    $sumCredit = Money::add($sumCredit, Money::of($line->credit));

                    return ['account_id' => $line->account_id, 'code' => $account?->code, 'name' => $account?->name, 'description' => $line->description, 'debit' => Money::of($line->debit), 'credit' => Money::of($line->credit)];
                })->values()->all(),
            ];
        })->values()->all();

        return [
            'statement' => 'general_journal',
            'title' => $this->label('titles.general_journal'),
            'period' => ['start_date' => $start->toDateString(), 'end_date' => $end->toDateString()],
            'columns' => array_combine(['date', 'journal_no', 'code', 'account', 'description', 'debit', 'credit'], array_map(fn ($k) => $this->label("columns.{$k}"), ['date', 'journal_no', 'code', 'account', 'description', 'debit', 'credit'])),
            'filters' => $this->appliedFilters($filters),
            'rows' => $rows,
            'totals' => ['debit' => $sumDebit, 'credit' => $sumCredit],
            'meta' => ['current_page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => max(1, intdiv($total + $perPage - 1, $perPage))],
        ];
    }

    // ------------------------------------------------------------------ ledger access

    /**
     * Posted totals per account in [from, to] (from null = since the beginning).
     *
     * @param  bool  $excludeClosing  drop year-end closing journals (period performance)
     * @param  list<string>|null  $cashIds  only journals that touch one of these accounts (direct cash flow)
     * @param  bool  $sides  true: [account_id => [debit, credit]]; false: [account_id => debit - credit]
     * @param  bool  $excludeOpening  drop OPENING_BALANCE journals (movement reports: they are saldo awal, see openingTotals())
     */
    public function totals(?Carbon $from, Carbon $to, array $filters = [], bool $excludeClosing = false, ?array $cashIds = null, bool $sides = false, bool $excludeOpening = false): array
    {
        if ($excludeOpening && $cashIds === null) {
            // Daily rows carry no opening flag: subtract the (few) opening journals' lines from the totals.
            return $this->combine($this->totals($from, $to, $filters, $excludeClosing, null, $sides), $this->openingLines($from, $to, $filters, $sides), $sides, -1);
        }

        // Daily balance table when it can answer (no cash-journal subset, only tracked dimensions).
        $daily = $cashIds === null
            ? app(DailyBalanceService::class)->totals(null, $from ?? Carbon::create(1, 1, 1), $to, $this->appliedFilters($filters), $excludeClosing)
            : null;
        if ($daily !== null) {
            $result = [];
            foreach ($daily as $row) {
                $debit = Money::of($row->total_debit ?? 0);
                $credit = Money::of($row->total_credit ?? 0);
                $result[(string) $row->account_id] = $sides ? ['debit' => $debit, 'credit' => $credit] : Money::sub($debit, $credit);
            }

            return $result;
        }

        $query = $this->linesQuery($from, $to, $filters);
        if ($excludeClosing) {
            $query->where(fn ($q) => $q->whereNull($this->col('journal_entries.source_type'))->orWhere($this->col('journal_entries.source_type'), '!=', ClosingService::CLOSING_SOURCE_TYPE));
        }
        if ($excludeOpening) {
            $this->excludeOpening($query);
        }
        if ($cashIds !== null) {
            $query->whereIn($this->col('journal_entries.id'), fn ($q) => $q->select('journal_entry_id')->from($this->col('journal_entry_details'))->whereIn('account_id', $cashIds));
        }

        return $this->sumByAccount($query, $sides);
    }

    /**
     * Balances at the start of [from, to]: everything before $from plus the OPENING_BALANCE journals dated inside
     * the period. An opening balance is the position at the start of its cut-over date, never period activity,
     * so a report whose period contains the cut-over date shows it as saldo awal (kas awal, Neraca Saldo opening
     * columns, Perubahan Ekuitas saldo awal) and its movements exclude it (totals(..., excludeOpening: true)).
     */
    public function openingTotals(Carbon $from, Carbon $to, array $filters = [], bool $sides = false): array
    {
        return $this->combine($this->totals(null, $from->copy()->subDay(), $filters, false, null, $sides), $this->openingLines($from, $to, $filters, $sides), $sides, 1);
    }

    /** Totals of the OPENING_BALANCE journals dated in [from, to]. */
    protected function openingLines(?Carbon $from, Carbon $to, array $filters, bool $sides): array
    {
        return $this->sumByAccount($this->linesQuery($from, $to, $filters)->where($this->col('journal_entries.source_type'), OpeningBalanceService::SOURCE_TYPE), $sides);
    }

    protected function excludeOpening(Builder $query): Builder
    {
        return $query->where(fn ($q) => $q->whereNull($this->col('journal_entries.source_type'))->orWhere($this->col('journal_entries.source_type'), '!=', OpeningBalanceService::SOURCE_TYPE));
    }

    /** $a + $sign * $b for two totals() maps of the same shape. */
    protected function combine(array $a, array $b, bool $sides, int $sign): array
    {
        $op = fn (string $x, string $y) => $sign > 0 ? Money::add($x, $y) : Money::sub($x, $y);
        foreach ($b as $id => $value) {
            $base = $a[$id] ?? ($sides ? ['debit' => Money::of(0), 'credit' => Money::of(0)] : Money::of(0));
            $a[$id] = $sides
                ? ['debit' => $op($base['debit'], $value['debit']), 'credit' => $op($base['credit'], $value['credit'])]
                : $op($base, $value);
            if ($sign < 0 && ($sides ? Money::isZero($a[$id]['debit']) && Money::isZero($a[$id]['credit']) : Money::isZero($a[$id]))) {
                unset($a[$id]);
            }
        }

        return $a;
    }

    protected function sumByAccount(Builder $query, bool $sides): array
    {
        $grammar = $query->getGrammar();
        $result = [];
        foreach ($query->groupBy($this->col('journal_entry_details.account_id'))
            ->select($this->col('journal_entry_details.account_id'))
            ->selectRaw('SUM('.$grammar->wrap($this->col('journal_entry_details.debit')).') as debit')
            ->selectRaw('SUM('.$grammar->wrap($this->col('journal_entry_details.credit')).') as credit')
            ->get() as $row) {
            $debit = Money::of($row->debit ?? 0);
            $credit = Money::of($row->credit ?? 0);
            $result[(string) $row->account_id] = $sides ? ['debit' => $debit, 'credit' => $credit] : Money::sub($debit, $credit);
        }

        return $result;
    }

    protected function linesQuery(?Carbon $from, Carbon $to, array $filters): Builder
    {
        $query = DB::connection($this->connection())->table($this->col('journal_entry_details'))
            ->join($this->col('journal_entries'), $this->col('journal_entries.id'), '=', $this->col('journal_entry_details.journal_entry_id'))
            ->whereIn($this->col('journal_entries.status'), $this->ledgerStatuses())
            // Plain range predicates (index friendly); "< next day" also matches datetime-stored dates.
            ->where($this->col('journal_entries.trx_date'), '<', $to->copy()->addDay()->toDateString());
        if ($from) {
            $query->where($this->col('journal_entries.trx_date'), '>=', $from->toDateString());
        }
        AccountingTenancy::scope($query, $this->col('journal_entries'));
        $this->applyFilters($query, $filters);

        return $query;
    }

    /** Reversed originals stay in the ledger next to their reversal (both net to zero). */
    protected function ledgerStatuses(): array
    {
        return [JournalStatus::POSTED->value, JournalStatus::REVERSED->value];
    }

    protected function applyFilters(Builder $query, array $filters, bool $headerOnly = false, bool $linesOnly = false): void
    {
        foreach (self::DIMENSIONS as $dimension => $table) {
            $value = $filters[$dimension] ?? null;
            if ($value === null || $value === '' || ($headerOnly && $table !== 'journal_entries') || ($linesOnly && $table !== 'journal_entry_details')) {
                continue;
            }
            if (! $this->hasColumn($table, $dimension)) {
                throw ValidationException::withMessages([$dimension => [__('accounting::messages.statements.dimension_unavailable', ['dimension' => $dimension])]]);
            }
            $query->where($linesOnly ? $dimension : $this->col("{$table}.{$dimension}"), $value);
        }
    }

    protected function appliedFilters(array $filters): array
    {
        return array_filter(array_intersect_key($filters, self::DIMENSIONS), fn ($v) => $v !== null && $v !== '');
    }

    protected function hasColumn(string $table, string $column): bool
    {
        // Keyed by database: the service is a singleton and tenants switch databases.
        $key = DB::connection($this->connection())->getDatabaseName().'|'.$table.'.'.$column;

        return $this->columnCache[$key] ??= Schema::connection($this->connection())->hasColumn($this->col($table), $column);
    }

    /**
     * Balance-sheet column at the end of $asOf: balances (debit - credit) of every account, and the profit
     * not yet closed into equity: prior fiscal years (prior_earnings) and the current one (current_earnings).
     */
    protected function positionColumn(Carbon $asOf, array $filters, ?Carbon $openingUntil = null): array
    {
        // $openingUntil: also count OPENING_BALANCE journals dated (asOf, openingUntil] (saldo awal of a period).
        $balances = $openingUntil ? $this->openingTotals($asOf->copy()->addDay(), $openingUntil, $filters) : $this->totals(null, $asOf, $filters);
        $beforeYear = $this->totals(null, $this->fiscalYearStart($asOf)->subDay(), $filters);
        $total = $this->profitOf($balances);
        $prior = $this->profitOf($beforeYear);

        return ['balances' => $balances, 'prior_earnings' => $prior, 'current_earnings' => Money::sub($total, $prior)];
    }

    /** Profit (credit-positive) of the P&L accounts in a debit-minus-credit totals map. */
    protected function profitOf(array $totals): string
    {
        $profit = Money::of(0);
        foreach ($this->accounts() as $account) {
            if (isset($totals[(string) $account->id]) && $this->type($account)->isProfitOrLoss()) {
                $profit = Money::sub($profit, $totals[(string) $account->id]);
            }
        }

        return $profit;
    }

    // ------------------------------------------------------------------ helpers

    /** @return Collection<string, Account> keyed by id, ordered by code */
    protected function accounts(): Collection
    {
        return Account::query()->orderBy('code')->get()->keyBy(fn (Account $a) => (string) $a->id);
    }

    protected function type(Account $account): AccountType
    {
        return AccountType::tryFrom((string) $account->account_type) ?? AccountType::ASSET;
    }

    protected function element(Account $account): string
    {
        return $this->type($account)->element();
    }

    /**
     * Rows for a set of accounts as a tree (headers carry the sum of their descendants); branches that are
     * zero in every column are left out.
     */
    protected function accountRows(Collection $members, array $columns, callable $amountOf, int $level): array
    {
        $ids = $members->keys()->all();
        $children = $members->groupBy(fn (Account $a) => in_array((string) $a->parent_id, $ids, true) ? (string) $a->parent_id : '__root__');
        $rows = [];

        $walk = function (Account $account, int $depth) use (&$walk, &$rows, $children, $columns, $amountOf): array {
            $id = (string) $account->id;
            $position = count($rows);
            $rows[] = null; // placeholder keeps header before its children
            $amounts = array_map(fn (array $column) => $amountOf($column, $id), $columns);
            foreach ($children->get($id, collect()) as $child) {
                $amounts = $this->addAmounts($amounts, $walk($child, $depth + 1));
            }
            if ($this->isZeroAmounts($amounts)) {
                array_splice($rows, $position);

                return $amounts;
            }
            $rows[$position] = [
                'type' => 'account', 'account_id' => $id, 'code' => $account->code, 'label' => $account->name,
                'is_header' => ! $account->is_postable, 'level' => $depth, 'amounts' => $amounts,
            ];

            return $amounts;
        };

        foreach ($children->get('__root__', collect()) as $root) {
            $walk($root, $level);
        }

        return $rows;
    }

    /** Sum of the top-level account rows (headers already include their children). */
    protected function sumRows(array $rows): array
    {
        $minLevel = $rows === [] ? 0 : min(array_column($rows, 'level'));
        $sum = $this->zero();
        foreach ($rows as $row) {
            if ($row['level'] === $minLevel) {
                $sum = $this->addAmounts($sum, $row['amounts']);
            }
        }

        return $sum;
    }

    protected function descendantIds(Account $account): array
    {
        $all = $this->accounts();
        $ids = [(string) $account->id];
        for ($i = 0; $i < count($ids); $i++) {
            foreach ($all->where('parent_id', $ids[$i]) as $child) {
                $ids[] = (string) $child->id;
            }
        }

        return $ids;
    }

    /** @return array{0: array{current: array{0: Carbon, 1: Carbon}, comparative: array{0: Carbon, 1: Carbon}}, 1: array} */
    protected function periods($start, $end, $compareStart, $compareEnd): array
    {
        $start = Carbon::parse($start)->startOfDay();
        $end = Carbon::parse($end)->startOfDay();
        $compareStart = $compareStart ? Carbon::parse($compareStart)->startOfDay() : $start->copy()->subYearNoOverflow();
        $compareEnd = $compareEnd ? Carbon::parse($compareEnd)->startOfDay() : $end->copy()->subYearNoOverflow();

        return [
            ['current' => [$start, $end], 'comparative' => [$compareStart, $compareEnd]],
            [
                'current' => ['label' => $this->label('columns.current'), 'start_date' => $start->toDateString(), 'end_date' => $end->toDateString()],
                'comparative' => ['label' => $this->label('columns.comparative'), 'start_date' => $compareStart->toDateString(), 'end_date' => $compareEnd->toDateString()],
            ],
        ];
    }

    protected function statement(string $key, ?string $tier, array $columns, array $filters, array $rows, array $totals, array $checks, ?string $titleKey = null): array
    {
        return [
            'statement' => $key,
            'title' => $this->label('titles.'.($titleKey ?? $key)),
            'tier' => $this->tier($tier),
            'currency' => 'IDR',
            'columns' => $columns,
            'filters' => $this->appliedFilters($filters),
            'rows' => $rows,
            'totals' => $totals,
            'checks' => $checks,
        ];
    }

    protected function heading(string $key, string $label, int $level = 0): array
    {
        return ['type' => 'heading', 'key' => $key, 'label' => $label, 'level' => $level];
    }

    protected function total(string $key, string $label, array $amounts, int $level = 0): array
    {
        return ['type' => 'total', 'key' => $key, 'label' => $label, 'level' => $level, 'amounts' => $amounts];
    }

    protected function signed(string $debitMinusCredit, int $sign): string
    {
        return $sign > 0 ? Money::of($debitMinusCredit) : Money::sub('0', $debitMinusCredit);
    }

    protected function debitSide(string $balance): string
    {
        return Money::cmp($balance, '0') > 0 ? $balance : Money::of(0);
    }

    protected function creditSide(string $balance): string
    {
        return Money::cmp($balance, '0') < 0 ? Money::sub('0', $balance) : Money::of(0);
    }

    protected function zero(): array
    {
        return ['current' => Money::of(0), 'comparative' => Money::of(0)];
    }

    protected function addAmounts(array $a, array $b): array
    {
        return ['current' => Money::add($a['current'], $b['current']), 'comparative' => Money::add($a['comparative'], $b['comparative'])];
    }

    protected function subAmounts(array $a, array $b): array
    {
        return ['current' => Money::sub($a['current'], $b['current']), 'comparative' => Money::sub($a['comparative'], $b['comparative'])];
    }

    protected function isZeroAmounts(array $amounts): bool
    {
        return Money::isZero($amounts['current']) && Money::isZero($amounts['comparative']);
    }

    protected function fiscalYearStart(Carbon $date): Carbon
    {
        $startMonth = min(12, max(1, (int) config('accounting.fiscal.start_month', 1)));
        $start = Carbon::create($date->year, $startMonth, 1)->startOfDay();

        return $start->gt($date) ? $start->subYear() : $start;
    }

    protected function tier(?string $tier): string
    {
        $tier ??= (string) config('accounting.coa.tier', 'sak_ep');

        return in_array($tier, CoaTemplate::TIERS, true) ? $tier : 'sak_ep';
    }

    protected function label(string $key, array $replace = []): string
    {
        // Koperasi: the year's result is Sisa Hasil Usaha, not laba.
        if ((str_ends_with($key, '.laba_tahun_berjalan') || str_ends_with($key, '.laba_periode_berjalan')) && $this->isKoperasi()) {
            $key = 'koperasi.'.substr($key, strrpos($key, '.') + 1);
        }

        // Captions follow accounting.default_language (Indonesian SAK terms by default), not the request locale.
        return (string) __('accounting::reports.'.$key, $replace, (string) config('accounting.default_language', 'id'));
    }

    protected function isKoperasi(): bool
    {
        // Not memoised: the service is a singleton and the chart differs per tenant.
        return Account::query()->where('template_key', 'shu_belum_dibagi')->exists();
    }

    protected function col(string $table): string
    {
        return config('accounting.table_prefix', 'acc_').$table;
    }

    protected function connection(): ?string
    {
        return app(AccountingConnectionResolver::class)->resolveTransactionDataConnection();
    }
}
