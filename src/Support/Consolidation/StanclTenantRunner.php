<?php

namespace ESolution\LaravelAccounting\Support\Consolidation;

use Closure;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\LaravelAccounting\Contracts\TenantRunner;
use ESolution\LaravelAccounting\Exceptions\AccountingConfigurationException;
use ESolution\LaravelAccounting\Exceptions\TenantRequiredException;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** Connection tenancy: tenants of config('tenancy.tenant_model'), initialized through stancl/tenancy's tenancy(). */
class StanclTenantRunner implements TenantRunner
{
    public function keys(): array
    {
        $model = $this->model();
        $key = (new $model)->getKeyName();

        return $model::query()->orderBy($key)->pluck($key)->map(fn ($id) => (string) $id)->values()->all();
    }

    public function run(string $key, Closure $callback): mixed
    {
        $model = $this->model();
        $tenant = $model::query()->find($key) ?? throw new TenantRequiredException(Trans::get('consolidation.tenant_not_found', ['tenant' => $key]));
        $tenancy = function_exists('tenancy') ? tenancy() : throw new AccountingConfigurationException(Trans::get('consolidation.runner_unavailable'));
        $previous = $tenancy->initialized ? $tenancy->tenant : null;
        $connection = DB::getDefaultConnection();

        try {
            $tenancy->initialize($tenant);

            // runAs: TenantResolver::current() answers this tenant (no request/user cross-check inside the loop).
            return app(TenantResolver::class)->runAs($key, $callback);
        } finally {
            try {
                $previous ? $tenancy->initialize($previous) : $tenancy->end();
            } finally {
                DB::setDefaultConnection($connection);
            }
        }
    }

    /** @return class-string<Model> */
    protected function model(): string
    {
        $model = config('tenancy.tenant_model');
        if (! function_exists('tenancy') || ! is_string($model) || ! is_subclass_of($model, Model::class)) {
            throw new AccountingConfigurationException(Trans::get('consolidation.runner_unavailable'));
        }

        return $model;
    }
}
