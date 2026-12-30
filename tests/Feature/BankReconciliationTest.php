<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\LaravelAccounting\Database\Seeders\AccountingSeeder;
use ESolution\LaravelAccounting\Exceptions\SubledgerStateException;
use ESolution\LaravelAccounting\Facades\Accounting;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Models\JournalEntryDetail;
use ESolution\LaravelAccounting\Models\Subledger\BankReconciliation;
use ESolution\LaravelAccounting\Models\Subledger\BankStatementLine;
use ESolution\LaravelAccounting\Support\Subledger\BankStatementParser;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** 5.1 G5b: bank statement import, matching, adjusting journals, Laporan Rekonsiliasi Bank, close. */
class BankReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private function install(): void
    {
        (new AccountingSeeder)->withOptions(['industry' => 'dagang', 'entity' => 'pt', 'tier' => 'sak_ep', 'locale' => 'id'])->run();
    }

    private function role(string $role): string
    {
        return Accounting::roles()->resolveOrFail($role);
    }

    /** Bank movement against revenue (in, amount > 0) or operating expense (out, amount < 0). */
    private function book(string $date, string $amount, ?string $ref = null): JournalEntry
    {
        $in = ! str_starts_with($amount, '-');
        $abs = ltrim($amount, '-');

        return Accounting::journal()->journalManual(['trx_date' => $date, 'reference_no' => $ref, 'details' => [
            ['account_id' => $this->role('bank'), 'type' => $in ? 'D' : 'K', 'amount' => $abs],
            ['account_id' => $this->role($in ? 'pendapatan_penjualan' : 'beban_operasional'), 'type' => $in ? 'K' : 'D', 'amount' => $abs],
        ]]);
    }

    private function bankLine(JournalEntry $journal): string
    {
        return (string) JournalEntryDetail::query()->where('journal_entry_id', $journal->id)->where('account_id', $this->role('bank'))->value('id');
    }

    private function reconciliation(string $closing, string $start = '2026-01-01', string $end = '2026-01-31'): BankReconciliation
    {
        return Accounting::bankReconciliation()->create(['account_id' => $this->role('bank'), 'period_start' => $start, 'period_end' => $end, 'statement_closing_balance' => $closing]);
    }

    private function csv(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'stmt');
        file_put_contents($path, $content);

        return $path;
    }

    public function test_parser_handles_indonesian_decimals_markers_and_reports_bad_rows(): void
    {
        $this->assertSame(['1234567.89', 1], BankStatementParser::amount('Rp 1.234.567,89', 'comma'));
        $this->assertSame(['1234567.89', -1], BankStatementParser::amount('1,234,567.89 DB', 'dot'));
        $this->assertSame(['2500.00', -1], BankStatementParser::amount('(2.500)', 'comma'));
        $this->assertSame(['10.00', 1], BankStatementParser::amount('10,00 CR', 'comma'));
        $this->assertSame('2026-01-31', BankStatementParser::date('31/01/2026', 'd/m/Y'));

        $rows = BankStatementParser::parseFile($this->csv("Tanggal,Keterangan,Referensi,Debit,Kredit,Saldo\n05/01/2026,SETORAN TUNAI,INV-1,,\"1.500.000,00\",\"11.500.000,00\"\n06/01/2026,BIAYA ADM,,\"15.000,00\",,\"11.485.000,00\"\n"), 'default');
        $this->assertSame([
            2 => ['date' => '2026-01-05', 'description' => 'SETORAN TUNAI', 'reference' => 'INV-1', 'amount' => '1500000.00', 'balance' => '11500000.00'],
            3 => ['date' => '2026-01-06', 'description' => 'BIAYA ADM', 'reference' => null, 'amount' => '-15000.00', 'balance' => '11485000.00'],
        ], $rows);

        // Index-mapped signed profile with a preamble row.
        $signed = ['skip_rows' => 1, 'delimiter' => ';', 'columns' => ['date' => 0, 'description' => 1, 'amount' => 2], 'date_format' => 'Y-m-d', 'decimal' => 'comma', 'amount' => 'signed'];
        $this->assertSame('-1000.50', BankStatementParser::parseFile($this->csv("Mutasi Rekening\n2026-01-02;TRF;1.000,50 DB\n"), $signed)[2]['amount']);

        try {
            BankStatementParser::parseFile($this->csv("Tanggal,Keterangan,Referensi,Debit,Kredit,Saldo\n2026-01-05,X,,1,,\n05/01/2026,Y,,\"150.000\",,\n05/01/2026,Z,,,,\n"), 'default');
            $this->fail('Invalid rows accepted.');
        } catch (ValidationException $e) {
            $this->assertSame(['rows.2', 'rows.4'], array_keys($e->errors()));
        }
    }

    public function test_import_dedupes_matches_adjusts_reports_and_closes(): void
    {
        $this->install();
        $this->book('2025-12-31', '10000000');                   // opening book balance (before the first session)
        $deposit = $this->book('2026-01-04', '1500000', 'INV-1');
        $cheque = $this->book('2026-01-10', '-700000', 'CHQ-77');
        $this->book('2026-01-30', '-250000', 'CHQ-78');          // not yet cleared: outstanding
        $split1 = $this->book('2026-01-12', '300000');
        $split2 = $this->book('2026-01-12', '200000');

        $session = $this->reconciliation('11334000.00');
        $csv = "Tanggal,Keterangan,Referensi,Debit,Kredit,Saldo\n"
            ."05/01/2026,SETORAN INV-1,,,\"1.500.000,00\",\n"
            ."11/01/2026,KLIRING CHQ-77,,\"700.000,00\",,\n"
            ."13/01/2026,TRANSFER MASUK,,,\"500.000,00\",\n"
            ."31/01/2026,BIAYA ADM,,\"15.000,00\",,\n"
            ."31/01/2026,BUNGA,,,\"80.000,00\",\n"
            ."31/01/2026,PAJAK BUNGA,,\"16.000,00\",,\n"
            ."31/01/2026,BIAYA ADM,,\"15.000,00\",,\n";
        $service = Accounting::bankReconciliation();
        $this->assertSame([7, 0], array_values(array_slice($service->importFile($session->id, $this->csv($csv)), 0, 2)));
        // Re-import: every line is a duplicate (two identical fee lines stay two lines).
        $this->assertSame([0, 7], array_values(array_slice($service->importFile($session->id, $this->csv($csv)), 0, 2)));

        // Auto-match: deposit and cheque (amount + window + reference); the 500k transfer has no single book line.
        $this->assertSame(2, $service->autoMatch($session->id)['matched']);
        $matched = BankStatementLine::query()->whereNotNull('match_id')->orderBy('line_date')->pluck('match_id', 'description');
        $this->assertSame(['SETORAN INV-1', 'KLIRING CHQ-77'], $matched->keys()->all());

        // Manual 1:n for the split transfer; unbalanced is refused.
        $transfer = BankStatementLine::query()->where('description', 'TRANSFER MASUK')->value('id');
        try {
            $service->match($session->id, [$transfer], [$this->bankLine($split1)]);
            $this->fail('Unbalanced match accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('journal_entry_detail_ids', $e->errors());
        }
        $match = $service->match($session->id, [$transfer], [$this->bankLine($split1), $this->bankLine($split2)]);
        $this->assertSame('500000.00', $match->amount);
        $this->expectExceptionOnRematch(fn () => $service->match($session->id, [], [$this->bankLine($split1), $this->bankLine($deposit)]));

        $report = $service->report($session->id);
        // Unrecorded bank items explain the gap already (standard bank reconciliation): difference zero.
        $this->assertSame(['11334000.00', '0.00', '250000.00', '11084000.00', '11050000.00', '80000.00', '46000.00', '11084000.00', '0.00'], [
            $report['statement_balance'], $report['deposits_in_transit'], $report['outstanding_payments'], $report['adjusted_bank_balance'],
            $report['book_balance'], $report['unrecorded_credits'], $report['unrecorded_debits'], $report['adjusted_book_balance'], $report['difference'],
        ]);
        $this->assertSame(['CHQ-78'], array_column($report['outstanding_book_lines'], 'reference_no'));

        // Adjusting journals through roles: fees, interest, final tax on interest.
        $lines = BankStatementLine::query()->whereNull('match_id')->orderBy('id')->get()->keyBy('description');
        $fees = BankStatementLine::query()->where('description', 'BIAYA ADM')->pluck('id');
        foreach ($fees as $fee) {
            $service->adjust($session->id, $fee, 'bank_charge');
        }
        $interest = $service->adjust($session->id, $lines['BUNGA']->id, 'interest_income');
        $tax = $service->adjust($session->id, $lines['PAJAK BUNGA']->id, 'interest_tax');
        $this->assertSame($this->role('pendapatan_bunga'), JournalEntryDetail::query()->where('journal_entry_id', $interest->id)->where('credit', '>', 0)->value('account_id'));
        $this->assertSame($this->role('beban_pph_final'), JournalEntryDetail::query()->where('journal_entry_id', $tax->id)->where('debit', '>', 0)->value('account_id'));
        $this->assertSame(['bank_reconciliation', '2026-01-31'], [$tax->source_type, $tax->trx_date->toDateString()]);
        try {
            $service->adjust($session->id, $lines['BUNGA']->id, 'interest_income');
            $this->fail('Adjusted twice.');
        } catch (SubledgerStateException) {
            $this->addToAssertionCount(1);
        }

        $report = $service->report($session->id);
        $this->assertSame(['11084000.00', '11084000.00', '0.00', '0.00'], [$report['book_balance'], $report['adjusted_book_balance'], $report['unrecorded_debits'], $report['difference']]);
        $closed = $service->close($session->id);
        $this->assertSame([BankReconciliation::CLOSED, '0.00'], [$closed->status, $closed->report_snapshot['difference']]);

        // Closed: matches locked, report frozen.
        $this->book('2026-01-31', '1000');
        $this->assertSame('11084000.00', $service->report($session->id)['book_balance']);
        $this->expectException(SubledgerStateException::class);
        $service->unmatch($session->id, (string) $match->id);
    }

    private function expectExceptionOnRematch(\Closure $call): void
    {
        try {
            $call();
            $this->fail('A reconciled line was matched again.');
        } catch (SubledgerStateException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_sessions_validate_account_period_and_closed_periods_block_adjustments(): void
    {
        $this->install();
        $session = $this->reconciliation('0');
        try {
            $this->reconciliation('0', '2026-01-15', '2026-02-15');
            $this->fail('Overlapping session accepted.');
        } catch (SubledgerStateException) {
            $this->addToAssertionCount(1);
        }
        try {
            Accounting::bankReconciliation()->create(['account_id' => $this->role('piutang_usaha'), 'period_start' => '2026-03-01', 'period_end' => '2026-03-31', 'statement_closing_balance' => 0]);
            $this->fail('Receivable account accepted as a bank account.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('account_id', $e->errors());
        }
        try {
            Accounting::bankReconciliation()->importLines($session->id, [['date' => '2026-02-01', 'amount' => '-5']]);
            $this->fail('Line outside the period accepted.');
        } catch (ValidationException $e) {
            $this->assertSame(['rows.0'], array_keys($e->errors()));
        }

        $line = Accounting::bankReconciliation()->importLines($session->id, [['date' => '2026-01-31', 'debit' => '5000', 'credit' => '0', 'description' => 'ADM']])['lines'][0];
        $this->assertSame('-5000.00', $line->amount);
        try {
            Accounting::bankReconciliation()->adjust($session->id, $line->id, 'interest_income');
            $this->fail('Money-out line adjusted as interest income.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('type', $e->errors());
        }

        try {
            Accounting::bankReconciliation()->close($session->id);
            $this->fail('Closed with a difference.');
        } catch (SubledgerStateException) {
            $this->assertSame('5000.00', Accounting::bankReconciliation()->report($session->id)['difference']);
        }

        Accounting::closing()->closeMonth(2026, 1);
        try {
            Accounting::bankReconciliation()->adjust($session->id, $line->id, 'bank_charge');
            $this->fail('Adjusting journal posted into a closed month.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('trx_date', $e->errors());
        }
        $this->assertNull($line->fresh()->journal_entry_id);
    }

    public function test_api_flow_and_permissions(): void
    {
        $this->install();
        $journal = $this->book('2026-01-05', '250000', 'INV-9');
        $id = $this->postJson('/api/accounting/bank-reconciliations', [
            'account_id' => $this->role('bank'), 'period_start' => '2026-01-01', 'period_end' => '2026-01-31', 'statement_closing_balance' => '250000',
        ])->assertCreated()->json('data.id');

        $file = UploadedFile::fake()->createWithContent('mutasi.csv', "Tanggal,Keterangan,Referensi,Debit,Kredit,Saldo\n06/01/2026,TRF INV-9,,,\"250.000,00\",\n");
        $this->post("/api/accounting/bank-reconciliations/{$id}/statement-lines", ['file' => $file, 'profile' => 'default'], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.imported', 1);
        $this->postJson("/api/accounting/bank-reconciliations/{$id}/auto-match")->assertOk()->assertJsonPath('data.matched', 1);
        $this->getJson("/api/accounting/bank-reconciliations/{$id}/report")->assertOk()->assertJsonPath('data.difference', '0.00')->assertJsonPath('data.title', 'Laporan Rekonsiliasi Bank');
        $csv = $this->get("/api/accounting/bank-reconciliations/{$id}/report?format=csv");
        $this->assertStringContainsString('Saldo menurut bank', $csv->streamedContent());
        $matchId = $this->getJson("/api/accounting/bank-reconciliations/{$id}")->assertOk()->json('data.matches.0.id');
        $this->deleteJson("/api/accounting/bank-reconciliations/{$id}/matches/{$matchId}")->assertOk();
        $line = $this->getJson("/api/accounting/bank-reconciliations/{$id}")->json('data.statement_lines.0.id');
        $this->postJson("/api/accounting/bank-reconciliations/{$id}/matches", ['statement_line_ids' => [$line], 'journal_entry_detail_ids' => [$this->bankLine($journal)]])->assertCreated();
        $this->postJson("/api/accounting/bank-reconciliations/{$id}/close")->assertOk()->assertJsonPath('data.status', 'closed');
        $this->postJson("/api/accounting/bank-reconciliations/{$id}/auto-match")->assertStatus(409)->assertJsonPath('code', 'ACCOUNTING_SUBLEDGER_STATE');
        $this->getJson('/api/accounting/bank-reconciliations?status=closed')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/accounting/bank-reconciliations/nope')->assertNotFound();

        $this->grantAllAbilities = false;
        $granted = [];
        Gate::before(function ($user, string $ability) use (&$granted) {
            return str_starts_with($ability, 'Accounting.') ? in_array($ability, $granted, true) : null;
        });
        $this->getJson('/api/accounting/bank-reconciliations')->assertForbidden();
        $granted = ['Accounting.BankReconciliations.View'];
        $this->getJson('/api/accounting/bank-reconciliations')->assertOk();
        $this->postJson("/api/accounting/bank-reconciliations/{$id}/close")->assertForbidden();
        $granted[] = 'Accounting.BankReconciliations.Match';
        $this->postJson("/api/accounting/bank-reconciliations/{$id}/adjustments", [])->assertForbidden(); // also needs Accounting.Journals.Create
    }

    public function test_sessions_and_statement_lines_are_per_tenant(): void
    {
        config(['accounting.tenancy.mode' => 'column']);
        $as = fn (string $tenant, \Closure $callback) => app(TenantResolver::class)->runAs($tenant, $callback);
        foreach (['t1', 't2'] as $tenant) {
            $as($tenant, fn () => $this->install());
        }
        $line = ['date' => '2026-01-05', 'amount' => '100', 'description' => 'SAME'];
        foreach (['t1', 't2'] as $tenant) {
            $as($tenant, fn () => Accounting::bankReconciliation()->importLines($this->reconciliation('100')->id, [$line]));
        }

        $this->assertSame(['t1', 't2'], DB::table('acc_bank_statement_lines')->orderBy('tenant_id')->pluck('tenant_id')->all());
        $this->assertSame(1, $as('t1', fn () => BankReconciliation::query()->count()));
    }

    public function test_probable_duplicates_are_reported_and_importable_on_request_and_windows_1252_is_converted(): void
    {
        $this->install();
        $session = $this->reconciliation('0');
        $service = Accounting::bankReconciliation();
        $service->importLines($session->id, [['date' => '2026-01-05', 'amount' => '-5000', 'description' => 'ADM']]);

        // Same line again without a running balance: skipped but listed for review, imported when confirmed.
        $again = $service->importLines($session->id, [['date' => '2026-01-05', 'amount' => '-5000', 'description' => 'ADM']]);
        $this->assertSame([0, 0], [$again['imported'], $again['possible_duplicates'][0]['line']]);
        $this->assertSame(1, $service->importLines($session->id, [['date' => '2026-01-05', 'amount' => '-5000', 'description' => 'ADM']], [0])['imported']);
        // Returned lines keep the caller's keys (migration maps old ids by key, not position).
        $this->assertSame(['old-7'], array_keys($service->importLines($session->id, ['old-7' => ['date' => '2026-01-08', 'amount' => '1']])['lines']));
        // With a running balance the duplicate is certain: dropped, not listed.
        $service->importLines($session->id, [['date' => '2026-01-06', 'amount' => '10', 'balance' => '10']]);
        $this->assertSame([], $service->importLines($session->id, [['date' => '2026-01-06', 'amount' => '10', 'balance' => '10']])['possible_duplicates']);

        // Windows-1252 export (e.g. an e-acute in the description) is converted to UTF-8.
        $file = $this->csv("Tanggal,Keterangan,Referensi,Debit,Kredit,Saldo\n07/01/2026,CAF\xC9,,\"1,00\",,\n");
        $this->assertSame('CAFÉ', $service->importFile($session->id, $file)['lines'][2]->description);
        try {
            BankStatementParser::parseFile($this->csv("Tanggal,Keterangan,Referensi,Debit,Kredit,Saldo\n07/01/2026,X\x81,,\"1,00\",,\n"), 'default');
            $this->fail('Undecodable file accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('file', $e->errors());
        }
        // A sign marker inside a debit/credit column is ambiguous.
        try {
            BankStatementParser::parseFile($this->csv("Tanggal,Keterangan,Referensi,Debit,Kredit,Saldo\n07/01/2026,X,,\"-1,00\",,\n"), 'default');
            $this->fail('Signed debit cell accepted.');
        } catch (ValidationException $e) {
            $this->assertSame(['rows.2'], array_keys($e->errors()));
        }
    }
}
