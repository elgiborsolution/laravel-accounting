<?php

use ESolution\LaravelAccounting\Traits\HandlesMasterConnection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * 5.0 column tenancy (accounting.tenancy.mode = column): tenant_id on every table, '' in connection mode,
 * and every unique key becomes (tenant_id, ...). The same schema serves both modes, so switching mode needs
 * no migration. Non-destructive and rerun-safe (MySQL DDL is not transactional).
 */
return new class extends Migration
{
    use HandlesMasterConnection;

    public function up()
    {
        $prefix = config('accounting.table_prefix', 'acc_');
        $master = $this->schema();
        $transaction = Schema::connection(null);

        // table => [schema, [old unique columns => new unique columns], extra index]
        $tables = [
            'account_categories' => [$master, [['category_code']]],
            'accounts' => [$master, [['code']]],
            'services' => [$master, [['service_code']]],
            'service_accounts' => [$master, [['mapping_key']]],
            'report_mappings' => [$master, [], true],
            'account_roles' => [$master, [['role_key', 'scope_type', 'scope_id']]],
            'journal_entries' => [$transaction, [['journal_no'], ['idempotency_key']]],
            'journal_entry_details' => [$transaction, [], true],
            'fiscal_periods' => [$transaction, [['year', 'month']]],
            'monthly_balances' => [$transaction, [['fiscal_year', 'fiscal_month', 'account_id']]],
            'fiscal_year_closings' => [$transaction, [['fiscal_year']]],
        ];

        foreach ($tables as $base => $spec) {
            [$schema, $uniques] = $spec;
            $table = $prefix.$base;

            if (! $schema->hasTable($table)) {
                continue;
            }

            if (! $schema->hasColumn($table, 'tenant_id')) {
                $schema->table($table, function (Blueprint $blueprint) {
                    $blueprint->string('tenant_id', 64)->default('');
                });
            }

            foreach ($uniques as $columns) {
                $this->scopeUnique($schema, $table, $columns);
            }

            if (($spec[2] ?? false) && ! $this->hasIndex($schema, $table, ['tenant_id'])) {
                $schema->table($table, fn (Blueprint $blueprint) => $blueprint->index('tenant_id', $table.'_tenant_index'));
            }
        }

        if ($transaction->hasTable($prefix.'journal_entries') && ! $this->hasIndex($transaction, $prefix.'journal_entries', ['tenant_id', 'trx_date'])) {
            $transaction->table($prefix.'journal_entries', fn (Blueprint $blueprint) => $blueprint->index(['tenant_id', 'trx_date'], $prefix.'journal_entries_tenant_date_index'));
        }
    }

    public function down()
    {
        // Intentionally irreversible: per-tenant duplicates may exist once column mode is used.
    }

    /** Replace unique($columns) with unique(tenant_id, ...$columns). */
    private function scopeUnique(Builder $schema, string $table, array $columns): void
    {
        $scoped = array_merge(['tenant_id'], $columns);

        foreach ($schema->getIndexes($table) as $index) {
            if ($index['unique'] && ! $index['primary'] && $index['columns'] === $columns) {
                $schema->table($table, fn (Blueprint $blueprint) => $blueprint->dropUnique($index['name']));
            }
        }

        if (! $this->hasIndex($schema, $table, $scoped, true)) {
            // Explicit name: the generated one exceeds MySQL's 64 characters for long column lists.
            $schema->table($table, fn (Blueprint $blueprint) => $blueprint->unique($scoped, $table.'_tenant_'.$columns[0].'_unique'));
        }
    }

    private function hasIndex(Builder $schema, string $table, array $columns, bool $unique = false): bool
    {
        return collect($schema->getIndexes($table))
            ->contains(fn ($index) => $index['columns'] === $columns && (! $unique || $index['unique']));
    }
};
