<?php

namespace ESolution\LaravelAccounting\Services;

use ESolution\LaravelAccounting\Enums\ExchangeRateSource;
use ESolution\LaravelAccounting\Exceptions\ExchangeRateNotFoundException;
use ESolution\LaravelAccounting\Models\ExchangeRate;
use ESolution\LaravelAccounting\Support\Dimensions;
use ESolution\LaravelAccounting\Support\Money;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Exchange-rate lookup (acc_exchange_rates). Every lookup names its source: accounting uses a BI rate
 * (accounting.fx.revaluation_source), tax lines use the kurs pajak (`kmk_pajak`, UU PPN Ps. 8A, UU PPh Ps. 6:
 * DPP and PPh in a foreign currency are converted at the KMK rate valid on the date of the tax event).
 * A missing date takes the nearest earlier rate of the same source, at most accounting.fx.max_rate_age_days old.
 */
class ExchangeRateService
{
    /** Nearest rate of $source on or before $date (within the max age), or null. */
    public function find(string $currency, string|Carbon $date, string|ExchangeRateSource $source): ?ExchangeRate
    {
        $currency = $this->currency($currency);
        $day = Carbon::parse($date)->startOfDay();
        $query = ExchangeRate::query()->where('currency_code', $currency)->where('source', $this->source($source)->value)
            ->where('rate_date', '<', $day->copy()->addDay()->toDateString())
            ->orderByDesc('rate_date');

        $maxAge = config('accounting.fx.max_rate_age_days', 7);
        if ($maxAge !== null) {
            $query->where('rate_date', '>=', $day->copy()->subDays(max(0, (int) $maxAge))->toDateString());
        }

        return $query->first();
    }

    /**
     * Base-currency units per 1 unit of $currency on $date (decimal string, 6 places); the base currency is 1.
     * Tax lines: rateFor($currency, $date, 'kmk_pajak').
     *
     * @throws ExchangeRateNotFoundException
     */
    public function rateFor(string $currency, string|Carbon $date, string|ExchangeRateSource $source): string
    {
        $currency = $this->currency($currency);
        $source = $this->source($source);
        if ($currency === Dimensions::baseCurrency()) {
            return '1.000000';
        }

        $rate = $this->find($currency, $date, $source)
            ?? throw new ExchangeRateNotFoundException([$currency], Carbon::parse($date)->toDateString(), $source->value);

        return bcadd((string) $rate->getRawOriginal('rate'), '0', 6);
    }

    /** $amountForeign x rate, rounded to money.scale (the same arithmetic as a journal line's amount_foreign x exchange_rate). */
    public function convert(string|int|float $amountForeign, string $currency, string|Carbon $date, string|ExchangeRateSource $source): string
    {
        return self::multiply(Money::of($amountForeign), $this->rateFor($currency, $date, $source));
    }

    /**
     * Tax base in whole rupiah: $amountForeign at the kurs pajak (KMK) of $date, rounded with accounting.tax.rounding.
     * Feed the result to Tax::ppn() / Tax::withholding() as the IDR price / gross.
     */
    public function taxBase(string|int|float $amountForeign, string $currency, string|Carbon $date): string
    {
        $rate = $this->rateFor($currency, $date, ExchangeRateSource::KMK_PAJAK);

        return app(TaxService::class)->round(bcmul(Money::of($amountForeign), $rate, Money::scale() + 6));
    }

    /** Line amount from a foreign amount and a rate: rate to 6 places (half up), product rounded to money.scale. */
    public static function multiply(string $amountForeign, string $rate): string
    {
        return Money::round(bcmul($amountForeign, self::normalizeRate($rate), Money::scale() + 6));
    }

    /** A positive rate as stored in exchange_rate decimal(18,6) (JournalService::lineAttributes() does the same). */
    public static function normalizeRate(string $rate): string
    {
        return bcadd(trim($rate), '0.0000005', 6);
    }

    protected function currency(string $currency): string
    {
        $currency = strtoupper(trim($currency));
        if (! preg_match('/^[A-Z]{3}$/', $currency)) {
            throw ValidationException::withMessages(['currency_code' => [Trans::get('messages.currency_invalid')]]);
        }

        return $currency;
    }

    protected function source(string|ExchangeRateSource $source): ExchangeRateSource
    {
        return $source instanceof ExchangeRateSource ? $source : (ExchangeRateSource::tryFrom($source)
            ?? throw ValidationException::withMessages(['source' => [Trans::get('fx.errors.source_invalid', ['sources' => implode(', ', array_column(ExchangeRateSource::cases(), 'value'))])]]));
    }
}
