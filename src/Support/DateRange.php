<?php

namespace ESolution\LaravelAccounting\Support;

use Illuminate\Support\Carbon;

final class DateRange
{
    /**
     * Inclusive day range on a date column as `>= from AND < to + 1 day`: sargable, and correct on SQLite,
     * where Eloquent stores `date` casts as "Y-m-d H:i:s" (BETWEEN 'Y-m-d' would drop the last day).
     *
     * @param  \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder  $query
     */
    public static function apply($query, string $column, $from, $to)
    {
        return $query->where($column, '>=', Carbon::parse($from)->toDateString())
            ->where($column, '<', Carbon::parse($to)->addDay()->toDateString());
    }
}
