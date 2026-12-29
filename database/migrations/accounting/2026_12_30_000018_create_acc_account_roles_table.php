<?php

use ESolution\LaravelAccounting\Traits\HandlesMasterConnection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * Account roles ("Pemetaan Akun", gap I3): role key -> account, with optional overrides per entity, branch,
 * counterparty or product (scope_type/scope_id; '' = the default mapping). Service mapping lines may name a role.
 *
 * shortcut: no tenant_id column; when G1's column tenancy (tenancy.mode = column) lands, the G1 rebase must add
 * tenant_id to this table and to the unique key (role_key, scope_type, scope_id) like the other master tables.
 */
return new class extends Migration
{
    use HandlesMasterConnection;

    public function up()
    {
        $prefix = config('accounting.table_prefix', 'acc_');
        $table = $prefix.'account_roles';

        if (! $this->tableExists($table)) {
            $this->schema()->create($table, function (Blueprint $blueprint) use ($prefix) {
                $blueprint->uuid('id')->primary();
                $blueprint->string('role_key', 100);
                // '' instead of NULL so the unique key also guards the default mapping on every driver.
                $blueprint->string('scope_type', 20)->default('');
                $blueprint->string('scope_id', 64)->default('');
                $blueprint->uuid('account_id')->nullable();
                $blueprint->timestamps();

                $blueprint->unique(['role_key', 'scope_type', 'scope_id']);
                $blueprint->index('account_id');
                $blueprint->foreign('account_id')->references('id')->on($prefix.'accounts')->restrictOnDelete();
            });
        }

        $mappings = $prefix.'service_accounts';
        if ($this->tableExists($mappings) && ! $this->columnExists($mappings, 'role_key')) {
            $this->schema()->table($mappings, function (Blueprint $blueprint) {
                $blueprint->string('role_key', 100)->nullable();
            });
        }
    }

    public function down()
    {
        $prefix = config('accounting.table_prefix', 'acc_');

        if ($this->tableExists($prefix.'service_accounts') && $this->columnExists($prefix.'service_accounts', 'role_key')) {
            $this->schema()->table($prefix.'service_accounts', function (Blueprint $blueprint) {
                $blueprint->dropColumn('role_key');
            });
        }

        $this->schema()->dropIfExists($prefix.'account_roles');
    }
};
