<?php

use ESolution\LaravelAccounting\Models\ClosingRun;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 5.2 orchestrated month close (docs/closing-runs.md): runs and their per-tenant items live on the central
 * connection (accounting.closing_runs.connection, else tenancy.database.central_connection, else the default):
 * one shared database in column tenancy, the central database in connection tenancy. Skipped while a
 * stancl/tenancy tenant is initialized (tenants:migrate), so tenant databases never get these tables.
 */
return new class extends Migration
{
    /** Columns the package reads and writes; an existing table missing any of them is an incompatible leftover. */
    private const REQUIRED_COLUMNS = [
        'closing_runs' => ['id', 'period', 'scope', 'cutoff_date', 'status', 'active_key', 'tenant_count', 'requested_by', 'started_at', 'finished_at', 'created_at', 'updated_at'],
        'closing_run_items' => ['id', 'closing_run_id', 'tenant_key', 'status', 'attempts', 'last_error', 'started_at', 'finished_at', 'created_at', 'updated_at'],
    ];

    public function up()
    {
        if ($this->inTenantRun()) {
            return;
        }

        $prefix = config('accounting.table_prefix', 'acc_');
        $schema = Schema::connection(ClosingRun::connectionName());

        // A same-named table from an older fork is never reused or dropped silently: the operator decides.
        foreach (self::REQUIRED_COLUMNS as $name => $columns) {
            $missing = $schema->hasTable($prefix.$name) ? array_values(array_diff($columns, $schema->getColumnListing($prefix.$name))) : [];
            if ($missing !== []) {
                throw new \RuntimeException("Table {$prefix}{$name} already exists on connection [".ClosingRun::connectionName().'] '
                    .'but is not the laravel-accounting closing-runs table (missing columns: '.implode(', ', $missing).'). '
                    .'It is probably left over from an older fork: rename or drop it (back it up first), then rerun the migration. '
                    .'See UPGRADE.md (5.2.2).');
            }
        }

        if (! $schema->hasTable($prefix.'closing_runs')) {
            $schema->create($prefix.'closing_runs', function (Blueprint $table) use ($prefix) {
                $table->uuid('id')->primary();
                $table->string('period', 7);
                $table->string('scope', 20)->default('month');
                $table->date('cutoff_date');
                $table->string('status', 20);
                // = period while pending/running, else null: one active run per period (unique; NULLs never collide).
                $table->string('active_key', 32)->nullable()->unique($prefix.'closing_runs_active_unique');
                $table->unsignedInteger('tenant_count')->default(0);
                $table->string('requested_by', 36)->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();

                $table->index(['period', 'created_at'], $prefix.'closing_runs_period_index');
            });
        }

        if (! $schema->hasTable($prefix.'closing_run_items')) {
            $schema->create($prefix.'closing_run_items', function (Blueprint $table) use ($prefix) {
                $table->uuid('id')->primary();
                $table->uuid('closing_run_id');
                $table->string('tenant_key', 64);
                $table->string('status', 20);
                $table->unsignedInteger('attempts')->default(0);
                $table->text('last_error')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();

                $table->unique(['closing_run_id', 'tenant_key'], $prefix.'closing_run_items_tenant_unique');
                $table->index('status', $prefix.'closing_run_items_status_index');
                $table->foreign('closing_run_id', $prefix.'closing_run_items_run_fk')->references('id')->on($prefix.'closing_runs')->cascadeOnDelete();
            });
        }
    }

    public function down()
    {
        if ($this->inTenantRun()) {
            return;
        }

        $prefix = config('accounting.table_prefix', 'acc_');
        $schema = Schema::connection(ClosingRun::connectionName());
        $schema->dropIfExists($prefix.'closing_run_items');
        $schema->dropIfExists($prefix.'closing_runs');
    }

    private function inTenantRun(): bool
    {
        return function_exists('tenancy') && tenancy()->initialized;
    }
};
