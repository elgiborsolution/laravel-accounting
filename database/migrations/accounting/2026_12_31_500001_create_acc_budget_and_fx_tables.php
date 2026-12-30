<?php

use ESolution\LaravelAccounting\Traits\HandlesMasterConnection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 5.1 G5c (gap inventory C1-C3, S3): budgets (Anggaran) and foreign exchange.
 *
 * - acc_exchange_rates (master connection, like acc_tax_codes): source-tagged daily rates, 1 unit of currency_code
 *   in the base currency; unique per (tenant_id, currency_code, source, rate_date).
 * - acc_accounts.is_monetary: PSAK 221 monetary item flag for the FX revaluation; null = derived from the account's
 *   cash_flow_tag (docs/fx.md).
 * - acc_budgets / acc_budget_lines (transaction connection): budget header per fiscal year (+ entity/branch, version,
 *   status; versions count per year x entity x branch x name) and monthly lines per account x optional project / cost centre.
 *
 * Every table carries tenant_id ('' in connection mode). Rerun-safe: only creates what is missing.
 */
return new class extends Migration
{
    use HandlesMasterConnection;

    public function up()
    {
        $prefix = config('accounting.table_prefix', 'acc_');

        if (! $this->tableExists($prefix.'exchange_rates')) {
            $this->schema()->create($prefix.'exchange_rates', function (Blueprint $table) use ($prefix) {
                $table->uuid('id')->primary();
                $table->string('tenant_id', 64)->default('');
                $table->char('currency_code', 3);
                $table->date('rate_date');
                $table->decimal('rate', 18, 6);               // base currency per 1 unit of currency_code
                $table->string('source', 30);                 // ExchangeRateSource
                $table->string('reference')->nullable();      // e.g. KMK number
                $table->timestamps();

                $table->unique(['tenant_id', 'currency_code', 'source', 'rate_date'], $prefix.'exchange_rates_tenant_unique');
            });
        }

        $accounts = $prefix.'accounts';
        if ($this->tableExists($accounts) && ! $this->columnExists($accounts, 'is_monetary')) {
            $this->schema()->table($accounts, function (Blueprint $table) {
                $table->boolean('is_monetary')->nullable();
            });
        }

        if (! Schema::hasTable($prefix.'budgets')) {
            Schema::create($prefix.'budgets', function (Blueprint $table) use ($prefix) {
                $table->uuid('id')->primary();
                $table->string('tenant_id', 64)->default('');
                $table->unsignedSmallInteger('fiscal_year');
                $table->string('name');
                $table->unsignedInteger('version')->default(1);
                // '' = none (not NULL) so the unique key also holds for budgets without entity / branch.
                $table->string('entity_id', 64)->default('');
                $table->string('branch_id', 64)->default('');
                $table->string('status', 20)->default('draft');   // draft | approved | locked
                $table->string('notes', 1000)->nullable();
                $table->string('approved_by', 64)->nullable();
                $table->timestamp('approved_at')->nullable();
                $table->timestamp('locked_at')->nullable();
                $table->timestamps();

                $table->unique(['tenant_id', 'fiscal_year', 'entity_id', 'branch_id', 'name', 'version'], $prefix.'budgets_tenant_unique');
            });
        }

        if (! Schema::hasTable($prefix.'budget_lines')) {
            Schema::create($prefix.'budget_lines', function (Blueprint $table) use ($prefix) {
                $table->uuid('id')->primary();
                $table->string('tenant_id', 64)->default('');
                $table->uuid('budget_id');
                $table->uuid('account_id');
                $table->unsignedTinyInteger('period');            // 1..12 = month of the fiscal year
                $table->string('project_id', 64)->nullable();
                $table->string('cost_center_id', 64)->nullable();
                $table->decimal('amount', 18, 2);                 // in the account's normal-balance direction
                $table->timestamps();

                $table->index(['budget_id', 'account_id'], $prefix.'budget_lines_budget_account_index');
                $table->foreign('budget_id')->references('id')->on($prefix.'budgets')->cascadeOnDelete();
            });
        }
    }

    public function down()
    {
        $prefix = config('accounting.table_prefix', 'acc_');

        Schema::dropIfExists($prefix.'budget_lines');
        Schema::dropIfExists($prefix.'budgets');
        if ($this->tableExists($prefix.'accounts') && $this->columnExists($prefix.'accounts', 'is_monetary')) {
            $this->schema()->table($prefix.'accounts', fn (Blueprint $table) => $table->dropColumn('is_monetary'));
        }
        $this->schema()->dropIfExists($prefix.'exchange_rates');
    }
};
