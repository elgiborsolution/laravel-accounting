<?php

use ESolution\LaravelAccounting\Services\DailyBalanceService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Daily posted totals per account x date x tracked dimensions (accounting.daily_balances.dimensions), filled
 * from existing posted journals on creation (every tenant in column mode). Untracked dimensions are ''.
 */
return new class extends Migration
{
    public function up()
    {
        $table = config('accounting.table_prefix', 'acc_').'daily_balances';

        if (Schema::hasTable($table)) {
            return;
        }

        Schema::create($table, function (Blueprint $blueprint) use ($table) {
            $blueprint->id();
            $blueprint->string('tenant_id', 64)->default('');
            $blueprint->string('account_id', 36);
            $blueprint->date('balance_date');
            $blueprint->string('entity_id', 64)->default('');
            $blueprint->string('branch_id', 64)->default('');
            $blueprint->string('project_id', 64)->default('');
            $blueprint->string('cost_center_id', 64)->default('');
            // Year-end closing journals: excluded from P&L and cash-flow movement.
            $blueprint->boolean('is_closing')->default(false);
            $blueprint->decimal('debit', 20, 2)->default(0);
            $blueprint->decimal('credit', 20, 2)->default(0);
            $blueprint->unsignedInteger('line_count')->default(0);
            $blueprint->timestamp('updated_at')->nullable();

            $blueprint->unique(
                ['tenant_id', 'account_id', 'balance_date', 'entity_id', 'branch_id', 'project_id', 'cost_center_id', 'is_closing'],
                $table.'_key_unique'
            );
            $blueprint->index(['tenant_id', 'balance_date'], $table.'_date_index');
        });

        app(DailyBalanceService::class)->rebuild(null, null, allTenants: true);
    }

    public function down()
    {
        Schema::dropIfExists(config('accounting.table_prefix', 'acc_').'daily_balances');
    }
};
