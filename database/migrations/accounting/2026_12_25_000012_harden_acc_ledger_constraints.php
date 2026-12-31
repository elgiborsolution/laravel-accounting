<?php

use ESolution\LaravelAccounting\Support\AccountingConnectionResolver;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * - Deleting an account must never delete ledger lines or balances: account FKs become RESTRICT.
 * - posted_by / closed_by hold the app's user key, which is usually an integer, not a uuid.
 */
return new class extends Migration
{
    public function up()
    {
        $prefix = config('accounting.table_prefix', 'acc_');
        $withForeignKeys = app(AccountingConnectionResolver::class)->shouldCreateCrossConnectionForeignKeys();

        foreach (['journal_entry_details', 'monthly_balances'] as $table) {
            if (! $withForeignKeys) {
                continue;
            }

            // Guarded so a rerun after a partial failure (MySQL DDL is not transactional) completes.
            if ($this->hasForeignKey($prefix.$table, ['account_id'])) {
                Schema::table($prefix.$table, function (Blueprint $blueprint) {
                    $blueprint->dropForeign(['account_id']);
                });
            }

            Schema::table($prefix.$table, function (Blueprint $blueprint) use ($prefix) {
                $blueprint->foreign('account_id')
                    ->references('id')
                    ->on($prefix.'accounts')
                    ->restrictOnDelete();
            });
        }

        // The ->change() calls below are idempotent and safe to repeat.
        foreach (['journal_entries' => 'posted_by', 'fiscal_periods' => 'closed_by', 'monthly_balances' => 'closed_by'] as $table => $column) {
            $this->narrowUserKey($prefix.$table, $column);
        }
    }

    /**
     * Narrow a user-key column to string(36) only when every value fits: legacy/fork installs that stored user
     * NAMES there would fail (pgsql, strict mysql) or silently truncate (non-strict mysql). Those keep the wide
     * column and get a warning; rerunning after cleaning the values narrows it.
     */
    private function narrowUserKey(string $table, string $column): void
    {
        $connection = Schema::getConnection();
        $length = match ($connection->getDriverName()) {
            'pgsql' => "length({$column}::text)",
            'mysql', 'mariadb' => "char_length({$column})",
            'sqlsrv' => "len({$column})",
            default => "length({$column})",
        };

        // A uuid column only holds 36-char values; anything else is checked (not under --pretend: no data to read).
        if (! $connection->pretending() && Schema::getColumnType($table, $column) !== 'uuid'
            && $connection->table($table)->whereNotNull($column)->whereRaw("{$length} > 36")->exists()) {
            $message = "laravel-accounting: kept {$table}.{$column} wide: it holds values longer than 36 characters "
                .'(legacy user names?). New rows store the user key. To narrow it to string(36): shorten or map the old '
                .'values, delete the 2026_12_25_000012_harden_acc_ledger_constraints row from the migrations table '
                .'(per tenant under tenants:migrate), then migrate again. See UPGRADE.md (5.2.2).';
            Log::warning($message);
            if (app()->runningInConsole() && ! app()->runningUnitTests() && defined('STDERR')) {
                fwrite(STDERR, "WARN  {$message}\n");
            }

            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($column) {
            $blueprint->string($column, 36)->nullable()->change();
        });
    }

    public function down()
    {
        // Intentionally irreversible for the user-key columns: converting integer
        // user ids back to uuid would fail. Restore the cascading FKs only.
        $prefix = config('accounting.table_prefix', 'acc_');

        if (! app(AccountingConnectionResolver::class)->shouldCreateCrossConnectionForeignKeys()) {
            return;
        }

        foreach (['journal_entry_details', 'monthly_balances'] as $table) {
            Schema::table($prefix.$table, function (Blueprint $blueprint) {
                $blueprint->dropForeign(['account_id']);
            });

            Schema::table($prefix.$table, function (Blueprint $blueprint) use ($prefix) {
                $blueprint->foreign('account_id')
                    ->references('id')
                    ->on($prefix.'accounts')
                    ->cascadeOnDelete();
            });
        }
    }

    // Schema::hasForeignKey() is missing on older Laravel 12; match by name or columns (SQLite has no names).
    private function hasForeignKey(string $table, string|array $key): bool
    {
        foreach (Schema::getForeignKeys($table) as $fk) {
            if (is_string($key) ? strcasecmp((string) ($fk['name'] ?? ''), $key) === 0 : $fk['columns'] === $key) {
                return true;
            }
        }

        return false;
    }
};
