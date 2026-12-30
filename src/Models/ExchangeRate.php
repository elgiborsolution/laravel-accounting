<?php

namespace ESolution\LaravelAccounting\Models;

use ESolution\LaravelAccounting\Models\Concerns\Audited;
use Illuminate\Support\Carbon;

/**
 * Exchange rate (acc_exchange_rates, master connection): `rate` units of the base currency per 1 unit of
 * `currency_code` on `rate_date`, tagged with its source (Enums\ExchangeRateSource). Look up with
 * Services\ExchangeRateService::rateFor() (nearest prior date of the same source).
 *
 * @property string $id
 * @property string $currency_code
 * @property Carbon $rate_date
 * @property string $rate
 * @property string $source
 * @property string|null $reference
 */
class ExchangeRate extends MasterDataModel
{
    use Audited;

    protected string $baseTable = 'exchange_rates';

    protected $fillable = ['currency_code', 'rate_date', 'rate', 'source', 'reference'];

    protected $casts = [
        'rate_date' => 'date:Y-m-d',
        'rate' => 'decimal:6',
    ];
}
