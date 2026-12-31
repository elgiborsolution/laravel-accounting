<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 5.3: index acc_bank_match_lines.journal_entry_detail_id (reconciliation reads look lines up by journal detail; the
 * (tenant_id, journal_entry_detail_id) unique key does not serve that without tenant_id). Skipped when the table is
 * missing or any index already starts with the column (e.g. one an app created itself). Rerun-safe.
 */
return new class extends Migration
{
    public function up()
    {
        $table = config('accounting.table_prefix', 'acc_').'bank_match_lines';
        if (! Schema::hasTable($table)) {
            return;
        }
        foreach (Schema::getIndexes($table) as $index) {
            if (($index['columns'][0] ?? null) === 'journal_entry_detail_id') {
                return;
            }
        }

        Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index('journal_entry_detail_id', $table.'_detail_index'));
    }

    public function down()
    {
        $table = config('accounting.table_prefix', 'acc_').'bank_match_lines';
        if (Schema::hasTable($table) && Schema::hasIndex($table, $table.'_detail_index')) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($table.'_detail_index'));
        }
    }
};
