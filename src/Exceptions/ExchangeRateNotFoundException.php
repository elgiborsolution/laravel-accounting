<?php

namespace ESolution\LaravelAccounting\Exceptions;

use ESolution\LaravelAccounting\Support\Trans;

/** No rate of the requested source on or (within accounting.fx.max_rate_age_days) before the date. */
class ExchangeRateNotFoundException extends AccountingException
{
    public const STATUS = 422;

    public const ERROR_CODE = 'EXCHANGE_RATE_NOT_FOUND';

    /** @param  list<string>  $currencies */
    public function __construct(public array $currencies, public string $date, public string $source)
    {
        parent::__construct(Trans::get('fx.errors.rate_missing', ['currencies' => implode(', ', $currencies), 'date' => $date, 'source' => $source]));
    }

    public function responseData(): array
    {
        return ['currencies' => $this->currencies, 'date' => $this->date, 'source' => $this->source];
    }
}
