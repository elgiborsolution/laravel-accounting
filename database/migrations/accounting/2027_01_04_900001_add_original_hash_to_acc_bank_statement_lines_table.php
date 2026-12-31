<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 5.4: acc_bank_statement_lines.original_hash: the import hash of a line corrected with updateLine(), kept so that
 * re-importing the original (uncorrected) row is still skipped as a duplicate. Skipped when the table is missing or
 * the column exists. Rerun-safe.
 */
return new class extends Migration
{
    public function up()
    {
        $prefix = config('accounting.table_prefix', 'acc_');
        $table = $prefix.'bank_statement_lines';
        if (! Schema::hasTable($table) || Schema::hasColumn($table, 'original_hash')) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($prefix) {
            $blueprint->char('original_hash', 64)->nullable()->after('line_hash');
            $blueprint->index(['tenant_id', 'account_id', 'original_hash'], $prefix.'bank_stmt_tenant_account_orig_hash_index');
        });
    }

    public function down()
    {
        $prefix = config('accounting.table_prefix', 'acc_');
        $table = $prefix.'bank_statement_lines';
        if (Schema::hasTable($table) && Schema::hasColumn($table, 'original_hash')) {
            Schema::table($table, function (Blueprint $blueprint) use ($prefix) {
                $blueprint->dropIndex($prefix.'bank_stmt_tenant_account_orig_hash_index');
                $blueprint->dropColumn('original_hash');
            });
        }
    }
};
