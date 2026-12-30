<?php

namespace ESolution\LaravelAccounting\Support\FixedAssets;

use ESolution\LaravelAccounting\Support\Money;
use Illuminate\Support\Carbon;

/**
 * Monthly depreciation schedule in bcmath, money scale (docs/fixed-assets.md):
 *
 * - straight_line: (cost - residual) in equal monthly parts over the life; cumulative rounding (month m books
 *   round(base x m / life) - round(base x (m-1) / life)), so the parts always add up to the base exactly.
 * - declining_balance: per fiscal year, book value at the start of the year x annual rate x months in that year / 12
 *   (the acquisition year is prorated by months), spread evenly over the year's months; never below the residual;
 *   the book value left at the end of the life is depreciated at once in the last month ("sisa nilai buku disusutkan
 *   sekaligus", PMK 72/2023 Ps. 2(2)). Default annual rate = 2 x 12 / life months (the PMK declining rates).
 */
final class DepreciationCalculator
{
    private const SCALE = 10;

    /**
     * @param  string  $method  straight_line | declining_balance | none
     * @param  string|null  $annualRate  declining-balance rate in percent per year (null = 2 x straight-line)
     * @param  int  $fiscalYearStartMonth  1-12: year boundary for the declining balance
     * @return array<string, string> 'YYYY-MM' => amount, from the first depreciation month, zero months included
     */
    public static function schedule(string $cost, string $residual, string $method, int $lifeMonths, Carbon $start, ?string $annualRate = null, int $fiscalYearStartMonth = 1): array
    {
        $base = Money::sub($cost, $residual);
        if ($method === 'none' || $lifeMonths <= 0 || Money::cmp($base, '0') <= 0) {
            return [];
        }

        $first = $start->copy()->startOfMonth();
        $periods = [];
        for ($m = 0; $m < $lifeMonths; $m++) {
            $periods[] = $first->copy()->addMonthsNoOverflow($m)->format('Y-m');
        }

        $amounts = $method === 'declining_balance'
            ? self::declining($cost, $residual, $lifeMonths, $first, $annualRate ?? bcdiv('2400', (string) $lifeMonths, self::SCALE), $fiscalYearStartMonth)
            : self::spread($base, $lifeMonths);

        return array_combine($periods, $amounts);
    }

    /** @return list<string> $total in $months equal parts (cumulative rounding) */
    private static function spread(string $total, int $months): array
    {
        $parts = [];
        $previous = '0';
        for ($m = 1; $m <= $months; $m++) {
            $cumulative = Money::round(bcdiv(bcmul($total, (string) $m, self::SCALE), (string) $months, self::SCALE));
            $parts[] = Money::sub($cumulative, $previous);
            $previous = $cumulative;
        }

        return $parts;
    }

    /** @return list<string> */
    private static function declining(string $cost, string $residual, int $lifeMonths, Carbon $first, string $annualRate, int $fyStart): array
    {
        // Months of the life grouped by fiscal year, in order.
        $segments = [];
        for ($m = 0; $m < $lifeMonths; $m++) {
            $month = $first->copy()->addMonthsNoOverflow($m);
            $year = intdiv($month->year * 12 + $month->month - $fyStart, 12);
            $segments[$year] = ($segments[$year] ?? 0) + 1;
        }

        $book = $cost;
        $amounts = [];
        foreach ($segments as $months) {
            $left = Money::sub($book, $residual);
            $year = Money::round(bcdiv(bcmul(bcmul($book, $annualRate, self::SCALE), (string) $months, self::SCALE), '1200', self::SCALE));
            $year = Money::cmp($year, $left) > 0 ? $left : $year;
            array_push($amounts, ...self::spread($year, $months));
            $book = Money::sub($book, $year);
        }

        $last = count($amounts) - 1;
        $amounts[$last] = Money::add($amounts[$last], Money::sub($book, $residual));

        return $amounts;
    }
}
