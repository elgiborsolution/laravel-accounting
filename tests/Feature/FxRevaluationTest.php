<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Database\Seeders\AccountingSeeder;
use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Exceptions\ExchangeRateNotFoundException;
use ESolution\LaravelAccounting\Exceptions\FxRevaluationOutdatedException;
use ESolution\LaravelAccounting\Exceptions\PeriodLockedException;
use ESolution\LaravelAccounting\Facades\Accounting;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\AuditLog;
use ESolution\LaravelAccounting\Models\ExchangeRate;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Services\FxRevaluationService;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** 5.1 G5c: exchange-rate table and lookup, unrealised month-end revaluation, realised settlement helper. */
class FxRevaluationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        (new AccountingSeeder)->withOptions(['industry' => 'dagang', 'entity' => 'pt', 'tier' => 'sak_ep', 'locale' => 'id'])->run();
    }

    private function id(string $code): string
    {
        return (string) Account::where('code', $code)->value('id');
    }

    private function rate(string $date, string $rate, string $source = 'bi_kurs_transaksi', string $currency = 'USD'): void
    {
        ExchangeRate::create(['currency_code' => $currency, 'rate_date' => $date, 'rate' => $rate, 'source' => $source]);
    }

    /** USD receivable 1000 @15000, USD bank 500 @15100, USD advance 100 @15000 (non-monetary), USD payable 200 @15000. */
    private function seedJanuary(?string $entity = null, ?string $branch = null): void
    {
        $post = fn (string $date, array $details) => Accounting::journal()->journalManual(['trx_date' => $date, 'details' => $details] + array_filter(['entity_id' => $entity, 'branch_id' => $branch]));
        $post('2026-01-10', [
            ['account_id' => $this->id('110201'), 'type' => 'D', 'currency_code' => 'USD', 'exchange_rate' => '15000', 'amount_foreign' => '1000'],
            ['account_id' => $this->id('4101'), 'type' => 'K', 'amount' => '15000000'],
        ]);
        $post('2026-01-15', [
            ['account_id' => $this->id('110104'), 'type' => 'D', 'currency_code' => 'USD', 'exchange_rate' => '15100', 'amount_foreign' => '500'],
            ['account_id' => $this->id('4101'), 'type' => 'K', 'amount' => '7550000'],
        ]);
        $post('2026-01-16', [
            ['account_id' => $this->id('1105'), 'type' => 'D', 'currency_code' => 'USD', 'exchange_rate' => '15000', 'amount_foreign' => '100'],
            ['account_id' => $this->id('110103'), 'type' => 'K', 'amount' => '1500000'],
        ]);
        $post('2026-01-20', [
            ['account_id' => $this->id('6201'), 'type' => 'D', 'amount' => '3000000'],
            ['account_id' => $this->id('210101'), 'type' => 'K', 'currency_code' => 'USD', 'exchange_rate' => '15000', 'amount_foreign' => '200'],
        ]);
    }

    private function balance(string $code, string $asOf): string
    {
        return Accounting::statements()->totals(null, Carbon::parse($asOf))[$this->id($code)] ?? '0.00';
    }

    public function test_rate_lookup_nearest_prior_date_explicit_source_and_max_age(): void
    {
        $this->rate('2026-01-07', '15500', 'kmk_pajak');
        $this->rate('2026-01-09', '15600');
        $rates = Accounting::exchangeRates();

        $this->assertSame('15500.000000', $rates->rateFor('USD', '2026-01-13', 'kmk_pajak'), 'weekly KMK rate valid on later days');
        $this->assertSame('15600.000000', $rates->rateFor('usd', '2026-01-10', 'bi_kurs_transaksi'));
        $this->assertSame('1.000000', $rates->rateFor('IDR', '2026-01-10', 'kmk_pajak'));
        // Whole-rupiah tax base at the kurs pajak: 1000.50 x 15500 = 15,507,750.
        $this->assertSame('15507750.00', $rates->taxBase('1000.50', 'USD', '2026-01-08'));

        try {
            $rates->rateFor('USD', '2026-01-15', 'kmk_pajak');   // 8 days after the last KMK rate
            $this->fail('stale rate used');
        } catch (ExchangeRateNotFoundException $e) {
            $this->assertSame(['USD'], $e->currencies);
        }
        $this->expectException(ExchangeRateNotFoundException::class);
        $rates->rateFor('USD', '2026-01-08', 'bi_jisdor');   // other source never substitutes
    }

    public function test_month_end_revaluation_posts_through_role_and_reverses_next_month(): void
    {
        $this->seedJanuary();
        $this->rate('2026-01-30', '16000');   // 31 Jan is a Saturday: nearest prior rate

        [$result] = Accounting::fx()->revalue('2026-01');

        $this->assertSame('posted', $result['status']);
        $this->assertSame([['110104', '450000.00'], ['110201', '1000000.00'], ['210101', '-200000.00']], array_map(fn ($l) => [$l['account_code'], $l['difference']], $result['lines']), 'advance (non-monetary) is not revalued');
        $this->assertSame('1250000.00', $result['net']);
        $journal = $result['journal'];
        $this->assertSame(['2026-01-31', FxRevaluationService::SOURCE_TYPE], [$journal->trx_date->toDateString(), $journal->source_type]);
        $this->assertSame(['2026-02-01', FxRevaluationService::REVERSAL_SOURCE_TYPE], [$result['reversal']->trx_date->toDateString(), $result['reversal']->source_type]);

        $role = Accounting::roles()->resolve(FxRevaluationService::ROLE_UNREALISED);
        $this->assertSame($this->id('7111'), $role);
        $this->assertSame('16000000.00', $this->balance('110201', '2026-01-31'));
        $this->assertSame('-1250000.00', $this->balance('7111', '2026-01-31'), 'net gain credited');
        $this->assertSame('15000000.00', $this->balance('110201', '2026-02-01'), 'reversed on the first day of the next month');
        $this->assertSame('0.00', $this->balance('7111', '2026-02-01'));
        $this->assertLedgerBalanced();

        // Idempotent: same figures return the posted journal and write nothing.
        $count = JournalEntry::count();
        [$again] = Accounting::fx()->revalue('2026-01');
        $this->assertSame(['unchanged', $journal->id], [$again['status'], $again['journal']->id]);
        $this->assertSame($count, JournalEntry::count());

        // February: the booked basis is again the historical amounts (reversal method).
        $this->rate('2026-02-27', '15900');
        [$feb] = Accounting::fx()->revalue('2026-02');
        $this->assertSame('900000.00', collect($feb['lines'])->firstWhere('account_code', '110201')['difference']);
        $this->assertSame('15900000.00', $this->balance('110201', '2026-02-28'));
    }

    public function test_changed_figures_need_redo_which_reverses_and_reposts(): void
    {
        $this->seedJanuary();
        $this->rate('2026-01-30', '16000');
        [$first] = Accounting::fx()->revalue('2026-01');

        ExchangeRate::query()->first()->update(['rate' => '16100']);
        try {
            Accounting::fx()->revalue('2026-01');
            $this->fail('outdated revaluation accepted');
        } catch (FxRevaluationOutdatedException $e) {
            $this->assertSame(409, $e->status());
        }

        [$redo] = Accounting::fx()->revalue('2026-01', ['redo' => true]);
        $this->assertSame('posted', $redo['status']);
        $this->assertSame([JournalStatus::REVERSED, JournalStatus::REVERSED], [$first['journal']->fresh()->status, $first['reversal']->fresh()->status]);
        $this->assertSame('16100000.00', $this->balance('110201', '2026-01-31'));
        $this->assertSame('15000000.00', $this->balance('110201', '2026-02-01'));
        $this->assertLedgerBalanced();

        // A revaluation reversed by hand: the next run reverses its leftover auto-reversal and posts again.
        Accounting::journal()->reverse($redo['journal']->id, 'manual', 'original');
        [$third] = Accounting::fx()->revalue('2026-01');
        $this->assertSame('posted', $third['status']);
        $this->assertSame(JournalStatus::REVERSED, $redo['reversal']->fresh()->status);
        $this->assertSame('15000000.00', $this->balance('110201', '2026-02-01'));
        $this->assertSame('16100000.00', $this->balance('110201', '2026-01-31'));
    }

    public function test_dry_run_missing_rates_closed_period_and_reserved_source_type(): void
    {
        $this->seedJanuary();
        $this->rate('2026-01-30', '16000');
        $count = JournalEntry::count();

        [$dry] = Accounting::fx()->revalue('2026-01', ['dry_run' => true]);
        $this->assertSame(['dry_run', '1250000.00', null], [$dry['status'], $dry['net'], $dry['journal']]);
        $this->assertSame($count, JournalEntry::count());

        try {
            Accounting::fx()->revalue('2026-01', ['source' => 'bi_jisdor']);
            $this->fail('revalued without a rate');
        } catch (ExchangeRateNotFoundException $e) {
            $this->assertSame(['USD'], $e->currencies);
        }

        try {
            Accounting::journal()->journalManual(['trx_date' => '2026-01-31', 'source_type' => 'FX_REVALUATION', 'details' => [
                ['account_id' => $this->id('110201'), 'type' => 'D', 'amount' => 1],
                ['account_id' => $this->id('7111'), 'type' => 'K', 'amount' => 1],
            ]]);
            $this->fail('caller used a reserved source type');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('source_type', $e->errors());
        }

        Accounting::closing()->closeMonth(2026, 1);
        $this->expectException(PeriodLockedException::class);
        Accounting::fx()->revalue('2026-01');
    }

    public function test_one_journal_per_entity_and_command(): void
    {
        $this->seedJanuary('PT-A');
        $this->seedJanuary('PT-B');
        $this->rate('2026-01-30', '16000');

        $this->artisan('accounting:fx-revalue', ['--period' => '2026-01', '--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, JournalEntry::where('source_type', FxRevaluationService::SOURCE_TYPE)->count());

        $this->artisan('accounting:fx-revalue', ['--period' => '2026-01'])->assertSuccessful();
        $this->assertSame(['PT-A', 'PT-B'], JournalEntry::where('source_type', FxRevaluationService::SOURCE_TYPE)->orderBy('entity_id')->pluck('entity_id')->all());

        [$only] = Accounting::fx()->revalue('2026-01', ['entity_id' => 'PT-A']);
        $this->assertSame(['unchanged', 'PT-A'], [$only['status'], $only['entity_id']]);
        $this->artisan('accounting:fx-revalue', ['--period' => '2026-13'])->assertFailed();
    }

    public function test_one_balanced_journal_per_branch(): void
    {
        $this->seedJanuary(null, 'JKT');
        $this->seedJanuary(null, 'SBY');
        $this->rate('2026-01-30', '16000');

        $results = Accounting::fx()->revalue('2026-01');
        $this->assertSame([[null, 'JKT', '1250000.00'], [null, 'SBY', '1250000.00']], array_map(fn ($r) => [$r['entity_id'], $r['branch_id'], $r['net']], $results));
        foreach ($results as $result) {
            $this->assertSame($result['branch_id'], $result['journal']->branch_id);
            $this->assertSame($result['branch_id'], $result['reversal']->branch_id);
            $branch = Accounting::statements()->totals(null, Carbon::parse('2026-01-31'), ['branch_id' => $result['branch_id']]);
            $this->assertSame('16000000.00', $branch[$this->id('110201')]);
            $this->assertSame('0.00', array_reduce($branch, fn ($c, $v) => bcadd($c, $v, 2), '0'), 'each branch balances');
        }
        [$only] = Accounting::fx()->revalue('2026-01', ['branch_id' => 'SBY']);
        $this->assertSame(['unchanged', 'SBY'], [$only['status'], $only['branch_id']]);
    }

    public function test_closed_next_month_is_a_409_and_posts_nothing(): void
    {
        $this->seedJanuary();
        $this->rate('2026-01-30', '16000');
        Accounting::closing()->closeMonth(2026, 2);

        try {
            Accounting::fx()->revalue('2026-01');
            $this->fail('revaluation posted without its reversal');
        } catch (PeriodLockedException $e) {
            $this->assertSame(409, $e->status());
        }
        $this->assertSame(0, JournalEntry::whereIn('source_type', [FxRevaluationService::SOURCE_TYPE, FxRevaluationService::REVERSAL_SOURCE_TYPE])->count());
    }

    public function test_zero_foreign_residual_is_reported_not_revalued(): void
    {
        $post = fn (string $date, array $details) => Accounting::journal()->journalManual(['trx_date' => $date, 'details' => $details]);
        $post('2026-01-10', [
            ['account_id' => $this->id('110201'), 'type' => 'D', 'currency_code' => 'USD', 'exchange_rate' => '15000', 'amount_foreign' => '1000'],
            ['account_id' => $this->id('4101'), 'type' => 'K', 'amount' => '15000000'],
        ]);
        // Settled at 16000 without settlementLines(): USD balance 0, IDR 1,000,000 left on the receivable.
        $post('2026-01-20', [
            ['account_id' => $this->id('110103'), 'type' => 'D', 'amount' => '16000000'],
            ['account_id' => $this->id('110201'), 'type' => 'K', 'currency_code' => 'USD', 'exchange_rate' => '16000', 'amount_foreign' => '1000'],
        ]);

        [$result] = Accounting::fx()->revalue('2026-01');
        $this->assertSame(['nothing', []], [$result['status'], $result['lines']]);
        $this->assertSame([['110201', 'USD', '-1000000.00']], array_map(fn ($r) => [$r['account_code'], $r['currency_code'], $r['booked']], $result['residuals']));
        $this->artisan('accounting:fx-revalue', ['--period' => '2026-01'])->expectsOutputToContain('110201')->assertSuccessful();

        // Fix-up: the receivable line in USD with amount_foreign 0 and the base amount, against the realised role.
        $post('2026-01-31', [
            ['account_id' => $this->id('110201'), 'type' => 'D', 'currency_code' => 'USD', 'exchange_rate' => '16000', 'amount_foreign' => '0', 'amount' => '1000000'],
            ['account_id' => $this->id('7110'), 'type' => 'K', 'amount' => '1000000'],
        ]);
        [$result] = Accounting::fx()->revalue('2026-01');
        $this->assertSame(['nothing', [], []], [$result['status'], $result['lines'], $result['residuals']]);
        $this->assertSame('0.00', $this->balance('110201', '2026-01-31'));

        // amount_foreign 0 still needs an explicit base amount.
        $this->expectException(ValidationException::class);
        $post('2026-01-31', [
            ['account_id' => $this->id('110201'), 'type' => 'D', 'currency_code' => 'USD', 'exchange_rate' => '16000', 'amount_foreign' => '0'],
            ['account_id' => $this->id('7110'), 'type' => 'K', 'amount' => '1'],
        ]);
    }

    public function test_realised_settlement_lines_post_balanced_through_role(): void
    {
        $this->seedJanuary();
        $fx = Accounting::fx();

        $receipt = $fx->settlementLines(['currency_code' => 'USD', 'amount_foreign' => '1000', 'booked_rate' => '15000', 'settlement_rate' => '16200',
            'settled_account_id' => $this->id('110201'), 'cash_account_id' => $this->id('110104'), 'side' => 'receivable']);
        $this->assertSame('1200000.00', $receipt['difference']);
        $journal = Accounting::journal()->journalManual(['trx_date' => '2026-02-05', 'details' => $receipt['lines']]);
        $this->assertSame(JournalStatus::POSTED, $journal->status);
        $this->assertSame('0.00', $this->balance('110201', '2026-02-05'), 'receivable cleared at the booked rate');
        $this->assertSame('-1200000.00', $this->balance('7110', '2026-02-05'), 'realised gain credited');

        $payment = $fx->settlementLines(['currency_code' => 'USD', 'amount_foreign' => '200', 'booked_rate' => '15000', 'settlement_rate' => '15250.5',
            'settled_account_id' => $this->id('210101'), 'cash_account_id' => $this->id('110104'), 'side' => 'payable']);
        $this->assertSame('-50100.00', $payment['difference']);
        Accounting::journal()->journalManual(['trx_date' => '2026-02-06', 'details' => $payment['lines']]);
        $this->assertSame('0.00', $this->balance('210101', '2026-02-06'));
        $this->assertSame('-1149900.00', $this->balance('7110', '2026-02-06'));
        $this->assertLedgerBalanced();

        $this->expectException(ValidationException::class);
        $fx->settlementLines(['currency_code' => 'IDR', 'amount_foreign' => '-1', 'side' => 'x']);
    }

    public function test_exchange_rate_api_permissions_audit_and_revaluation_endpoint(): void
    {
        $this->seedJanuary();

        $this->postJson('/api/accounting/exchange-rates', ['currency_code' => 'usd', 'rate_date' => '2026-01-30', 'source' => 'bi_kurs_transaksi', 'rate' => '16000'])
            ->assertCreated()->assertJsonPath('data.currency_code', 'USD');
        $this->postJson('/api/accounting/exchange-rates', ['currency_code' => 'USD', 'rate_date' => '2026-01-30', 'source' => 'bi_kurs_transaksi', 'rate' => '1'])
            ->assertStatus(422)->assertJsonValidationErrors('rate_date');
        $this->postJson('/api/accounting/exchange-rates', ['currency_code' => 'IDR', 'rate_date' => '2026-01-30', 'source' => 'manual', 'rate' => '1'])->assertStatus(422);
        $this->assertSame(1, AuditLog::where('auditable_type', (new ExchangeRate)->getMorphClass())->count());

        $this->getJson('/api/accounting/exchange-rates/lookup?currency_code=USD&date=2026-01-31&source=bi_kurs_transaksi')
            ->assertOk()->assertJsonPath('data.rate', '16000.000000')->assertJsonPath('data.rate_date', '2026-01-30');
        $this->getJson('/api/accounting/exchange-rates/lookup?currency_code=USD&date=2026-01-31&source=kmk_pajak')
            ->assertStatus(422)->assertJsonPath('code', 'EXCHANGE_RATE_NOT_FOUND');

        $this->postJson('/api/accounting/fx/revaluations', ['period' => '2026-01', 'dry_run' => true])->assertOk()->assertJsonPath('data.0.status', 'dry_run');
        $this->postJson('/api/accounting/fx/revaluations', ['period' => '2026-01'])->assertCreated()->assertJsonPath('data.0.net', '1250000.00');

        $this->grantAllAbilities = false;
        Gate::define('Accounting.ExchangeRates.View', fn () => true);
        $this->getJson('/api/accounting/exchange-rates')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson('/api/accounting/fx/revaluations', ['period' => '2026-01'])->assertForbidden();
        $this->postJson('/api/accounting/exchange-rates', ['currency_code' => 'SGD', 'rate_date' => '2026-01-30', 'source' => 'manual', 'rate' => '12000'])->assertForbidden();
    }

    private function assertLedgerBalanced(): void
    {
        $totals = Accounting::statements()->totals(null, Carbon::parse('2030-12-31'));
        $sum = '0';
        foreach ($totals as $value) {
            $sum = bcadd($sum, $value, 2);
        }
        $this->assertSame('0.00', $sum);
    }

    public function test_revaluation_journals_stay_out_of_the_subledger_and_the_control_check(): void
    {
        $this->seedJanuary();
        $this->rate('2026-01-30', '16000');
        [$result] = Accounting::fx()->revalue('2026-01');

        // No counterparty-less open items from FX_REVALUATION / its reversal on piutang/utang usaha.
        $fx = [$result['journal']->id, $result['reversal']->id];
        $this->assertSame(0, \ESolution\LaravelAccounting\Models\Subledger\OpenItem::query()->whereIn('journal_entry_id', $fx)->count());
        $this->assertGreaterThan(0, \ESolution\LaravelAccounting\Models\Subledger\OpenItem::query()->count());
        $this->assertSame(0, Accounting::openItems()->pendingBackfill());
        // GL control balance minus the revaluation lines = subledger, so the doctor check still reconciles.
        $this->assertSame([], Accounting::subledger()->controlDifferences());
        $this->assertSame('15000000.00', Accounting::subledger()->aging('receivable', '2026-01-31')['totals']['total']);
    }
}
