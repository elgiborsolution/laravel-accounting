<?php

namespace ESolution\LaravelAccounting\Support;

use InvalidArgumentException;

/**
 * User key the package stores in posted_by / created_by / closed_by / audit user_id: the key set by
 * Accounting::actingAs() for the duration of its callback (queued and system jobs have no authenticated user),
 * else auth()->id().
 */
final class ActingUser
{
    /** Narrowest user-key column (acc_journal_entries.posted_by, acc_audit_logs.user_id). */
    public const MAX_LENGTH = 36;

    private static ?string $key = null;

    public static function key(): ?string
    {
        if (self::$key !== null) {
            return self::$key;
        }
        $id = auth()->id();

        return $id === null ? null : (string) $id;
    }

    /** Only the Accounting::actingAs() key (null outside it): for APIs whose explicit $userId defaulted to null before 5.3. */
    public static function override(): ?string
    {
        return self::$key;
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $callback
     * @return T
     */
    public static function run(string|int $key, \Closure $callback): mixed
    {
        $key = trim((string) $key);
        if ($key === '' || mb_strlen($key) > self::MAX_LENGTH) {
            throw new InvalidArgumentException('Accounting::actingAs() needs a user key of 1 to '.self::MAX_LENGTH.' characters.');
        }

        $previous = self::$key;
        self::$key = $key;
        try {
            return $callback();
        } finally {
            self::$key = $previous; // nested calls and long-running workers (queue, Octane) restore the outer key
        }
    }
}
