<?php

namespace ESolution\LaravelAccounting\Support;

use InvalidArgumentException;

/**
 * Decimal-string money math on bcmath. Never use float for ledger amounts.
 */
final class Money
{
    public static function scale(): int
    {
        return max(0, (int) config('accounting.money.scale', 2));
    }

    /**
     * Normalize an int/float/numeric-string to a decimal string rounded half-up to the scale.
     *
     * @throws InvalidArgumentException when the value is not numeric
     */
    public static function of(mixed $value): string
    {
        if (is_int($value)) {
            $value = (string) $value;
        } elseif (is_float($value)) {
            if (! is_finite($value)) {
                throw new InvalidArgumentException('Amount must be a finite number.');
            }
            $value = sprintf('%.10F', $value);
        } elseif (is_string($value)) {
            $value = trim($value);
        } else {
            throw new InvalidArgumentException('Amount must be numeric.');
        }

        if (! preg_match('/^[+-]?(\d+(\.\d*)?|\.\d+)$/', $value)) {
            throw new InvalidArgumentException('Amount must be numeric.');
        }

        return self::round($value);
    }

    public static function round(string $value): string
    {
        $scale = self::scale();
        $half = '0.'.str_repeat('0', $scale).'5';

        // bcadd truncates to $scale, so adding half a unit rounds half away from zero.
        return self::clean(bcadd($value, str_starts_with(ltrim($value), '-') ? '-'.$half : $half, $scale));
    }

    public static function add(string $a, string $b): string
    {
        return self::clean(bcadd($a, $b, self::scale()));
    }

    public static function sub(string $a, string $b): string
    {
        return self::clean(bcsub($a, $b, self::scale()));
    }

    public static function cmp(string $a, string $b): int
    {
        return bccomp($a, $b, self::scale());
    }

    public static function isZero(string $a): bool
    {
        return self::cmp($a, '0') === 0;
    }

    /** Sum of a list of numeric values (nulls count as zero). */
    public static function sum(iterable $values): string
    {
        $total = self::of(0);
        foreach ($values as $value) {
            $total = self::add($total, self::of($value ?? 0));
        }

        return $total;
    }

    /** Balance after a debit/credit movement on an account of the given normal side. */
    public static function applyMovement(string $balance, string $debit, string $credit, bool $isDebitNormal): string
    {
        return $isDebitNormal
            ? self::sub(self::add($balance, $debit), $credit)
            : self::sub(self::add($balance, $credit), $debit);
    }

    /** JSON-friendly number for API output (value is already exact at the money scale). */
    public static function toFloat(string $value): float
    {
        return (float) $value;
    }

    private static function clean(string $value): string
    {
        // bcmath may return "-0.00"
        return preg_match('/^-0(\.0+)?$/', $value) ? ltrim($value, '-') : $value;
    }
}
