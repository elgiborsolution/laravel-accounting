<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Exceptions\AccountingPeriodLockedException;
use ESolution\LaravelAccounting\Exceptions\InvalidJournalLineException;
use ESolution\LaravelAccounting\Exceptions\JournalAlreadyReversedException;
use ESolution\LaravelAccounting\Exceptions\JournalImmutableException;
use ESolution\LaravelAccounting\Exceptions\JournalNotReversibleException;
use ESolution\LaravelAccounting\Exceptions\PeriodLockedException;
use ESolution\LaravelAccounting\Exceptions\UnbalancedJournalException;
use ESolution\LaravelAccounting\Models\FiscalPeriod;
use ESolution\LaravelAccounting\Tests\Support\SeedsLedger;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;

class DomainErrorResponsesTest extends TestCase
{
    use RefreshDatabase;
    use SeedsLedger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedLedgerAccounts();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public static function exceptions(): array
    {
        return [
            'period locked' => [PeriodLockedException::class, 409, 'ACCOUNTING_PERIOD_LOCKED'],
            'legacy period locked' => [AccountingPeriodLockedException::class, 409, 'ACCOUNTING_PERIOD_LOCKED'],
            'already reversed' => [JournalAlreadyReversedException::class, 409, 'JOURNAL_ALREADY_REVERSED'],
            'not reversible' => [JournalNotReversibleException::class, 409, 'JOURNAL_NOT_REVERSIBLE'],
            'immutable' => [JournalImmutableException::class, 409, 'JOURNAL_IMMUTABLE'],
            'unbalanced' => [UnbalancedJournalException::class, 422, 'JOURNAL_UNBALANCED'],
            'invalid line' => [InvalidJournalLineException::class, 422, 'JOURNAL_INVALID_LINE'],
        ];
    }

    #[DataProvider('exceptions')]
    public function test_domain_exceptions_render_with_status_and_code(string $class, int $status, string $code): void
    {
        Route::middleware('accounting.api.exceptions')->get('/api/accounting/_test/domain', fn () => throw new $class);

        $this->getJson('/api/accounting/_test/domain')
            ->assertStatus($status)
            ->assertJsonPath('code', $code)
            ->assertJsonPath('message', (new $class)->getMessage())
            ->assertJsonMissingPath('debug');
    }

    public function test_reversing_twice_returns_409(): void
    {
        $journal = $this->postJournal(now()->toDateString(), 'cash', 'capital', 100);

        $this->postJson("/api/accounting/journals/{$journal->id}/reverse", ['reason' => 'first'])->assertCreated();
        $this->postJson("/api/accounting/journals/{$journal->id}/reverse", ['reason' => 'again'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'JOURNAL_ALREADY_REVERSED');
    }

    public function test_reversing_a_reversal_returns_409(): void
    {
        $journal = $this->postJournal(now()->toDateString(), 'cash', 'capital', 100);
        $reversalId = $this->postJson("/api/accounting/journals/{$journal->id}/reverse", ['reason' => 'x'])->json('data.reversal_journal_id');

        $this->postJson("/api/accounting/journals/{$reversalId}/reverse", ['reason' => 'y'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'JOURNAL_NOT_REVERSIBLE');
    }

    public function test_reversal_into_closed_period_returns_409(): void
    {
        Carbon::setTestNow('2026-08-15 10:00:00');
        $journal = $this->postJournal('2026-08-01', 'cash', 'capital', 100);
        FiscalPeriod::where('year', 2026)->where('month', 8)->update(['is_closed' => true]);

        $this->postJson("/api/accounting/journals/{$journal->id}/reverse", ['reason' => 'x'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'ACCOUNTING_PERIOD_LOCKED');
    }

    public function test_reversing_unknown_journal_returns_404(): void
    {
        $this->postJson('/api/accounting/journals/00000000-0000-0000-0000-000000000000/reverse', ['reason' => 'x'])
            ->assertNotFound();
    }
}
