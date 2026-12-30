<?php

namespace ESolution\LaravelAccounting\Facades;

use ESolution\LaravelAccounting\Testing\AccountingFake;
use Illuminate\Support\Facades\Facade;

/**
 * @method static void assertJournalPosted(string|\ESolution\LaravelAccounting\Enums\AccountingServiceCode $service, ?callable $filter = null)
 * @method static void assertJournalNotPosted(string|\ESolution\LaravelAccounting\Enums\AccountingServiceCode $service, ?callable $filter = null)
 * @method static void assertNothingPosted()
 * @method static void assertBalanced()
 * @method static void assertTaxLine(array $expected, string|\ESolution\LaravelAccounting\Enums\AccountingServiceCode|null $service = null)
 *
 * @see \ESolution\LaravelAccounting\Services\AccountingService
 * @see AccountingFake
 */
class Accounting extends Facade
{
    /** Record journals in memory instead of the database (posting rules still apply). $template: industry/entity/tier. */
    public static function fake(array $template = []): AccountingFake
    {
        $fake = new AccountingFake($template);
        static::swap($fake);
        static::$app->instance(\ESolution\LaravelAccounting\Services\AccountingService::class, $fake);

        return $fake;
    }

    protected static function getFacadeAccessor(): string
    {
        return 'laravel-accounting';
    }
}
