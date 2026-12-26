<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        $prefix = config('accounting.table_prefix', 'acc_');
        $table = $prefix.'fiscal_year_closings';

        // Guarded so a rerun after a partial failure (MySQL DDL is not transactional) completes.
        if (! Schema::hasTable($table)) {
            Schema::create($table, function (Blueprint $blueprint) {
                $blueprint->uuid('id')->primary();
                // Unique: a fiscal year can only be closed once at a time.
                $blueprint->integer('fiscal_year')->unique();
                $blueprint->uuid('journal_entry_id')->nullable();
                $blueprint->datetime('closed_at');
                $blueprint->string('closed_by', 36)->nullable();
                $blueprint->timestamps();
            });
        }

        if (! $this->hasForeignKey($table, ['journal_entry_id'])) {
            Schema::table($table, function (Blueprint $blueprint) use ($prefix) {
                $blueprint->foreign('journal_entry_id')->references('id')->on($prefix.'journal_entries')->restrictOnDelete();
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists(config('accounting.table_prefix', 'acc_').'fiscal_year_closings');
    }

    // Schema::hasForeignKey() is missing on older Laravel 12; match by name or columns (SQLite has no names).
    private function hasForeignKey(string $table, string|array $key): bool
    {
        foreach (Schema::getForeignKeys($table) as $fk) {
            if (is_string($key) ? strcasecmp((string) ($fk['name'] ?? ''), $key) === 0 : $fk['columns'] === $key) {
                return true;
            }
        }

        return false;
    }
};
