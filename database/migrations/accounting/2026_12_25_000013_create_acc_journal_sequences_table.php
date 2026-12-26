<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        $prefix = config('accounting.table_prefix', 'acc_');

        if (Schema::hasTable($prefix.'journal_sequences')) {
            return;
        }

        Schema::create($prefix.'journal_sequences', function (Blueprint $blueprint) {
            // e.g. "JV/2026/12/{SEQ}": one counter per number-format period
            $blueprint->string('key', 150)->primary();
            $blueprint->unsignedBigInteger('last_value')->default(0);
            $blueprint->timestamps();
        });
    }

    public function down()
    {
        Schema::dropIfExists(config('accounting.table_prefix', 'acc_').'journal_sequences');
    }
};
