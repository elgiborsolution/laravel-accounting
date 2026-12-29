<?php

use ESolution\LaravelAccounting\Support\AccountingConnectionResolver;
use ESolution\LaravelAccounting\Traits\HandlesMasterConnection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tax (5.0 G3, gaps T1/T2/T6): date-effective tax code master (acc_tax_codes, master connection) and tax lines
 * linked to journal lines (acc_journal_tax_lines, transaction connection). Compliance reference §3, §4.
 *
 * G1 rebase (tenancy.mode = column): add tenant_id to BOTH tables, make the acc_tax_codes unique key
 * (tenant_id, code, effective_from) and include both tables in the tenant_id global scope.
 * Rerun-safe: each table is only created when missing.
 */
return new class extends Migration
{
    use HandlesMasterConnection;

    public function up()
    {
        $prefix = config('accounting.table_prefix', 'acc_');

        if (! $this->tableExists($prefix.'tax_codes')) {
            $this->schema()->create($prefix.'tax_codes', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('code', 40);
                $table->string('tax_type', 20);                  // ppn | ppnbm | pph21 | pph22 | pph23 | pph4_2 | pph15 | pph26 | pph25 | pph_badan
                $table->string('scheme', 40)->nullable();        // PPN scheme or PPh calculation method
                $table->string('name');
                $table->decimal('rate', 9, 4)->nullable();       // percent; null = supplied per transaction
                $table->unsignedSmallInteger('dpp_numerator')->nullable();   // DPP Nilai Lain fraction (11/12)
                $table->unsignedSmallInteger('dpp_denominator')->nullable();
                $table->decimal('base_percent', 7, 4)->default(100);        // e.g. 50 for PPh 21 bukan pegawai
                $table->decimal('no_npwp_multiplier', 6, 4)->default(1);    // 2 = PPh 23 x2, 1.2 = PPh 21 +20%
                $table->string('coretax_object_code', 12)->nullable();      // NN-NNN-NN
                $table->string('kode_transaksi', 2)->nullable();            // faktur kode 01..10
                $table->string('document_type', 20)->nullable();
                $table->boolean('ppn_creditable')->nullable();
                $table->boolean('is_final')->default(false);
                $table->string('gl_role', 100)->nullable();                 // payable/output role (we collect or withhold)
                $table->string('gl_role_input', 100)->nullable();           // input/prepaid role (withheld from us, PPN Masukan)
                $table->json('params')->nullable();                         // brackets, PTKP, facility parameters
                $table->date('effective_from');
                $table->date('effective_to')->nullable();
                $table->boolean('is_active')->default(true);
                $table->string('source')->nullable();                       // regulation
                $table->timestamps();

                $table->unique(['code', 'effective_from']);
                $table->index(['tax_type', 'effective_from']);
            });
        }

        if (! Schema::hasTable($prefix.'journal_tax_lines')) {
            $crossFk = app(AccountingConnectionResolver::class)->shouldCreateCrossConnectionForeignKeys();

            Schema::create($prefix.'journal_tax_lines', function (Blueprint $table) use ($prefix, $crossFk) {
                $table->uuid('id')->primary();
                $table->uuid('journal_entry_id');
                $table->uuid('journal_entry_detail_id')->nullable();
                $table->uuid('tax_code_id')->nullable();
                $table->string('tax_code', 40);
                $table->string('tax_type', 20);
                $table->string('direction', 10);                 // output: we collect/withhold; input: PPN Masukan / withheld from us
                $table->decimal('dpp', 18, 2);
                $table->decimal('dpp_nilai_lain', 18, 2)->nullable();
                $table->decimal('rate', 9, 4)->nullable();
                $table->decimal('amount', 18, 2);
                $table->boolean('ppn_creditable')->nullable();
                $table->string('counterparty_name')->nullable();
                $table->string('counterparty_id_type', 12)->nullable(); // TIN | National ID | Passport | Other ID
                $table->char('counterparty_npwp', 16)->nullable();
                $table->char('counterparty_nik', 16)->nullable();
                $table->char('counterparty_nitku', 22)->nullable();
                $table->char('counterparty_country', 3)->nullable();
                $table->string('document_type', 20)->nullable();
                $table->string('document_number', 40)->nullable();  // stored as issued by DJP/Coretax, never generated
                $table->date('document_date')->nullable();
                $table->string('reference_document_number', 40)->nullable(); // nota retur -> original faktur
                $table->char('masa', 7);                             // YYYY-MM
                $table->char('credit_masa', 7)->nullable();
                $table->string('facility_code', 20)->nullable();
                $table->string('kode_transaksi', 2)->nullable();
                $table->string('coretax_object_code', 12)->nullable();
                // Set on the negated copy written by a journal reversal (pembatalan of the original line).
                $table->uuid('cancels_tax_line_id')->nullable();
                $table->timestamps();

                $table->index(['masa', 'tax_type']);
                $table->index('credit_masa');
                $table->index('journal_entry_id');
                $table->index('document_number');

                $table->foreign('journal_entry_id')->references('id')->on($prefix.'journal_entries')->cascadeOnDelete();
                $table->foreign('journal_entry_detail_id')->references('id')->on($prefix.'journal_entry_details')->cascadeOnDelete();
                if ($crossFk) {
                    $table->foreign('tax_code_id')->references('id')->on($prefix.'tax_codes')->restrictOnDelete();
                }
            });
        }
    }

    public function down()
    {
        $prefix = config('accounting.table_prefix', 'acc_');

        Schema::dropIfExists($prefix.'journal_tax_lines');
        $this->schema()->dropIfExists($prefix.'tax_codes');
    }
};
