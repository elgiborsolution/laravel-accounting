<?php

use ESolution\LaravelAccounting\Support\AccountingConnectionResolver;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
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

        Schema::table($prefix.'journal_entries', function (Blueprint $blueprint) {
            $blueprint->string('posted_by', 36)->nullable()->change();
        });

        Schema::table($prefix.'fiscal_periods', function (Blueprint $blueprint) {
            $blueprint->string('closed_by', 36)->nullable()->change();
        });

        Schema::table($prefix.'monthly_balances', function (Blueprint $blueprint) {
            $blueprint->string('closed_by', 36)->nullable()->change();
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
