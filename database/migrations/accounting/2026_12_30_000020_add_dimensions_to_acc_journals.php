<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 5.0 dimensions: header entity_id (legal entity / PT) and branch_id; line project_id, cost_center_id,
 * counterparty_type/id, currency_code, exchange_rate and foreign amounts. All nullable or defaulted
 * (existing lines become base currency at rate 1). Also idempotency_hash: sha256 of the payload stored with
 * the idempotency key (a reused key with another payload is refused). Rerun-safe.
 */
return new class extends Migration
{
    public function up()
    {
        $prefix = config('accounting.table_prefix', 'acc_');
        $headers = $prefix.'journal_entries';
        $lines = $prefix.'journal_entry_details';
        $base = strtoupper((string) config('accounting.currency.base', 'IDR'));

        $headerColumns = [
            'entity_id' => fn (Blueprint $b) => $b->string('entity_id', 64)->nullable(),
            'branch_id' => fn (Blueprint $b) => $b->string('branch_id', 64)->nullable(),
            'idempotency_hash' => fn (Blueprint $b) => $b->char('idempotency_hash', 64)->nullable(),
        ];
        $lineColumns = [
            'project_id' => fn (Blueprint $b) => $b->string('project_id', 64)->nullable(),
            'cost_center_id' => fn (Blueprint $b) => $b->string('cost_center_id', 64)->nullable(),
            'counterparty_type' => fn (Blueprint $b) => $b->string('counterparty_type', 50)->nullable(),
            'counterparty_id' => fn (Blueprint $b) => $b->string('counterparty_id', 64)->nullable(),
            'currency_code' => fn (Blueprint $b) => $b->char('currency_code', 3)->default($base),
            'exchange_rate' => fn (Blueprint $b) => $b->decimal('exchange_rate', 18, 6)->default(1),
            'debit_foreign' => fn (Blueprint $b) => $b->decimal('debit_foreign', 18, 2)->nullable(),
            'credit_foreign' => fn (Blueprint $b) => $b->decimal('credit_foreign', 18, 2)->nullable(),
        ];

        foreach ([$headers => $headerColumns, $lines => $lineColumns] as $table => $columns) {
            foreach ($columns as $column => $define) {
                if (! Schema::hasColumn($table, $column)) {
                    Schema::table($table, fn (Blueprint $blueprint) => $define($blueprint));
                }
            }
        }

        // Explicit names: generated ones can exceed MySQL's 64 characters.
        $indexes = [
            $headers => ['entity' => ['entity_id', 'trx_date'], 'branch' => ['branch_id', 'trx_date']],
            $lines => ['project' => ['project_id'], 'cost_center' => ['cost_center_id'], 'counterparty' => ['counterparty_type', 'counterparty_id']],
        ];
        foreach ($indexes as $table => $list) {
            $existing = collect(Schema::getIndexes($table))->pluck('columns');
            foreach ($list as $name => $columns) {
                if (! $existing->contains($columns)) {
                    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($columns, $table.'_'.$name.'_index'));
                }
            }
        }
    }

    public function down()
    {
        $prefix = config('accounting.table_prefix', 'acc_');

        Schema::table($prefix.'journal_entries', function (Blueprint $blueprint) use ($prefix) {
            $blueprint->dropIndex($prefix.'journal_entries_entity_index');
            $blueprint->dropIndex($prefix.'journal_entries_branch_index');
            $blueprint->dropColumn(['entity_id', 'branch_id', 'idempotency_hash']);
        });
        Schema::table($prefix.'journal_entry_details', function (Blueprint $blueprint) use ($prefix) {
            $blueprint->dropIndex($prefix.'journal_entry_details_project_index');
            $blueprint->dropIndex($prefix.'journal_entry_details_cost_center_index');
            $blueprint->dropIndex($prefix.'journal_entry_details_counterparty_index');
            $blueprint->dropColumn(['project_id', 'cost_center_id', 'counterparty_type', 'counterparty_id', 'currency_code', 'exchange_rate', 'debit_foreign', 'credit_foreign']);
        });
    }
};
