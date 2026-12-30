<?php

namespace ESolution\LaravelAccounting\Support;

use Closure;
use Illuminate\Cache\TaggableStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Tagged caching that degrades to "no caching" on stores without tag support
 * (file, database). Without tags the entries could not be invalidated on write,
 * so serving them would return stale ledger data.
 */
final class AccountingCache
{
    public static function supportsTags(): bool
    {
        return Cache::getStore() instanceof TaggableStore;
    }

    public static function remember(array $tags, string $key, Closure $callback, mixed $ttl = null): mixed
    {
        if (! self::supportsTags()) {
            return $callback();
        }

        $cache = Cache::tags(array_values(array_filter($tags)));

        return $ttl === null ? $cache->rememberForever($key, $callback) : $cache->remember($key, $ttl, $callback);
    }

    /**
     * Flush after the surrounding database transaction commits (immediately when none is open): a reader between
     * an early flush and the commit would re-cache pre-commit data. Discarded when the transaction rolls back.
     */
    public static function flush(array $tags): void
    {
        if (! self::supportsTags()) {
            return;
        }

        $tags = array_values(array_filter($tags));
        DB::afterCommit(fn () => Cache::tags($tags)->flush());
    }
}
