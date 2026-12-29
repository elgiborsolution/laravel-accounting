<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Events\PeriodClosed;
use ESolution\LaravelAccounting\Events\PeriodReopened;
use ESolution\LaravelAccounting\Exceptions\PeriodLockedException;
use ESolution\LaravelAccounting\Services\JournalService;
use ESolution\LaravelAccounting\Tests\Support\SeedsLedger;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;

/** Month close / reopen API, soft vs hard close, command and events (D10, X13). */
class PeriodCloseTest extends TestCase
{
    use RefreshDatabase;
    use SeedsLedger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedLedgerAccounts();
        $this->postJournal('2026-03-10', 'cash', 'capital', 100);
    }

    public function test_period_list_shows_every_month_of_the_fiscal_year(): void
    {
        $this->postJson('/api/accounting/periods/2026/3/close')->assertOk()->assertJsonPath('data.status', 'closed');

        $response = $this->getJson('/api/accounting/periods?fiscal_year=2026')->assertOk();
        $this->assertCount(12, $response->json('data.periods'));
        $this->assertSame('closed', $response->json('data.periods.2.status'));
        $this->assertSame('Tutup buku', $response->json('data.periods.2.status_label'));
        $this->assertSame('open', $response->json('data.periods.3.status'));
    }

    public function test_hard_close_blocks_posting_and_reopen_allows_it_again(): void
    {
        $this->postJson('/api/accounting/periods/2026/3/close')->assertOk();
        $this->postJson('/api/accounting/periods/2026/3/close')->assertStatus(409)->assertJsonPath('code', 'ACCOUNTING_PERIOD_STATE');

        try {
            $this->postJournal('2026-03-11', 'cash', 'capital', 1);
            $this->fail('Posted into a closed month.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->addToAssertionCount(1);
        }

        $this->postJson('/api/accounting/periods/2026/3/reopen')->assertOk()->assertJsonPath('data.status', 'open');
        $this->postJson('/api/accounting/periods/2026/3/reopen')->assertStatus(409);
        $this->postJournal('2026-03-11', 'cash', 'capital', 1);
    }

    public function test_soft_close_lets_only_users_with_the_adjusting_permission_post(): void
    {
        $this->postJson('/api/accounting/periods/2026/3/close', ['mode' => 'soft'])->assertOk()->assertJsonPath('data.status', 'soft_closed');
        $this->postJson('/api/accounting/periods/2026/3/close', ['mode' => 'soft'])->assertStatus(409);

        // Default test user is granted every ability, including Accounting.Periods.PostSoftClosed.
        $this->postJournal('2026-03-12', 'cash', 'capital', 1);

        $this->grantAllAbilities = false;
        Gate::before(fn ($user, string $ability) => $ability === 'Accounting.Periods.PostSoftClosed' ? false : null);
        $draft = app(JournalService::class)->journalManual(['post' => false, 'trx_date' => '2026-03-13', 'details' => [
            ['account_id' => $this->acc['cash']->id, 'type' => 'D', 'amount' => 1],
            ['account_id' => $this->acc['capital']->id, 'type' => 'K', 'amount' => 1],
        ]]);
        try {
            app(JournalService::class)->post($draft->id);
            $this->fail('Posted into a soft-closed month without permission.');
        } catch (PeriodLockedException) {
            $this->addToAssertionCount(1);
        }

        // A soft-closed month can be hard-closed.
        $this->grantAllAbilities = true;
        $this->postJson('/api/accounting/periods/2026/3/close')->assertOk()->assertJsonPath('data.status', 'closed');
    }

    public function test_invalid_period_is_422(): void
    {
        $this->postJson('/api/accounting/periods/2026/13/close')->assertStatus(422)->assertJsonPath('message', 'Periode fiskal tidak valid: tahun 1900-9999 dan bulan 1-12.');
        $this->postJson('/api/accounting/periods/2026/3/close', ['mode' => 'bogus'])->assertStatus(422);
    }

    public function test_close_month_command_and_events(): void
    {
        Event::fake([PeriodClosed::class, PeriodReopened::class]);

        $this->artisan('accounting:close-month', ['year' => 2026, 'month' => 3])->assertSuccessful();
        $this->assertTrue((bool) DB::table('acc_fiscal_periods')->where(['year' => 2026, 'month' => 3])->value('is_closed'));
        Event::assertDispatched(PeriodClosed::class);

        $this->artisan('accounting:close-month', ['year' => 2026, 'month' => 3, '--reopen' => true])->assertSuccessful();
        $this->assertFalse((bool) DB::table('acc_fiscal_periods')->where(['year' => 2026, 'month' => 3])->value('is_closed'));
        Event::assertDispatched(PeriodReopened::class);

        $this->artisan('accounting:close-month', ['year' => 2026, 'month' => 3, '--soft' => true])->assertSuccessful();
        $this->assertNotNull(DB::table('acc_fiscal_periods')->where(['year' => 2026, 'month' => 3])->value('soft_closed_at'));
    }
}
