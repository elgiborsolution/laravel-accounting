<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Enums\AccountingServiceCode;
use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Exceptions\IdempotencyKeyReusedException;
use ESolution\LaravelAccounting\Exceptions\InvalidJournalLineException;
use ESolution\LaravelAccounting\Exceptions\JournalAlreadyReversedException;
use ESolution\LaravelAccounting\Exceptions\UnbalancedJournalException;
use ESolution\LaravelAccounting\Facades\Accounting;
use ESolution\LaravelAccounting\Support\Coa\CoaTemplate;
use ESolution\LaravelAccounting\Testing\RecordedJournal;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\AssertionFailedError;

/** Accounting::fake() (5.0 G4 / gap I6): in-memory journals, posting rules kept, assertions fail on wrong behaviour. */
class AccountingFakeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // No migrations ran: the fake must never touch the database.
        $this->assertFalse(Schema::hasTable('acc_journal_entries'));
        Accounting::fake();
    }

    private function sale(string $amount = '1110000', array $extra = [])
    {
        return Accounting::journal()->journalByMapping($extra + [
            'service_code' => AccountingServiceCode::SALES_CREDIT,
            'trx_date' => '2026-03-01',
            'reference_no' => 'INV-001',
            'items' => [
                ['mapping_key' => 'sales_credit_ar_d', 'amount' => $amount],
                ['mapping_key' => 'sales_credit_sales_k', 'amount' => $amount],
                ['mapping_key' => 'sales_credit_cogs_d', 'amount' => '0'],
                ['mapping_key' => 'sales_credit_inventory_k', 'amount' => '0'],
            ],
        ]);
    }

    private function assertFails(callable $assertion): void
    {
        try {
            $assertion();
        } catch (AssertionFailedError) {
            return;
        }
        $this->fail('The assertion passed on wrong behaviour.');
    }

    public function test_records_a_mapped_journal_with_template_accounts(): void
    {
        $journal = $this->sale();

        $this->assertSame(JournalStatus::POSTED, $journal->status);
        $this->assertCount(2, $journal->getRelation('details'));
        Accounting::assertJournalPosted('SALES_CREDIT');
        Accounting::assertJournalPosted(AccountingServiceCode::SALES_CREDIT, fn (RecordedJournal $j) => $j->amount('sales_credit_ar_d') === '1110000.00'
            && $j->lines[0]['role'] === 'piutang_usaha' && $j->data['reference_no'] === 'INV-001');
        Accounting::assertJournalNotPosted('SALES_CASH');
        Accounting::assertBalanced();

        $this->assertFails(fn () => Accounting::assertJournalPosted('SALES_CREDIT', fn (RecordedJournal $j) => $j->amount('sales_credit_ar_d') === '1.00'));
        $this->assertFails(fn () => Accounting::assertJournalNotPosted('SALES_CREDIT'));
        $this->assertFails(fn () => Accounting::assertNothingPosted());
        $this->assertFails(fn () => Accounting::assertJournalPosted('SALES_CASH'));
    }

    public function test_nothing_posted_and_balanced_need_the_right_state(): void
    {
        Accounting::assertNothingPosted();
        $this->assertFails(fn () => Accounting::assertBalanced());
    }

    public function test_posting_rules_still_apply(): void
    {
        $header = (string) collect(CoaTemplate::make()->accounts())->firstWhere('is_postable', false)['code'];
        $cases = [
            'unbalanced' => [fn () => Accounting::journal()->journalByMapping(['service_code' => 'SALES_CREDIT', 'items' => [
                ['mapping_key' => 'sales_credit_ar_d', 'amount' => '100'], ['mapping_key' => 'sales_credit_sales_k', 'amount' => '90'],
                ['mapping_key' => 'sales_credit_cogs_d', 'amount' => '0'], ['mapping_key' => 'sales_credit_inventory_k', 'amount' => '0'],
            ]]), UnbalancedJournalException::class],
            'required key missing' => [fn () => Accounting::journal()->journalByMapping(['service_code' => 'SALES_CREDIT', 'items' => [
                ['mapping_key' => 'sales_credit_ar_d', 'amount' => '100'], ['mapping_key' => 'sales_credit_sales_k', 'amount' => '100'],
            ]]), InvalidJournalLineException::class],
            'foreign key' => [fn () => Accounting::journal()->journalByMapping(['service_code' => 'SALES_CREDIT', 'items' => [
                ['mapping_key' => 'sales_cash_cash_d', 'amount' => '100'],
            ]]), InvalidJournalLineException::class],
            'negative' => [fn () => $this->sale('-5'), InvalidJournalLineException::class],
            'zero total' => [fn () => $this->sale('0'), InvalidJournalLineException::class],
            'reserved source type' => [fn () => $this->sale('10', ['source_type' => 'opening_balance']), InvalidJournalLineException::class],
            'unknown service' => [fn () => Accounting::journal()->journalByMapping(['service_code' => 'NOPE', 'items' => [['mapping_key' => 'x', 'amount' => 1]]]), InvalidJournalLineException::class],
            'manual unbalanced' => [fn () => Accounting::journal()->journalManual(['details' => [
                ['account_code' => '110101', 'type' => 'D', 'amount' => '10'], ['account_code' => '4101', 'type' => 'K', 'amount' => '9'],
            ]]), ValidationException::class],
            'manual unknown account' => [fn () => Accounting::journal()->journalManual(['details' => [
                ['account_code' => '0000', 'type' => 'D', 'amount' => '10'], ['account_code' => '4101', 'type' => 'K', 'amount' => '10'],
            ]]), ValidationException::class],
            'manual header account' => [fn () => Accounting::journal()->journalManual(['details' => [
                ['account_code' => $header, 'type' => 'D', 'amount' => '10'], ['account_code' => '4101', 'type' => 'K', 'amount' => '10'],
            ]]), ValidationException::class],
        ];

        foreach ($cases as $name => [$post, $exception]) {
            try {
                $post();
                $this->fail("Accepted: {$name}");
            } catch (\Throwable $e) {
                $this->assertInstanceOf($exception, $e, $name.': '.$e->getMessage());
            }
        }
        Accounting::assertNothingPosted();
    }

    public function test_line_roles_must_be_mapped_in_the_template(): void
    {
        $fake = Accounting::fake(['tier' => 'sak_emkm']);
        $fake->withService('APP_REVALUATION', [['reval_asset_d', 'D', 'aset_tetap'], ['reval_surplus_k', 'K', 'surplus_revaluasi']]);

        $this->expectException(InvalidJournalLineException::class);
        $this->expectExceptionMessage('surplus_revaluasi');
        Accounting::journal()->journalByMapping(['service_code' => 'APP_REVALUATION', 'items' => [
            ['mapping_key' => 'reval_asset_d', 'amount' => '100'], ['mapping_key' => 'reval_surplus_k', 'amount' => '100'],
        ]]);
    }

    public function test_idempotency_key_replays_and_reversal_is_once(): void
    {
        $first = $this->sale('500', ['idempotency_key' => 'inv-1']);
        $again = $this->sale('500', ['idempotency_key' => 'inv-1']);
        $this->assertSame($first->id, $again->id);
        $this->assertCount(1, Accounting::getFacadeRoot()->recorded());
        try {
            $this->sale('999', ['idempotency_key' => 'inv-1']);
            $this->fail('Reused key with another payload accepted.');
        } catch (IdempotencyKeyReusedException) {
        }

        Accounting::journal()->reverse($first->id, 'Salah pelanggan');
        $this->assertCount(2, Accounting::getFacadeRoot()->recorded('SALES_CREDIT'));
        $reversal = Accounting::getFacadeRoot()->recorded()[1];
        $this->assertSame('500.00', $reversal->lines[0]['credit']);

        $this->expectException(JournalAlreadyReversedException::class);
        Accounting::journal()->reverse($first->id, 'again');
    }

    public function test_manual_journal_uses_template_codes(): void
    {
        Accounting::journal()->journalManual(['trx_date' => '2026-01-01', 'details' => [
            ['account_code' => '110101', 'type' => 'D', 'amount' => '250000'],
            ['account_code' => '3101', 'type' => 'K', 'amount' => '250000'],
        ]]);

        Accounting::assertJournalPosted('MANUAL_JOURNAL', fn (RecordedJournal $j) => $j->amount('110101') === '250000.00');

        // Reserved source types are refused from callers, like the real service.
        try {
            Accounting::journal()->journalManual(['source_type' => 'YEAR_END_CLOSING', 'trx_date' => '2026-01-02', 'details' => [
                ['account_code' => '110101', 'type' => 'D', 'amount' => '1'], ['account_code' => '3101', 'type' => 'K', 'amount' => '1'],
            ]]);
            $this->fail('Reserved source type accepted by the fake.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('source_type', $e->errors());
        }

        // Like the real service: spelled-out defaults replay, other values under the same key are refused.
        $manual = ['trx_date' => '2026-01-02', 'idempotency_key' => 'ju-1', 'details' => [
            ['account_code' => '110101', 'type' => 'D', 'amount' => '1000'],
            ['account_code' => '3101', 'type' => 'K', 'amount' => '1000'],
        ]];
        $first = Accounting::journal()->journalManual($manual);
        $this->assertSame($first->id, Accounting::journal()->journalManual(['post' => true] + $manual)->id);
        $this->expectException(IdempotencyKeyReusedException::class);
        Accounting::journal()->journalManual(['post' => false] + $manual);
    }

    public function test_tax_posting_works_without_database_and_assert_tax_line(): void
    {
        Accounting::taxPosting()->salesWithPpn([
            'trx_date' => '2026-03-01',
            'price' => '1000000',
            'counterparty' => ['name' => 'PT Pembeli', 'npwp' => '0012345678901234'],
        ]);

        Accounting::assertJournalPosted('TAX_SALES_PPN', fn (RecordedJournal $j) => $j->amount('tax_sales_ppn_k') === '110000.00' && $j->amount('tax_sales_receivable_d') === '1110000.00');
        Accounting::assertTaxLine(['tax_code' => 'PPN_UMUM', 'direction' => 'output', 'amount' => '110000', 'dpp' => '1000000'], 'TAX_SALES_PPN');
        Accounting::assertBalanced();

        $this->assertFails(fn () => Accounting::assertTaxLine(['tax_code' => 'PPN_UMUM', 'amount' => '120000']));
        $this->assertFails(fn () => Accounting::assertTaxLine(['tax_code' => 'PPH23_JASA_LAIN']));
    }
}
