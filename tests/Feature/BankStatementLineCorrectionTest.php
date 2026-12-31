<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\LaravelAccounting\Database\Seeders\AccountingSeeder;
use ESolution\LaravelAccounting\Exceptions\BankStatementLineException;
use ESolution\LaravelAccounting\Facades\Accounting;
use ESolution\LaravelAccounting\Models\AuditLog;
use ESolution\LaravelAccounting\Models\Subledger\BankStatementLine;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** 5.4: correct / delete statement lines and change the statement balance of open (incl. reopened) sessions. */
class BankStatementLineCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private function install(): void
    {
        (new AccountingSeeder)->withOptions(['industry' => 'dagang', 'entity' => 'pt', 'tier' => 'sak_ep', 'locale' => 'id'])->run();
    }

    private function bank(): string
    {
        return Accounting::roles()->resolveOrFail('bank');
    }

    /** Open January session with one deposit in the books and two statement lines: [0] TRF 250000, [1] typo 25000. */
    private function openSession(): array
    {
        Accounting::journal()->journalManual(['trx_date' => '2026-01-05', 'details' => [
            ['account_id' => $this->bank(), 'type' => 'D', 'amount' => '250000'],
            ['account_id' => Accounting::roles()->resolveOrFail('pendapatan_penjualan'), 'type' => 'K', 'amount' => '250000'],
        ]]);
        $service = Accounting::bankReconciliation();
        $session = $service->create(['account_id' => $this->bank(), 'period_start' => '2026-01-01', 'period_end' => '2026-01-31', 'statement_closing_balance' => '999']);
        $lines = $service->importLines($session->id, [
            ['date' => '2026-01-06', 'amount' => '250000', 'description' => 'TRF'],
            ['date' => '2026-01-07', 'amount' => '25000', 'description' => 'SALAH KETIK'],
        ])['lines'];

        return [$session, $lines[0], $lines[1]];
    }

    public function test_line_correction_recomputes_the_hash_is_audited_and_feeds_the_report(): void
    {
        $this->install();
        [$session, , $typo] = $this->openSession();
        $service = Accounting::bankReconciliation();

        $line = Accounting::actingAs('user:7', fn () => $service->updateLine($session->id, $typo->id, ['date' => '2026-01-08', 'amount' => '-5000', 'description' => ' Biaya admin ', 'reference' => 'ADM']));

        $this->assertSame(['2026-01-08', '-5000.00', 'Biaya admin', 'ADM'], [$line->line_date->toDateString(), $line->amount, $line->description, $line->reference]);
        $this->assertNotSame($typo->getRawOriginal('line_hash'), $line->getRawOriginal('line_hash'));
        $log = AuditLog::query()->where('auditable_id', $typo->id)->sole();
        $this->assertSame(['updated', 'user:7'], [$log->event, $log->user_id]);
        $this->assertSame('SALAH KETIK', $log->before['description']);
        $this->assertSame('Biaya admin', $log->after['description']);
        $this->assertSame('5000.00', $service->report($session->id)['unrecorded_debits']);

        // Re-importing the corrected row is a (probable) duplicate, as if it had been imported that way.
        $again = $service->importLines($session->id, [['date' => '2026-01-08', 'amount' => '-5000', 'description' => 'biaya admin', 'reference' => 'ADM']]);
        $this->assertSame([0, 1], [$again['imported'], count($again['possible_duplicates'])]);

        // Correcting into a copy of another line keeps both (next occurrence number, unique hash).
        $copy = $service->updateLine($session->id, $line->id, ['date' => '2026-01-06', 'amount' => '250000', 'description' => 'TRF', 'reference' => null]);
        $this->assertSame(2, BankStatementLine::query()->where('reconciliation_id', $session->id)->where('amount', '250000')->count());
        $this->assertSame(2, BankStatementLine::query()->distinct()->count('line_hash'));
        $this->assertNull($copy->reference);
    }

    public function test_delete_and_balance_change_on_an_open_and_a_reopened_session(): void
    {
        $this->install();
        [$session, $trf, $typo] = $this->openSession();
        $service = Accounting::bankReconciliation();

        $service->deleteLine($session->id, $typo->id);
        $this->assertNull(BankStatementLine::query()->find($typo->id));
        $this->assertSame('deleted', AuditLog::query()->where('auditable_id', $typo->id)->sole()->event);

        $this->assertSame(1, $service->autoMatch($session->id)['matched']);
        $updated = $service->updateStatementBalance($session->id, ['statement_closing_balance' => '250000', 'statement_opening_balance' => '0']);
        $this->assertSame(['250000.00', '0.00'], [$updated->statement_closing_balance, $updated->statement_opening_balance]);
        $this->assertTrue(AuditLog::query()->where('auditable_id', $session->id)->where('event', 'updated')->exists()); // session is Audited
        $service->close($session->id);

        try {
            $service->updateStatementBalance($session->id, ['statement_closing_balance' => '1']);
            $this->fail('Changed a closed session.');
        } catch (BankStatementLineException $e) {
            $this->assertSame(BankStatementLineException::SESSION_CLOSED, $e->errorCode());
        }

        // Reopened: the matched line is still refused, unmatch makes it editable.
        $service->reopen($session->id, 'Saldo bank salah');
        try {
            $service->updateLine($session->id, $trf->id, ['description' => 'x']);
            $this->fail('Changed a matched line.');
        } catch (BankStatementLineException $e) {
            $this->assertSame(BankStatementLineException::LINE_MATCHED, $e->errorCode());
        }
        $service->unmatch($session->id, (string) $trf->fresh()->match_id);
        $this->assertSame('TRANSFER', $service->updateLine($session->id, $trf->id, ['description' => 'TRANSFER'])->description);
        $this->assertSame('1.00', $service->updateStatementBalance($session->id, ['statement_closing_balance' => '1'])->statement_closing_balance);
        $this->assertNull($service->updateStatementBalance($session->id, ['statement_opening_balance' => null])->statement_opening_balance);
    }

    public function test_refusals_adjusted_line_validation_and_other_sessions(): void
    {
        $this->install();
        [$session, , $typo] = $this->openSession();
        $service = Accounting::bankReconciliation();
        $fee = $service->importLines($session->id, [['date' => '2026-01-31', 'amount' => '-6500', 'description' => 'BIAYA ADM']])['lines'][0];
        $service->adjust($session->id, $fee->id, 'bank_charge');
        $service->unmatch($session->id, (string) $fee->fresh()->match_id); // the adjusting journal stays: still refused

        foreach (['update' => fn () => $service->updateLine($session->id, $fee->id, ['amount' => '-1']), 'delete' => fn () => $service->deleteLine($session->id, $fee->id)] as $what => $call) {
            try {
                $call();
                $this->fail("{$what} of an adjusted line");
            } catch (BankStatementLineException $e) {
                $this->assertSame(BankStatementLineException::LINE_ADJUSTED, $e->errorCode());
            }
        }

        foreach ([['date' => '2026-02-01'], ['date' => '2026-02-30'], ['amount' => '0'], ['amount' => 'abc'], ['reference' => str_repeat('x', 101)]] as $data) {
            try {
                $service->updateLine($session->id, $typo->id, $data);
                $this->fail('Accepted '.json_encode($data));
            } catch (ValidationException $e) {
                $this->assertArrayHasKey(array_key_first($data), $e->errors());
            }
        }
        $this->assertSame('25000.00', $typo->fresh()->amount);

        // A line of another session is not found through this one.
        $february = $service->create(['account_id' => $this->bank(), 'period_start' => '2026-02-01', 'period_end' => '2026-02-28', 'statement_closing_balance' => '0']);
        $this->expectException(ModelNotFoundException::class);
        $service->deleteLine($february->id, $typo->id);
    }

    public function test_api_routes_permission_and_codes(): void
    {
        $this->install();
        [$session, $trf, $typo] = $this->openSession();
        $base = "/api/accounting/bank-reconciliations/{$session->id}";

        $this->putJson("{$base}/statement-lines/{$typo->id}", ['amount' => 0])->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->putJson("{$base}/statement-lines/{$typo->id}", ['amount' => '-25000', 'reference' => 'X1'])->assertOk()->assertJsonPath('data.amount', '-25000.00');
        $this->patchJson($base, [])->assertStatus(422)->assertJsonValidationErrors('statement_closing_balance');
        $this->patchJson($base, ['statement_closing_balance' => '225000'])->assertOk()->assertJsonPath('data.statement_closing_balance', '225000.00');
        $this->putJson("{$base}/statement-lines/not-a-uuid", ['amount' => 1])->assertNotFound();

        Accounting::bankReconciliation()->autoMatch($session->id);
        $this->deleteJson("{$base}/statement-lines/{$trf->id}")->assertStatus(409)
            ->assertJsonPath('code', BankStatementLineException::LINE_MATCHED)
            ->assertJsonPath('message', 'Baris rekening koran ini sudah dicocokkan: batalkan pencocokannya dulu.');
        config(['accounting.locale' => 'en']);
        $this->deleteJson("{$base}/statement-lines/{$trf->id}")->assertStatus(409)->assertJsonPath('message', 'This statement line is matched: remove the match first.');

        $this->grantAllAbilities = false;
        $granted = ['Accounting.BankReconciliations.Create', 'Accounting.BankReconciliations.Match'];
        Gate::before(function ($user, string $ability) use (&$granted) {
            return str_starts_with($ability, 'Accounting.') ? in_array($ability, $granted, true) : null;
        });
        $this->assertNull($typo->fresh()->match_id);
        $this->deleteJson("{$base}/statement-lines/{$typo->id}")->assertForbidden();
        $this->patchJson($base, ['statement_closing_balance' => '1'])->assertForbidden();
        $granted[] = 'Accounting.BankReconciliations.Update';
        $this->deleteJson("{$base}/statement-lines/{$typo->id}")->assertOk();
        $this->patchJson($base, ['statement_closing_balance' => '1'])->assertOk();
    }

    public function test_corrections_are_per_tenant(): void
    {
        config(['accounting.tenancy.mode' => 'column']);
        $as = fn (string $tenant, \Closure $callback) => app(TenantResolver::class)->runAs($tenant, $callback);
        $ids = [];
        foreach (['t1', 't2'] as $tenant) {
            $ids[$tenant] = $as($tenant, function () {
                $this->install();
                [$session, , $typo] = $this->openSession();

                return [$session->id, $typo->id];
            });
        }

        $as('t1', fn () => Accounting::bankReconciliation()->updateLine(...[...$ids['t1'], ['description' => 'T1']]));
        $this->assertSame('SALAH KETIK', $as('t2', fn () => BankStatementLine::query()->findOrFail($ids['t2'][1])->description));
        $this->assertSame('t1', AuditLog::query()->withoutGlobalScopes()->where('auditable_id', $ids['t1'][1])->sole()->getAttribute('tenant_id'));
        $this->expectException(ModelNotFoundException::class); // t1's session and line are invisible to t2
        $as('t2', fn () => Accounting::bankReconciliation()->deleteLine(...$ids['t1']));
    }

    public function test_reimporting_the_original_row_after_a_correction_is_still_skipped(): void
    {
        $this->install();
        [$session] = $this->openSession();
        $service = Accounting::bankReconciliation();
        $file = [['date' => '2026-01-09', 'amount' => '-7000', 'description' => 'ATM', 'balance' => '243000']];
        $line = $service->importLines($session->id, $file)['lines'][0];

        $fixed = $service->updateLine($session->id, $line->id, ['amount' => '-700', 'balance' => '249300']);
        $this->assertSame(['-700.00', '249300.00'], [$fixed->amount, $fixed->balance]);
        $this->assertSame($line->getRawOriginal('line_hash'), $fixed->fresh()->getRawOriginal('original_hash'));

        $again = $service->importLines($session->id, $file); // the original (uncorrected) row
        $this->assertSame([0, 1], [$again['imported'], $again['duplicates']]);
        $corrected = $service->importLines($session->id, [['date' => '2026-01-09', 'amount' => '-700', 'description' => 'ATM', 'balance' => '249300']]);
        $this->assertSame([0, 1], [$corrected['imported'], $corrected['duplicates']]);

        // A second correction keeps the first import hash.
        $service->updateLine($session->id, $line->id, ['description' => 'Tarik tunai']);
        $this->assertSame($line->getRawOriginal('line_hash'), $fixed->fresh()->getRawOriginal('original_hash'));
        $this->assertSame(0, $service->importLines($session->id, $file)['imported']);
    }

    public function test_a_line_whose_adjusting_journal_is_reversed_is_editable_again(): void
    {
        $this->install();
        [$session] = $this->openSession();
        $service = Accounting::bankReconciliation();
        $fee = $service->importLines($session->id, [['date' => '2026-01-31', 'amount' => '-6500', 'description' => 'BIAYA ADM']])['lines'][0];
        $journal = $service->adjust($session->id, $fee->id, 'bank_charge');
        $service->unmatch($session->id, (string) $fee->fresh()->match_id);
        Accounting::journal()->reverse($journal->id, 'biaya salah');

        $fixed = $service->updateLine($session->id, $fee->id, ['amount' => '-5000']);
        $this->assertSame(['-5000.00', null], [$fixed->amount, $fixed->journal_entry_id]);
        $service->deleteLine($session->id, $fee->id);
        $this->assertNull(BankStatementLine::query()->find($fee->id));
    }

    public function test_readjusting_after_a_reversed_adjustment_posts_a_fresh_journal(): void
    {
        $this->install();
        [$session] = $this->openSession();
        $service = Accounting::bankReconciliation();
        $fee = $service->importLines($session->id, [['date' => '2026-01-31', 'amount' => '-6500', 'description' => 'BIAYA ADM']])['lines'][0];
        $journals = fn () => \ESolution\LaravelAccounting\Models\JournalEntry::query()->where('source_id', $fee->id)->count();
        $reverseAdjustment = function () use ($service, $session, $fee) {
            $journalId = (string) $fee->fresh()->journal_entry_id;
            $service->unmatch($session->id, (string) $fee->fresh()->match_id);
            Accounting::journal()->reverse($journalId, 'salah');
        };

        $first = $service->adjust($session->id, $fee->id, 'bank_charge');
        $reverseAdjustment();
        // Same amount, no correction: a new posted, matched journal (not the reversed one).
        $second = $service->adjust($session->id, $fee->id, 'bank_charge');
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame([\ESolution\LaravelAccounting\Enums\JournalStatus::POSTED, 'bank-reconciliation:'.$fee->id.':2'], [$second->fresh()->status, $second->idempotency_key]);
        $this->assertSame($second->id, $fee->fresh()->journal_entry_id);
        $this->assertNotNull($fee->fresh()->match_id);
        // A repeat within the same attempt posts nothing.
        $count = $journals();
        try {
            $service->adjust($session->id, $fee->id, 'bank_charge');
            $this->fail('Adjusted twice in one attempt.');
        } catch (\ESolution\LaravelAccounting\Exceptions\SubledgerStateException) {
            $this->assertSame($count, $journals());
        }

        // Reversed again, corrected to another amount: the third attempt posts with that amount.
        $reverseAdjustment();
        $service->updateLine($session->id, $fee->id, ['amount' => '-5000']);
        $third = $service->adjust($session->id, $fee->id, 'bank_charge');
        $this->assertSame(['bank-reconciliation:'.$fee->id.':3', '5000.00'], [$third->idempotency_key, $third->details()->where('debit', '>', 0)->value('debit')]);
    }
}
