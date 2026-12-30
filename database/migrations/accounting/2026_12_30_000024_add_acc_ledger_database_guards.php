<?php

use ESolution\LaravelAccounting\Support\LedgerDatabaseGuards;
use Illuminate\Database\Migrations\Migration;

/**
 * MySQL / PostgreSQL: CHECK on line amounts and triggers refusing UPDATE/DELETE of posted journals and their
 * lines (accounting.integrity.database_guards). SQLite keeps the model guards only. Idempotent.
 */
return new class extends Migration
{
    public function up()
    {
        if (config('accounting.integrity.database_guards', true)) {
            app(LedgerDatabaseGuards::class)->install();
        }
    }

    public function down()
    {
        app(LedgerDatabaseGuards::class)->uninstall();
    }
};
