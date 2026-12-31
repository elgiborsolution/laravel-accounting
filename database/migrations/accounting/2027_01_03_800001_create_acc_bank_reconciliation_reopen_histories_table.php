<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 5.3: who reopened which bank reconciliation, when, why, and the report it had frozen. Append-only, per tenant. */
return new class extends Migration
{
    public function up()
    {
        $table = config('accounting.table_prefix', 'acc_').'bank_reconciliation_reopen_histories';
        if (Schema::hasTable($table)) {
            return;
        }

        Schema::create($table, function (Blueprint $blueprint) use ($table) {
            $blueprint->uuid('id')->primary();
            $blueprint->string('tenant_id', 64)->default('');
            $blueprint->uuid('reconciliation_id');
            $blueprint->uuid('account_id');
            $blueprint->date('period_start');
            $blueprint->date('period_end');
            $blueprint->timestamp('closed_at')->nullable();
            $blueprint->string('closed_by', 64)->nullable();
            $blueprint->timestamp('reopened_at');
            $blueprint->string('reopened_by', 64)->nullable();
            $blueprint->text('reason');
            $blueprint->json('report_snapshot')->nullable();
            $blueprint->timestamps();

            $blueprint->index(['tenant_id', 'reconciliation_id'], $table.'_session_index');
        });
    }

    public function down()
    {
        // Retention: reopen history is never dropped by a rollback.
    }
};
