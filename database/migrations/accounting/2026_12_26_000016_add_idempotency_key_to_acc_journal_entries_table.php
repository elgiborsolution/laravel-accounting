<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional caller key for journalByMapping (e.g. a bank webhook transaction id): a retried call with the same
 * key returns the existing journal. Unique index: NULLs never collide on MySQL, PostgreSQL or SQLite.
 * Guarded so a rerun after a partial failure (MySQL DDL is not transactional) completes.
 */
return new class extends Migration
{
    public function up()
    {
        $table = config('accounting.table_prefix', 'acc_').'journal_entries';

        if (! Schema::hasColumn($table, 'idempotency_key')) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->string('idempotency_key', 191)->nullable();
            });
        }

        $hasUnique = collect(Schema::getIndexes($table))
            ->contains(fn ($index) => $index['unique'] && $index['columns'] === ['idempotency_key']);

        if (! $hasUnique) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->unique('idempotency_key');
            });
        }
    }

    public function down()
    {
        $table = config('accounting.table_prefix', 'acc_').'journal_entries';

        Schema::table($table, function (Blueprint $blueprint) {
            $blueprint->dropUnique(['idempotency_key']);
            $blueprint->dropColumn('idempotency_key');
        });
    }
};
