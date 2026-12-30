<?php

namespace ESolution\LaravelAccounting\Services;

use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Support\Money;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Ringkasan Laba Rugi per tenant (5.2 G7a, docs/consolidated-reports.md): KPIs read from each tenant's own
 * Laporan Laba Rugi totals (accounts classified by account_type, never by code), with the previous period
 * (MoM) and the same period last year (YoY), a combined total, a per-tenant detail and an account breakdown.
 * Margins are percentages of pendapatan (null when pendapatan is zero); amounts are decimal strings.
 */
class ProfitLossSummaryService
{
    /** KPI key => Laporan Laba Rugi totals key. */
    public const AMOUNTS = [
        'pendapatan' => 'total_pendapatan',
        'beban_pokok' => 'total_beban_pokok',
        'laba_kotor' => 'laba_kotor',
        'beban_usaha' => 'total_beban_usaha',
        'laba_usaha' => 'laba_usaha',
        'laba_bersih' => 'laba_tahun_berjalan',
    ];

    /** Margin key => profit KPI it divides by pendapatan. */
    public const MARGINS = ['margin_laba_kotor' => 'laba_kotor', 'margin_laba_usaha' => 'laba_usaha', 'margin_laba_bersih' => 'laba_bersih'];

    public function __construct(protected ConsolidatedStatementService $consolidated, protected StatementService $statements) {}

    /**
     * One row per tenant: current, previous (MoM: the same number of whole months before, else the same number
     * of days before) and last_year (YoY) KPIs with deltas, plus the combined total.
     */
    public function summary(array $tenants, string|Carbon $start, string|Carbon $end, array $filters = [], array $options = []): array
    {
        return $this->build($tenants, $start, $end, $filters, $options, false);
    }

    /** One tenant: its summary row plus its Laporan Laba Rugi (current vs previous period). */
    public function detail(string $tenant, string|Carbon $start, string|Carbon $end, array $filters = [], array $options = []): array
    {
        $result = $this->build([$tenant], $start, $end, $filters, $options, true);
        $result['summary'] = $result['rows'][0] ?? null;
        unset($result['rows'], $result['total']);

        return $result;
    }

    /**
     * Rincian akun per tenant: debit / kredit mutations of one account code (with its sub-accounts) in the period,
     * saldo awal and saldo akhir (normal-balance signed, opening-balance journals count as saldo awal). A tenant
     * without the account fails (reported), never dropped.
     */
    public function accountBreakdown(array $tenants, string $accountCode, string|Carbon $start, string|Carbon $end, array $filters = [], array $options = []): array
    {
        [$start, $end] = [Carbon::parse($start)->toDateString(), Carbon::parse($end)->toDateString()];
        $filters = ConsolidatedStatementService::dimensionFilters($filters);
        $run = $this->consolidated->forEachTenant($tenants, function () use ($accountCode, $start, $end, $filters) {
            $account = Account::query()->where('code', $accountCode)->first()
                ?? throw ValidationException::withMessages(['account_code' => [Trans::get('consolidation.account_not_found', ['code' => $accountCode])]]);
            $ledger = $this->statements->generalLedger((string) $account->id, $start, $end, 1, 1, $filters);

            return [
                'code' => $account->code, 'name' => $account->name, 'normal_balance' => $account->normal_balance,
                'opening_balance' => $ledger['opening_balance'], 'debit' => $ledger['totals']['debit'], 'credit' => $ledger['totals']['credit'],
                'net' => Money::sub($ledger['totals']['debit'], $ledger['totals']['credit']), 'closing_balance' => $ledger['closing_balance'],
            ];
        }, $this->cacheKey('breakdown', [$accountCode, $start, $end, $filters], $options));

        $rows = [];
        $totals = ['debit' => '0.00', 'credit' => '0.00', 'net' => '0.00', 'opening_balance' => '0.00', 'closing_balance' => '0.00'];
        foreach ($run['results'] as $tenant => $row) {
            $rows[] = ['tenant' => $tenant] + $row;
            foreach ($totals as $key => $sum) {
                $totals[$key] = Money::add($sum, $row[$key]);
            }
        }
        // Balances are signed by each tenant's normal balance: only comparable when it is the same everywhere.
        $consistent = count(array_unique(array_column($rows, 'normal_balance'))) <= 1;
        if (! $consistent) {
            $totals['opening_balance'] = $totals['closing_balance'] = null;
        }

        return [
            'report' => 'account_breakdown',
            'title' => $this->label('titles.account_breakdown'),
            'account_code' => $accountCode,
            'period' => ['start_date' => $start, 'end_date' => $end],
            'columns' => $this->columns(['tenant', 'code', 'name', 'normal_balance', 'opening_balance', 'debit', 'credit', 'net', 'closing_balance']),
            'tenants' => $run['tenants'],
            'complete' => $run['complete'],
            'rows' => $rows,
            'totals' => $totals,
            'checks' => ['normal_balance_consistent' => $consistent],
        ];
    }

    // ------------------------------------------------------------------ internals

    protected function build(array $tenants, string|Carbon $start, string|Carbon $end, array $filters, array $options, bool $withStatement): array
    {
        $start = Carbon::parse($start)->startOfDay();
        $end = Carbon::parse($end)->startOfDay();
        if ($end->lt($start)) {
            throw ValidationException::withMessages(['end_date' => [Trans::get('consolidation.period_invalid')]]);
        }
        [$prevStart, $prevEnd] = $this->previousPeriod($start, $end);
        [$yoyStart, $yoyEnd] = $this->lastYear($start, $end);
        $tier = $options['tier'] ?? null;
        $filters = ConsolidatedStatementService::dimensionFilters($filters);
        $dates = array_map(fn (Carbon $d) => $d->toDateString(), [$start, $end, $prevStart, $prevEnd, $yoyStart, $yoyEnd]);

        $run = $this->consolidated->forEachTenant($tenants, function () use ($dates, $filters, $tier, $withStatement) {
            // One ledger read per period: the second statement reuses the current period's totals.
            $statements = $this->memoizing();
            $mom = $statements->profitOrLoss($dates[0], $dates[1], $dates[2], $dates[3], $filters, $tier);
            $yoy = $statements->profitOrLoss($dates[0], $dates[1], $dates[4], $dates[5], $filters, $tier);

            return [
                'current' => $this->amounts($mom['totals'], 'current'),
                'previous' => $this->amounts($mom['totals'], 'comparative'),
                'last_year' => $this->amounts($yoy['totals'], 'comparative'),
            ] + ($withStatement ? ['statement' => $mom] : []);
        }, $this->cacheKey('summary', [$dates, $filters, $tier, $withStatement], $options));

        $rows = [];
        $sum = ['current' => $this->zeroAmounts(), 'previous' => $this->zeroAmounts(), 'last_year' => $this->zeroAmounts()];
        foreach ($run['results'] as $tenant => $result) {
            $rows[] = ['tenant' => $tenant] + $this->kpiSet($result['current'], $result['previous'], $result['last_year'])
                + (isset($result['statement']) ? ['statement' => $result['statement']] : []);
            foreach ($sum as $column => $amounts) {
                foreach ($amounts as $key => $value) {
                    $sum[$column][$key] = Money::add($value, $result[$column][$key]);
                }
            }
        }

        return [
            'report' => 'profit_or_loss_summary',
            'title' => $this->label('titles.profit_or_loss_summary'),
            'period' => ['start_date' => $dates[0], 'end_date' => $dates[1]],
            'previous_period' => ['start_date' => $dates[2], 'end_date' => $dates[3]],
            'last_year_period' => ['start_date' => $dates[4], 'end_date' => $dates[5]],
            'columns' => $this->columns([...array_keys(self::AMOUNTS), ...array_keys(self::MARGINS)]),
            'tenants' => $run['tenants'],
            'complete' => $run['complete'],
            'rows' => $rows,
            'total' => $this->kpiSet($sum['current'], $sum['previous'], $sum['last_year']),
        ];
    }

    /** A StatementService that remembers totals() per argument list (fresh per tenant: never shared across tenants). */
    protected function memoizing(): StatementService
    {
        return new class extends StatementService
        {
            private array $memo = [];

            public function totals(?Carbon $from, Carbon $to, array $filters = [], bool $excludeClosing = false, ?array $cashIds = null, bool $sides = false, bool $excludeOpening = false): array
            {
                $key = serialize([$from?->toDateString(), $to->toDateString(), $filters, $excludeClosing, $cashIds, $sides, $excludeOpening]);

                return $this->memo[$key] ??= parent::totals($from, $to, $filters, $excludeClosing, $cashIds, $sides, $excludeOpening);
            }
        };
    }

    protected function amounts(array $totals, string $column): array
    {
        return array_map(fn (string $key) => Money::of($totals[$key][$column] ?? 0), self::AMOUNTS);
    }

    protected function zeroAmounts(): array
    {
        return array_map(fn () => '0.00', self::AMOUNTS);
    }

    /** KPIs (amounts + margins) of three columns and the MoM / YoY deltas. */
    protected function kpiSet(array $current, array $previous, array $lastYear): array
    {
        [$current, $previous, $lastYear] = array_map(fn (array $a) => $a + $this->margins($a), [$current, $previous, $lastYear]);

        return ['current' => $current, 'previous' => $previous, 'last_year' => $lastYear, 'mom' => $this->deltas($current, $previous), 'yoy' => $this->deltas($current, $lastYear)];
    }

    protected function margins(array $amounts): array
    {
        return array_map(fn (string $profit) => $this->percent($amounts[$profit], $amounts['pendapatan']), self::MARGINS);
    }

    /** Amounts: {delta, percent of |previous|}; margins: {delta} in percentage points. Null when not computable. */
    protected function deltas(array $current, array $previous): array
    {
        $result = [];
        foreach ($current as $key => $value) {
            $delta = $value === null || $previous[$key] === null ? null : Money::sub($value, $previous[$key]);
            $result[$key] = isset(self::MARGINS[$key])
                ? ['delta' => $delta]
                : ['delta' => $delta, 'percent' => $delta === null ? null : $this->percent($delta, ltrim($previous[$key], '-'))];
        }

        return $result;
    }

    /** $part / $whole x 100, 2 decimals half away from zero; null when $whole is zero. */
    protected function percent(string $part, string $whole): ?string
    {
        if (Money::isZero($whole)) {
            return null;
        }

        return Money::round(bcdiv(bcmul($part, '100', 8), $whole, 8));
    }

    /** Previous period: the same number of whole calendar months before, else the same number of days before. */
    protected function previousPeriod(Carbon $start, Carbon $end): array
    {
        if ($start->day === 1 && $end->isLastOfMonth()) {
            $months = ($end->year - $start->year) * 12 + $end->month - $start->month + 1;

            return [$start->copy()->subMonthsNoOverflow($months), $start->copy()->subDay()];
        }
        $days = (int) $start->diffInDays($end) + 1;

        return [$start->copy()->subDays($days), $start->copy()->subDay()];
    }

    /** Same period one year earlier (a month-end end date stays a month end: 29 Feb -> 28 Feb). */
    protected function lastYear(Carbon $start, Carbon $end): array
    {
        $lastEnd = $end->copy()->subYearNoOverflow();

        return [$start->copy()->subYearNoOverflow(), $end->isLastOfMonth() ? $lastEnd->endOfMonth()->startOfDay() : $lastEnd];
    }

    protected function cacheKey(string $name, array $args, array $options): ?string
    {
        if (! (int) config('accounting.consolidation.cache_ttl') || ($options['cache'] ?? true) === false) {
            return null;
        }

        return 'consolidated:'.$name.':'.sha1(json_encode([$args, config('accounting.default_language')]) ?: '');
    }

    protected function columns(array $keys): array
    {
        return array_combine($keys, array_map(fn (string $key) => $this->label('columns.'.$key), $keys));
    }

    protected function label(string $key, array $replace = []): string
    {
        return (string) __('accounting::consolidation.'.$key, $replace, (string) config('accounting.default_language', 'id'));
    }
}
