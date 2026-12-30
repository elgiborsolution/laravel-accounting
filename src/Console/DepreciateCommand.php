<?php

namespace ESolution\LaravelAccounting\Console;

use ESolution\LaravelAccounting\Console\Concerns\RunsForTenant;
use ESolution\LaravelAccounting\Exceptions\AccountingException;
use ESolution\LaravelAccounting\Services\FixedAssetService;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class DepreciateCommand extends Command
{
    use RunsForTenant;

    protected $signature = 'accounting:depreciate {--period= : Period YYYY-MM (default: last month)} {--entity= : Only assets of this entity_id} {--branch= : Only assets of this branch_id} {--dry-run : Compute and show, post nothing} {--tenant= : Tenant id to run in (stancl/tenancy or column tenancy)}';

    protected $description = 'Post the monthly depreciation and amortisation of fixed assets (idempotent per asset and period).';

    public function handle(FixedAssetService $assets): int
    {
        $period = (string) ($this->option('period') ?: now()->subMonthNoOverflow()->format('Y-m'));

        return $this->forTenant($this->option('tenant'), function () use ($assets, $period) {
            try {
                $result = $assets->depreciate($period, [
                    'entity_id' => $this->option('entity'),
                    'branch_id' => $this->option('branch'),
                    'dry_run' => (bool) $this->option('dry-run'),
                ]);
            } catch (AccountingException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            } catch (ValidationException $e) {
                $this->error(collect($e->errors())->flatten()->implode(' '));

                return self::FAILURE;
            }

            if ($result['rows'] === []) {
                $this->info(Trans::get('fixed_assets.command.nothing', ['period' => $period]));

                return self::SUCCESS;
            }
            $this->table(
                array_values((array) trans('accounting::fixed_assets.command.columns', [], Trans::locale())),
                array_map(fn (array $r) => [$r['code'], $r['name'], Trans::get('fixed_assets.command.kinds.'.$r['kind']), $r['amount']], $result['rows'])
            );
            $this->info($result['dry_run'] ? Trans::get('fixed_assets.command.dry_run') : Trans::get('fixed_assets.command.posted', ['count' => count($result['journals']), 'total' => $result['total']]));

            return self::SUCCESS;
        });
    }
}
