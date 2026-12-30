<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Subledger (5.1 G5b, gap S1/S4): AR/AP open items + allocations, bank reconciliation sessions, statement lines and
 * matches. All on the transaction connection, all with tenant_id ('' in connection mode) and per-tenant unique keys.
 * Posted journal lines stay untouched: open items and bank matches reference them by id.
 * Rerun-safe: each table is only created when missing.
 */
return new class extends Migration
{
    public function up()
    {
        $prefix = config('accounting.table_prefix', 'acc_');

        // One row per posted line on a subledger account (piutang_usaha / utang_usaha / accounting.subledger.roles).
        if (! Schema::hasTable($prefix.'open_items')) {
            Schema::create($prefix.'open_items', function (Blueprint $table) use ($prefix) {
                $table->uuid('id')->primary();
                $table->string('tenant_id', 64)->default('');
                $table->uuid('journal_entry_id');
                $table->uuid('journal_entry_detail_id');
                $table->uuid('account_id');
                $table->string('role_key', 100);
                $table->string('kind', 12);                          // receivable | payable
                $table->string('counterparty_type', 100)->nullable();
                $table->string('counterparty_id', 64)->nullable();
                $table->string('entity_id', 64)->nullable();
                $table->string('branch_id', 64)->nullable();
                $table->date('trx_date');
                $table->date('due_date');
                $table->string('document_ref', 100)->nullable();
                $table->char('side', 1);                             // D | K (side of the journal line)
                $table->decimal('amount', 18, 2);                    // line amount, positive
                $table->decimal('open_amount', 18, 2);               // amount minus active allocations
                $table->char('currency_code', 3)->nullable();        // line currency (FX settlement / revaluation)
                $table->decimal('amount_foreign', 18, 2)->nullable(); // line amount in that currency
                $table->timestamps();

                $table->unique(['tenant_id', 'journal_entry_detail_id'], $prefix.'open_items_tenant_detail_unique');
                $table->index(['tenant_id', 'account_id', 'counterparty_id'], $prefix.'open_items_tenant_account_cp_index');
                $table->index(['tenant_id', 'kind', 'trx_date'], $prefix.'open_items_tenant_kind_date_index');
                $table->index(['tenant_id', 'document_ref'], $prefix.'open_items_tenant_ref_index');
                $table->index('journal_entry_id');
            });
        }

        // Settlement: a debit item against a credit item of the same account and counterparty (partial, many-to-many).
        if (! Schema::hasTable($prefix.'open_item_allocations')) {
            Schema::create($prefix.'open_item_allocations', function (Blueprint $table) use ($prefix) {
                $table->uuid('id')->primary();
                $table->string('tenant_id', 64)->default('');
                $table->uuid('debit_item_id');
                $table->uuid('credit_item_id');
                $table->decimal('amount', 18, 2);
                $table->date('effective_date');                     // later trx_date of the two items
                $table->string('method', 20);                       // reference | manual | reversal | backfill
                $table->date('released_on')->nullable();            // a reversal (or manual release) undid it from this date
                $table->string('created_by', 64)->nullable();
                $table->string('released_by', 64)->nullable();
                $table->timestamps();

                $table->index(['tenant_id', 'debit_item_id'], $prefix.'oi_alloc_tenant_debit_index');
                $table->index(['tenant_id', 'credit_item_id'], $prefix.'oi_alloc_tenant_credit_index');
            });
        }

        // Rekonsiliasi bank: one session per bank/cash account x statement period.
        if (! Schema::hasTable($prefix.'bank_reconciliations')) {
            Schema::create($prefix.'bank_reconciliations', function (Blueprint $table) use ($prefix) {
                $table->uuid('id')->primary();
                $table->string('tenant_id', 64)->default('');
                $table->uuid('account_id');
                $table->date('period_start');
                $table->date('period_end');
                $table->decimal('statement_opening_balance', 18, 2)->nullable();
                $table->decimal('statement_closing_balance', 18, 2);
                $table->string('status', 10)->default('open');      // open | closed
                $table->string('notes', 500)->nullable();
                $table->json('report_snapshot')->nullable();        // Laporan Rekonsiliasi Bank frozen at close
                $table->string('created_by', 64)->nullable();
                $table->timestamp('closed_at')->nullable();
                $table->string('closed_by', 64)->nullable();
                $table->timestamps();

                $table->unique(['tenant_id', 'account_id', 'period_start'], $prefix.'bank_recon_tenant_account_start_unique');
            });
        }

        if (! Schema::hasTable($prefix.'bank_statement_lines')) {
            Schema::create($prefix.'bank_statement_lines', function (Blueprint $table) use ($prefix) {
                $table->uuid('id')->primary();
                $table->string('tenant_id', 64)->default('');
                $table->uuid('reconciliation_id');
                $table->uuid('account_id');
                $table->date('line_date');
                $table->string('description', 500)->nullable();
                $table->string('reference', 100)->nullable();
                $table->decimal('amount', 18, 2);                    // signed: money in > 0, money out < 0
                $table->decimal('balance', 18, 2)->nullable();       // running balance printed by the bank
                $table->char('line_hash', 64);                       // dedupe key per account
                $table->uuid('match_id')->nullable();
                $table->uuid('journal_entry_id')->nullable();        // adjusting journal posted for this line
                $table->timestamps();

                $table->unique(['tenant_id', 'account_id', 'line_hash'], $prefix.'bank_stmt_tenant_account_hash_unique');
                $table->index(['tenant_id', 'reconciliation_id'], $prefix.'bank_stmt_tenant_recon_index');
                $table->foreign('reconciliation_id')->references('id')->on($prefix.'bank_reconciliations')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable($prefix.'bank_matches')) {
            Schema::create($prefix.'bank_matches', function (Blueprint $table) use ($prefix) {
                $table->uuid('id')->primary();
                $table->string('tenant_id', 64)->default('');
                $table->uuid('reconciliation_id');
                $table->uuid('account_id');
                $table->string('method', 12);                        // auto | manual | adjustment
                $table->decimal('amount', 18, 2);                    // signed total of either side
                $table->string('created_by', 64)->nullable();
                $table->timestamps();

                $table->index(['tenant_id', 'reconciliation_id'], $prefix.'bank_matches_tenant_recon_index');
                $table->foreign('reconciliation_id')->references('id')->on($prefix.'bank_reconciliations')->cascadeOnDelete();
            });
        }

        // Book side of a match: a posted bank/cash journal line is reconciled at most once.
        if (! Schema::hasTable($prefix.'bank_match_lines')) {
            Schema::create($prefix.'bank_match_lines', function (Blueprint $table) use ($prefix) {
                $table->uuid('id')->primary();
                $table->string('tenant_id', 64)->default('');
                $table->uuid('match_id');
                $table->uuid('reconciliation_id');
                $table->uuid('journal_entry_detail_id');
                $table->decimal('amount', 18, 2);                    // signed movement (debit - credit)
                $table->timestamps();

                $table->unique(['tenant_id', 'journal_entry_detail_id'], $prefix.'bank_match_lines_tenant_detail_unique');
                $table->index(['tenant_id', 'match_id'], $prefix.'bank_match_lines_tenant_match_index');
                $table->foreign('match_id')->references('id')->on($prefix.'bank_matches')->cascadeOnDelete();
            });
        }
    }

    public function down()
    {
        $prefix = config('accounting.table_prefix', 'acc_');

        foreach (['bank_match_lines', 'bank_matches', 'bank_statement_lines', 'bank_reconciliations', 'open_item_allocations', 'open_items'] as $table) {
            Schema::dropIfExists($prefix.$table);
        }
    }
};
