<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Soft close: month closed for regular postings, adjusting entries still allowed (is_closed = hard close). */
return new class extends Migration
{
    public function up()
    {
        $table = config('accounting.table_prefix', 'acc_').'fiscal_periods';

        foreach (['soft_closed_at' => fn (Blueprint $b) => $b->datetime('soft_closed_at')->nullable(),
            'soft_closed_by' => fn (Blueprint $b) => $b->string('soft_closed_by', 36)->nullable()] as $column => $define) {
            if (! Schema::hasColumn($table, $column)) {
                Schema::table($table, fn (Blueprint $blueprint) => $define($blueprint));
            }
        }
    }

    public function down()
    {
        Schema::table(config('accounting.table_prefix', 'acc_').'fiscal_periods', function (Blueprint $blueprint) {
            $blueprint->dropColumn(['soft_closed_at', 'soft_closed_by']);
        });
    }
};
