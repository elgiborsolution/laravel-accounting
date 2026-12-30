<?php

namespace ESolution\LaravelAccounting\Support;

/**
 * Package messages and labels from lang/{id,en}. Locale: accounting.locale (default id);
 * null follows the app locale when it is id or en, else id.
 */
final class Trans
{
    public static function locale(): string
    {
        $locale = config('accounting.locale', 'id');

        if (! is_string($locale) || $locale === '') {
            $locale = app()->getLocale();
        }

        return in_array($locale, ['id', 'en'], true) ? $locale : 'id';
    }

    public static function get(string $key, array $replace = []): string
    {
        $value = trans('accounting::'.$key, $replace, self::locale());

        return is_string($value) ? $value : $key;
    }

    /** Text stored in the ledger (journal descriptions): accounting.default_language at posting time. */
    public static function persisted(string $key, array $replace = []): string
    {
        $locale = config('accounting.default_language', 'id');
        $value = trans('accounting::'.$key, $replace, in_array($locale, ['id', 'en'], true) ? $locale : 'id');

        return is_string($value) ? $value : $key;
    }
}
