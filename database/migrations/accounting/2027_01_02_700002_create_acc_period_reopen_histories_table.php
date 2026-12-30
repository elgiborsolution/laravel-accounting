<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 5.2: who reopened which month, when and why (ClosingService::reopenMonth()). Append-only, per tenant. */
return new class extends Migration
{
    public function up()
    {
        $table = config('accounting.table_prefix', 'acc_').'period_reopen_histories';
        if (Schema::hasTable($table)) {
            return;
        }

        Schema::create($table, function (Blueprint $blueprint) use ($table) {
            $blueprint->uuid('id')->primary();
            $blueprint->string('tenant_id', 64)->default('');
            $blueprint->unsignedSmallInteger('year');
            $blueprint->unsignedTinyInteger('month');
            $blueprint->string('previous_status', 20);
            $blueprint->timestamp('closed_at')->nullable();
            $blueprint->string('closed_by', 64)->nullable();
            $blueprint->timestamp('reopened_at');
            $blueprint->string('reopened_by', 64)->nullable();
            $blueprint->text('reason')->nullable();
            $blueprint->timestamps();

            $blueprint->index(['tenant_id', 'year', 'month'], $table.'_period_index');
        });
    }

    public function down()
    {
        // Retention: reopen history is never dropped by a rollback.
    }
};
