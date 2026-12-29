<?php

use ESolution\LaravelAccounting\Support\AccountingConnectionResolver;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Append-only audit trail. Created on the transaction connection and, when master data lives on a shared
 * master connection, there too (each audited row logs on its own connection).
 */
return new class extends Migration
{
    public function up()
    {
        $table = config('accounting.table_prefix', 'acc_').'audit_logs';
        $master = app(AccountingConnectionResolver::class)->resolveMasterDataConnection();

        foreach (array_unique([null, $master]) as $connection) {
            $schema = Schema::connection($connection);
            if ($schema->hasTable($table)) {
                continue;
            }

            $schema->create($table, function (Blueprint $blueprint) use ($table) {
                $blueprint->id();
                $blueprint->string('tenant_id', 64)->default('');
                $blueprint->string('auditable_type', 191);
                $blueprint->string('auditable_id', 64);
                $blueprint->string('event', 20);
                $blueprint->string('user_id', 36)->nullable();
                $blueprint->json('before')->nullable();
                $blueprint->json('after')->nullable();
                $blueprint->timestamp('created_at')->nullable();

                $blueprint->index(['tenant_id', 'auditable_type', 'auditable_id'], $table.'_subject_index');
                $blueprint->index(['tenant_id', 'created_at'], $table.'_created_index');
            });
        }
    }

    public function down()
    {
        // Retention: audit history is never dropped by a rollback.
    }
};
