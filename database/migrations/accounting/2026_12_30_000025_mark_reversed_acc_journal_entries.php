<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 4.x left reversed journals at status "posted". Mark every journal that has a reversal as "reversed"
 * (the one status change the ledger guards allow on a posted journal). Balances are unaffected: both
 * statuses are in the ledger. Rerun-safe.
 */
return new class extends Migration
{
    public function up()
    {
        $table = config('accounting.table_prefix', 'acc_').'journal_entries';

        DB::table($table)->whereNotNull('reversal_of_id')->orderBy('id')->select('reversal_of_id')
            ->chunk(500, function ($rows) use ($table) {
                DB::table($table)->where('status', 'posted')->whereIn('id', $rows->pluck('reversal_of_id')->all())
                    ->update(['status' => 'reversed']);
            });
    }

    public function down()
    {
        // Irreversible on purpose: posted journals cannot be changed back.
    }
};
