<?php

namespace ESolution\LaravelAccounting\Database\Seeders\Concerns;

trait LoadsLocalizedSeederData
{
    protected function localizedSeederLanguage(): string
    {
        $language = strtolower((string) config('accounting.default_language', 'id'));

        return in_array($language, ['id', 'en'], true) ? $language : 'id';
    }

    protected function loadLocalizedSeederData(string $filename): array
    {
        $language = $this->localizedSeederLanguage();
        $basePath = dirname(__DIR__).'/data';

        $localizedFile = $basePath.'/'.$language.'/'.$filename;
        if (is_file($localizedFile)) {
            return require $localizedFile;
        }

        $fallbackFile = $basePath.'/id/'.$filename;
        if (is_file($fallbackFile)) {
            return require $fallbackFile;
        }

        return [];
    }

    /**
     * Insert the row when missing; existing rows (app customisations) are left alone unless
     * accounting.seeding.sync is on (`php artisan accounting:seed --sync`).
     *
     * @param  class-string<\Illuminate\Database\Eloquent\Model>  $model
     */
    protected function seedRow(string $model, array $keys, array $values): \Illuminate\Database\Eloquent\Model
    {
        return config('accounting.seeding.sync', false)
            ? $model::updateOrCreate($keys, $values)
            : $model::firstOrCreate($keys, $values);
    }
}
