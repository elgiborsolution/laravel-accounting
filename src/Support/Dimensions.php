<?php

namespace ESolution\LaravelAccounting\Support;

/**
 * Journal analysis dimensions (accounting.dimensions) and the subset tracked in acc_daily_balances.
 */
final class Dimensions
{
    /** dimension => [column, level (header|line)] */
    public const COLUMNS = [
        'entity' => ['entity_id', 'header'],
        'branch' => ['branch_id', 'header'],
        'project' => ['project_id', 'line'],
        'cost_center' => ['cost_center_id', 'line'],
    ];

    public static function enabled(string $dimension): bool
    {
        return (bool) config("accounting.dimensions.{$dimension}", true);
    }

    /** Dimensions split out in acc_daily_balances, in COLUMNS order. */
    public static function tracked(): array
    {
        $configured = (array) config('accounting.daily_balances.dimensions', ['entity', 'branch']);

        return array_values(array_filter(array_keys(self::COLUMNS), fn ($d) => in_array($d, $configured, true)));
    }

    /**
     * Report filters from input: dimension column => value, only enabled dimensions with a value.
     *
     * @return array<string, string>
     */
    public static function filters(array $input): array
    {
        $filters = [];
        foreach (self::COLUMNS as $dimension => [$column]) {
            $value = $input[$column] ?? null;
            if (self::enabled($dimension) && is_scalar($value) && trim((string) $value) !== '') {
                $filters[$column] = trim((string) $value);
            }
        }

        return $filters;
    }

    /** Keep only known dimension columns (identifiers come from this allow-list, never from input). */
    public static function onlyKnown(array $filters): array
    {
        $columns = array_column(self::COLUMNS, 0);

        return array_filter($filters, fn ($value, $column) => in_array($column, $columns, true) && $value !== null && $value !== '', ARRAY_FILTER_USE_BOTH);
    }

    /** Column level: header (journal_entries) or line (journal_entry_details). */
    public static function level(string $column): string
    {
        foreach (self::COLUMNS as [$name, $level]) {
            if ($name === $column) {
                return $level;
            }
        }

        return 'line';
    }

    /** Can acc_daily_balances answer a query with these filters? */
    public static function dailyCanAnswer(array $filters): bool
    {
        $trackedColumns = array_map(fn ($d) => self::COLUMNS[$d][0], self::tracked());

        return array_diff(array_keys($filters), $trackedColumns) === [];
    }

    public static function baseCurrency(): string
    {
        return strtoupper((string) config('accounting.currency.base', 'IDR'));
    }
}
