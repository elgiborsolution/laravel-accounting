<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fixed assets (5.1 G5a, docs/fixed-assets.md): asset categories, the asset register and one row per posted
 * depreciation (asset x period, unique: the idempotency key of the monthly run). Transaction connection, like the
 * journals they post to. Column tenancy: tenant_id on every table, unique keys per tenant. Rerun-safe.
 */
return new class extends Migration
{
    public function up()
    {
        $prefix = config('accounting.table_prefix', 'acc_');

        if (! Schema::hasTable($prefix.'fixed_asset_categories')) {
            Schema::create($prefix.'fixed_asset_categories', function (Blueprint $table) use ($prefix) {
                $table->uuid('id')->primary();
                $table->string('tenant_id', 64)->default('');
                $table->string('code', 30);
                $table->string('name');
                $table->string('method', 20)->default('straight_line');      // straight_line | declining_balance | none
                $table->unsignedSmallInteger('useful_life_months')->nullable();
                $table->decimal('declining_rate', 7, 4)->nullable();          // annual %, null = 2 x straight-line
                $table->string('fiscal_group', 30);                           // FiscalGroup (PMK 72/2023)
                $table->string('fiscal_method', 20)->default('straight_line');
                // null = the account role (aset_tetap / akumulasi_penyusutan / beban_penyusutan, amortisation roles for intangibles)
                $table->uuid('asset_account_id')->nullable();
                $table->uuid('accumulated_account_id')->nullable();
                $table->uuid('expense_account_id')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->unique(['tenant_id', 'code'], $prefix.'fixed_asset_categories_tenant_code_unique');
            });
        }

        if (! Schema::hasTable($prefix.'fixed_assets')) {
            Schema::create($prefix.'fixed_assets', function (Blueprint $table) use ($prefix) {
                $table->uuid('id')->primary();
                $table->string('tenant_id', 64)->default('');
                $table->uuid('category_id');
                $table->string('code', 50);
                $table->string('name');
                $table->text('description')->nullable();
                $table->string('entity_id', 64)->nullable();
                $table->string('branch_id', 64)->nullable();
                $table->date('acquisition_date');
                $table->decimal('cost', 18, 2);
                $table->decimal('residual_value', 18, 2)->default(0);
                $table->string('method', 20);
                $table->unsignedSmallInteger('useful_life_months')->nullable();
                $table->decimal('declining_rate', 7, 4)->nullable();
                $table->string('fiscal_group', 30);
                $table->string('fiscal_method', 20);
                $table->unsignedSmallInteger('fiscal_useful_life_months')->nullable(); // longer actual life (PMK 72/2023 Ps. 6(2), 9(4))
                $table->char('opening_period', 7)->nullable();                         // YYYY-MM: depreciation up to here is in the opening balance
                $table->string('status', 20)->default('active');                       // active | disposed
                $table->date('disposed_at')->nullable();
                $table->string('disposal_type', 20)->nullable();                       // sale | write_off
                $table->decimal('disposal_proceeds', 18, 2)->nullable();
                $table->uuid('disposal_journal_id')->nullable();
                // Accounts fixed at the first posting: later postings and the disposal use them, not the category's current ones.
                $table->uuid('asset_account_id')->nullable();
                $table->uuid('accumulated_account_id')->nullable();
                $table->timestamps();

                $table->unique(['tenant_id', 'code'], $prefix.'fixed_assets_tenant_code_unique');
                $table->index(['tenant_id', 'status', 'acquisition_date'], $prefix.'fixed_assets_tenant_status_index');
                $table->foreign('category_id')->references('id')->on($prefix.'fixed_asset_categories')->restrictOnDelete();
            });
        }

        if (! Schema::hasTable($prefix.'fixed_asset_depreciations')) {
            Schema::create($prefix.'fixed_asset_depreciations', function (Blueprint $table) use ($prefix) {
                $table->uuid('id')->primary();
                $table->string('tenant_id', 64)->default('');
                $table->uuid('fixed_asset_id');
                $table->char('period', 7);                    // YYYY-MM
                $table->decimal('amount', 18, 2);
                $table->uuid('expense_account_id');
                $table->uuid('accumulated_account_id');            // credited by this posting; debited back at disposal
                $table->uuid('journal_entry_id');
                $table->timestamps();

                $table->unique(['tenant_id', 'fixed_asset_id', 'period'], $prefix.'fixed_asset_depreciations_asset_period_unique');
                $table->index('journal_entry_id');
                $table->foreign('fixed_asset_id')->references('id')->on($prefix.'fixed_assets')->restrictOnDelete();
                $table->foreign('journal_entry_id')->references('id')->on($prefix.'journal_entries')->restrictOnDelete();
            });
        }
    }

    public function down()
    {
        $prefix = config('accounting.table_prefix', 'acc_');

        Schema::dropIfExists($prefix.'fixed_asset_depreciations');
        Schema::dropIfExists($prefix.'fixed_assets');
        Schema::dropIfExists($prefix.'fixed_asset_categories');
    }
};
