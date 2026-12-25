<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * source_id references the caller's document, which is often an integer id
 * (e.g. laravel-inventory sends "1"); a uuid column rejects that on Postgres.
 */
return new class extends Migration
{
    public function up()
    {
        Schema::table(config('accounting.table_prefix', 'acc_').'journal_entries', function (Blueprint $blueprint) {
            $blueprint->string('source_id', 64)->nullable()->change();
        });
    }

    public function down()
    {
        // No-op: narrowing back to uuid would fail for non-uuid source ids.
    }
};
