<?php

namespace ESolution\LaravelAccounting\Services;

use ESolution\LaravelAccounting\Exceptions\JournalAlreadyReversedException;

use ESolution\LaravelAccounting\Enums\AccountingServiceCode;
use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Enums\PeriodStatus;
use ESolution\LaravelAccounting\Events\PeriodClosed;
use ESolution\LaravelAccounting\Events\PeriodReopened;
use ESolution\LaravelAccounting\Events\YearClosed;
use ESolution\LaravelAccounting\Events\YearReopened;
use ESolution\LaravelAccounting\Exceptions\PeriodStateException;
use ESolution\LaravelAccounting\Exceptions\UnbalancedJournalException;
use ESolution\LaravelAccounting\Support\AccountingTenancy;
use ESolution\LaravelAccounting\Support\Trans;
use ESolution\LaravelAccounting\Exceptions\AccountingConfigurationException;
use ESolution\LaravelAccounting\Exceptions\FiscalYearClosedException;
use ESolution\LaravelAccounting\Exceptions\FiscalYearNotClosableException;
use ESolution\LaravelAccounting\Models\FiscalYearClosing;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Models\JournalEntryDetail;
use ESolution\LaravelAccounting\Repositories\ServiceRepository;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\FiscalPeriod;
use ESolution\LaravelAccounting\Models\MonthlyBalance;
use ESolution\LaravelAccounting\Repositories\AccountCategoryRepository;
use ESolution\LaravelAccounting\Support\AccountingConnectionResolver;
use ESolution\LaravelAccounting\Support\AccountingTableResolver;
use ESolution\LaravelAccounting\Support\Money;
use Illuminate\Support\Carbon;
use ESolution\LaravelAccounting\Support\AccountingCache;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class ClosingService
{
    /** source_type of year-end closing journals (and their reversals); excluded from P&L and cash flow. */
    public const CLOSING_SOURCE_TYPE = 'YEAR_END_CLOSING';

    public function __construct(
        protected AccountCategoryRepository $categories,
        protected AccountingTableResolver $tables
    ) {}

    protected function journalTable(): string
    {
        return $this->tables->table('journal_entries');
    }

    protected function journalDetailTable(): string
    {
        return $this->tables->table('journal_entry_details');
    }

    protected function journalTableRaw(): string
    {
        return $this->tables->connectionTable('journal_entries', $this->transactionConnection());
    }

    protected function journalDetailTableRaw(): string
    {
        return $this->tables->connectionTable('journal_entry_details', $this->transactionConnection());
    }

    protected function wrapTable(string $table): string
    {
        return DB::connection($this->transactionConnection())->getQueryGrammar()->wrapTable($table);
    }

    /**
     * Soft-close a month: regular postings are refused, users with accounting.permissions.periods.post_soft_closed
     * may still post (adjusting entries). No snapshots; closeMonth() later makes it a hard close.
     *
     * @throws PeriodStateException when the month is already soft-closed or closed
     */
    public function softCloseMonth($year, $month, $userId = null): FiscalPeriod
    {
        return DB::connection($this->transactionConnection())->transaction(function () use ($year, $month, $userId) {
            app(FiscalPeriodService::class)->ensureForDate(Carbon::create((int) $year, (int) $month, 1));
            $period = $this->lockPeriod($year, $month);

            if ($period->status() !== PeriodStatus::OPEN) {
                throw new PeriodStateException(Trans::get($period->is_closed ? 'messages.period_already_closed' : 'messages.period_already_soft_closed', ['period' => $this->label($year, $month)]));
            }

            $period->update(['soft_closed_at' => now(), 'soft_closed_by' => $userId === null ? null : (string) $userId]);

            event(new PeriodClosed($period, PeriodStatus::SOFT_CLOSED, $userId === null ? null : (string) $userId, AccountingTenancy::current()));
            $this->clearCache();

            return $period;
        });
    }

    /**
     * Status of every month of a fiscal year (created on demand), with the year's closing state.
     *
     * @return array{fiscal_year: int, year_closed: bool, periods: list<array<string, mixed>>}
     */
    public function periodStatuses(int $fiscalYear): array
    {
        [$start, $end] = $this->fiscalYearRange($fiscalYear);
        $periods = [];

        for ($month = $start->copy(); $month->lte($end); $month->addMonth()) {
            $period = app(FiscalPeriodService::class)->ensureForDate($month);
            $status = $period->status();
            $periods[] = [
                'year' => (int) $period->year,
                'month' => (int) $period->month,
                'start_date' => $period->start_date?->toDateString(),
                'end_date' => $period->end_date?->toDateString(),
                'status' => $status->value,
                'status_label' => $status->label(),
                'closed_at' => $period->closed_at?->toIso8601String(),
                'closed_by' => $period->closed_by,
                'soft_closed_at' => $period->soft_closed_at?->toIso8601String(),
                'soft_closed_by' => $period->soft_closed_by,
            ];
        }

        return [
            'fiscal_year' => $fiscalYear,
            'year_closed' => FiscalYearClosing::where('fiscal_year', $fiscalYear)->exists(),
            'periods' => $periods,
        ];
    }

    /**
     * Hard-close a month (tutup buku): snapshot every account's balance into acc_monthly_balances and refuse
     * all further postings. A soft-closed month can be closed.
     *
     * @throws PeriodStateException|UnbalancedJournalException
     */
    public function closeMonth($year, $month, $userId = null)
    {
        return DB::connection($this->transactionConnection())->transaction(function () use ($year, $month, $userId) {
            app(FiscalPeriodService::class)->ensureForDate(Carbon::create($year, $month, 1));

            // Row lock: postings into this period wait until the close commits.
            $period = $this->lockPeriod($year, $month);

            if ($period->is_closed) {
                throw new PeriodStateException(Trans::get('messages.period_already_closed', ['period' => $this->label($year, $month)]));
            }

            // 2. Validate journals are balanced
            $journalTable = $this->journalTable();
            $detailTable = $this->journalDetailTable();
            $journalTableWrapped = $this->wrapTable($this->journalTableRaw());
            $detailTableWrapped = $this->wrapTable($this->journalDetailTableRaw());
            // Sargable date range (whereYear/whereMonth would defeat the trx_date index).
            // Half-open range: correct where SQLite stores dates as "Y-m-d H:i:s" (see DateRange).
            $range = [$period->start_date->toDateString(), $period->end_date->copy()->addDay()->toDateString()];

            $db = DB::connection($this->transactionConnection());

            $totals = AccountingTenancy::scope($db->table($journalTable), $journalTable)
                ->join($detailTable, "{$journalTable}.id", '=', "{$detailTable}.journal_entry_id")
                ->where("{$journalTable}.trx_date", '>=', $range[0])->where("{$journalTable}.trx_date", '<', $range[1])
                ->whereIn("{$journalTable}.status", JournalStatus::ledgerValues())
                ->select(
                    DB::raw("SUM({$detailTableWrapped}.debit) as total_debit"),
                    DB::raw("SUM({$detailTableWrapped}.credit) as total_credit")
                )
                ->first();

            $totalDebit = Money::of($totals->total_debit ?? 0);
            $totalCredit = Money::of($totals->total_credit ?? 0);

            if (Money::cmp($totalDebit, $totalCredit) !== 0) {
                throw new UnbalancedJournalException(Trans::get('messages.period_unbalanced', ['period' => $this->label($year, $month), 'debit' => $totalDebit, 'credit' => $totalCredit]));
            }

            // 3. Get all accounts with their category types
            $accounts = Account::query()->get();
            $categoryTypes = $this->categories->allOrdered()->pluck('type', 'id');

            // 4. Opening balances: previous snapshot plus any posted lines since it
            //    (correct even when the previous month was never closed).
            $prevBalances = app(AccountBalanceService::class)
                ->getExactBalances($accounts->pluck('id')->map(fn ($id) => (string) $id)->all(), (int) $year, (int) $month)
                ->map(fn (array $balance) => $balance['opening_balance']);

            // 5. Get current month activity grouped by account
            $activities = AccountingTenancy::scope($db->table($journalTable), $journalTable)
                ->join($detailTable, "{$journalTable}.id", '=', "{$detailTable}.journal_entry_id")
                ->where("{$journalTable}.trx_date", '>=', $range[0])->where("{$journalTable}.trx_date", '<', $range[1])
                ->whereIn("{$journalTable}.status", JournalStatus::ledgerValues())
                ->groupBy("{$detailTable}.account_id")
                ->select(
                    "{$detailTable}.account_id",
                    DB::raw("SUM({$detailTableWrapped}.debit) as debit"),
                    DB::raw("SUM({$detailTableWrapped}.credit) as credit"),
                    DB::raw("COUNT(DISTINCT {$journalTableWrapped}.id) as journal_count")
                )
                ->get()
                ->keyBy('account_id');

            // 6. Calculate and Upsert Monthly Balances
            foreach ($accounts as $account) {
                $opening = Money::of($prevBalances[$account->id] ?? 0);
                $activity = $activities[$account->id] ?? (object) ['debit' => 0, 'credit' => 0, 'journal_count' => 0];

                $debit = Money::of($activity->debit ?? 0);
                $credit = Money::of($activity->credit ?? 0);

                // Determine normal balance from category type (accessor returns upper-case)
                $type = strtoupper((string) $categoryTypes->get($account->category_id, 'ASSET'));
                $isDebitNormal = in_array($type, ['ASSET', 'EXPENSE'], true);

                $ending = Money::applyMovement($opening, $debit, $credit, $isDebitNormal);

                MonthlyBalance::updateOrCreate(
                    [
                        'fiscal_year' => $year,
                        'fiscal_month' => $month,
                        'account_id' => $account->id,
                    ],
                    [
                        'opening_balance' => $opening,
                        'total_debit' => $debit,
                        'total_credit' => $credit,
                        'ending_balance' => $ending,
                        'journal_count' => $activity->journal_count ?? 0,
                        'closed_at' => now(),
                        'closed_by' => $userId === null ? null : (string) $userId,
                    ]
                );
            }

            // 7. Mark period as closed
            $period->update([
                'is_closed' => true,
                'closed_at' => now(),
                'closed_by' => $userId === null ? null : (string) $userId,
            ]);

            event(new PeriodClosed($period, PeriodStatus::CLOSED, $userId === null ? null : (string) $userId, AccountingTenancy::current()));
            $this->clearCache();

            return $period;
        });
    }

    /**
     * Close all open fiscal periods up to the current month.
     */
    public function closeThroughCurrentMonth($userId = null)
    {
        return DB::connection($this->transactionConnection())->transaction(function () use ($userId) {
            $periods = app(FiscalPeriodService::class)->ensureThroughCurrentMonth();

            $periods = $periods->filter(fn (FiscalPeriod $period) => ! $period->is_closed);

            if ($periods->isEmpty()) {
                return collect();
            }

            $closedPeriods = collect();

            foreach ($periods as $period) {
                $closedPeriods->push($this->closeMonth($period->year, $period->month, $userId));
            }

            return $closedPeriods;
        });
    }

    /**
     * Alias for closing all open periods up to the current month.
     */
    public function closeUntilCurrentMonth($userId = null)
    {
        return $this->closeThroughCurrentMonth($userId);
    }

    /**
     * Reopen a soft-closed or closed month (to open).
     *
     * @throws PeriodStateException|FiscalYearClosedException
     */
    public function reopenMonth($year, $month, $userId = null)
    {
        return DB::connection($this->transactionConnection())->transaction(function () use ($year, $month, $userId) {
            // Lock the period first; closeYear locks the same rows, so the year check below cannot race it.
            $period = $this->lockPeriod($year, $month);

            $fiscalYear = $this->fiscalYearOf(Carbon::create((int) $year, (int) $month, 1));
            if (FiscalYearClosing::where('fiscal_year', $fiscalYear)->lockForUpdate()->exists()) {
                throw new FiscalYearClosedException("Fiscal year {$fiscalYear} is closed. Reopen the year first.");
            }

            $previous = $period->status();

            if ($previous === PeriodStatus::OPEN) {
                throw new PeriodStateException(Trans::get('messages.period_not_closed', ['period' => $this->label($year, $month)]));
            }

            if ($previous === PeriodStatus::SOFT_CLOSED) {
                $period->update(['soft_closed_at' => null, 'soft_closed_by' => null]);

                event(new PeriodReopened($period, $previous, $userId === null ? null : (string) $userId, AccountingTenancy::current()));
                $this->clearCache();

                return $period;
            }

            // Check if any subsequent months are closed
            $subsequentClosed = FiscalPeriod::where(function ($query) use ($year, $month) {
                $query->where('year', '>', $year)
                    ->orWhere(function ($q) use ($year, $month) {
                        $q->where('year', $year)->where('month', '>', $month);
                    });
            })->where('is_closed', true)->exists();

            if ($subsequentClosed) {
                throw new PeriodStateException(Trans::get('messages.period_later_closed', ['period' => $this->label($year, $month)]));
            }

            $period->update([
                'is_closed' => false,
                'closed_at' => null,
                'closed_by' => null,
                'soft_closed_at' => null,
                'soft_closed_by' => null,
            ]);

            // Snapshots of this and later months are stale once postings are allowed again;
            // balances fall back to posted lines until the month is closed again.
            MonthlyBalance::query()
                ->where(function ($query) use ($year, $month) {
                    $query->where('fiscal_year', '>', $year)
                        ->orWhere(fn ($q) => $q->where('fiscal_year', $year)->where('fiscal_month', '>=', $month));
                })
                ->delete();

            event(new PeriodReopened($period, $previous, $userId === null ? null : (string) $userId, AccountingTenancy::current()));
            $this->clearCache();

            return $period;
        });
    }

    /**
     * Year-end close: requires all 12 months closed and earlier years with P&L closed.
     * Posts a YEAR_END_CLOSING journal on the last day of the fiscal year that
     * zeroes every revenue/expense balance into the retained-earnings account,
     * and folds it into that month's snapshot.
     */
    public function closeYear(int $fiscalYear, $userId = null): FiscalYearClosing
    {
        return DB::connection($this->transactionConnection())->transaction(function () use ($fiscalYear, $userId) {
            [$start, $end] = $this->fiscalYearRange($fiscalYear);

            if (FiscalYearClosing::where('fiscal_year', $fiscalYear)->lockForUpdate()->exists()) {
                throw new FiscalYearClosedException("Fiscal year {$fiscalYear} is already closed.");
            }

            for ($month = $start->copy(); $month->lte($end); $month->addMonth()) {
                $period = FiscalPeriod::where('year', $month->year)->where('month', $month->month)->lockForUpdate()->first();

                if (! $period || ! $period->is_closed) {
                    throw new FiscalYearNotClosableException("All 12 months of fiscal year {$fiscalYear} must be closed first.");
                }
            }

            $retainedEarnings = $this->retainedEarningsAccount();

            $types = $this->categories->allOrdered()->pluck('type', 'id')->map(fn ($type) => strtoupper((string) $type));
            $plAccounts = Account::query()->get()->filter(fn (Account $account) => in_array($types->get($account->category_id), ['REVENUE', 'EXPENSE'], true));
            $this->assertEarlierYearsClosed($fiscalYear, $start, $plAccounts->pluck('id')->map(fn ($id) => (string) $id)->all());
            $balances = app(AccountBalanceService::class)->getExactBalances($plAccounts->pluck('id')->map(fn ($id) => (string) $id)->all(), $end->year, $end->month);

            $lines = [];
            $profit = Money::of(0);
            foreach ($plAccounts as $account) {
                $balance = $balances->get((string) $account->id)['ending_balance'] ?? Money::of(0);
                if (Money::isZero($balance)) {
                    continue;
                }

                $isRevenue = $types->get($account->category_id) === 'REVENUE';
                $profit = $isRevenue ? Money::add($profit, $balance) : Money::sub($profit, $balance);
                // Post the opposite of the balance to zero it.
                $debitSide = $isRevenue === (Money::cmp($balance, '0') > 0);
                $lines[] = $this->line($account->id, $debitSide, $this->abs($balance), 'Year-end closing');
            }

            if (! Money::isZero($profit)) {
                $loss = Money::cmp($profit, '0') < 0;
                $summary = $this->incomeSummaryAccountId();
                if ($summary !== null) {
                    // Ikhtisar Laba Rugi: P&L closes into the summary, the summary into saldo laba (nets to zero).
                    $lines[] = $this->line($summary, $loss, $this->abs($profit), 'Year-end closing - income summary');
                    $lines[] = $this->line($summary, ! $loss, $this->abs($profit), 'Year-end closing - income summary');
                }
                $lines[] = $this->line($retainedEarnings->id, $loss, $this->abs($profit), 'Year-end closing - retained earnings');
            }

            $journal = $lines === []
                ? null
                : $this->postClosingJournal($end, $lines, "Year-end closing FY{$fiscalYear}", "FY{$fiscalYear}");

            try {
                $closing = FiscalYearClosing::create([
                    'fiscal_year' => $fiscalYear,
                    'journal_entry_id' => $journal?->id,
                    'closed_at' => now(),
                    'closed_by' => $userId === null ? null : (string) $userId,
                ]);
            } catch (UniqueConstraintViolationException) {
                // A concurrent close won the race; this transaction rolls back.
                throw new FiscalYearClosedException("Fiscal year {$fiscalYear} is already closed.");
            }

            event(new YearClosed($closing, AccountingTenancy::current()));
            $this->clearCache();

            return $closing;
        });
    }

    /**
     * Undo a year-end close by reversing its closing journal (same date). Months stay closed.
     */
    public function reopenYear(int $fiscalYear, $userId = null): ?JournalEntry
    {
        return DB::connection($this->transactionConnection())->transaction(function () use ($fiscalYear) {
            [, $end] = $this->fiscalYearRange($fiscalYear);

            $closing = FiscalYearClosing::where('fiscal_year', $fiscalYear)->lockForUpdate()->first();
            if (! $closing) {
                throw new FiscalYearNotClosableException("Fiscal year {$fiscalYear} is not closed.");
            }

            $reversal = null;
            if ($closing->journal_entry_id) {
                $original = JournalEntry::query()->lockForUpdate()->findOrFail($closing->journal_entry_id);
                // 4.x / pre-guard data: a closing journal already reversed elsewhere must not be reversed twice.
                if ($original->status === JournalStatus::REVERSED || JournalEntry::where('reversal_of_id', $original->id)->exists()) {
                    throw new JournalAlreadyReversedException;
                }
                $lines = JournalEntryDetail::where('journal_entry_id', $original->id)->get()
                    ->map(fn (JournalEntryDetail $d) => ['account_id' => $d->account_id, 'debit' => Money::of($d->credit), 'credit' => Money::of($d->debit), 'description' => $d->description])
                    ->all();

                $reversal = $this->postClosingJournal($original->trx_date, $lines, 'Reversal of '.$original->journal_no, $original->reference_no, $original);
                $original->update(['status' => JournalStatus::REVERSED, 'reversed_at' => now()]);
            }

            $closing->delete();
            event(new YearReopened($fiscalYear, $reversal, AccountingTenancy::current()));
            $this->clearCache();

            return $reversal;
        });
    }

    /** @return array{0: Carbon, 1: Carbon} first and last day of the fiscal year (labelled by its start year) */
    public function fiscalYearRange(int $fiscalYear): array
    {
        $start = Carbon::create($fiscalYear, $this->fiscalStartMonth(), 1)->startOfDay();

        return [$start, $start->copy()->addYear()->subDay()->startOfDay()];
    }

    protected function fiscalYearOf(Carbon $date): int
    {
        return $date->month >= $this->fiscalStartMonth() ? $date->year : $date->year - 1;
    }

    protected function fiscalStartMonth(): int
    {
        return min(12, max(1, (int) config('accounting.fiscal.start_month', 1)));
    }

    /**
     * Every earlier fiscal year with revenue/expense postings must be closed first,
     * otherwise its profit would be swept into this year's closing journal.
     */
    protected function assertEarlierYearsClosed(int $fiscalYear, Carbon $start, array $plAccountIds): void
    {
        $earliest = app(\ESolution\LaravelAccounting\Repositories\FiscalPeriodRepository::class)->resolveEarliestJournalDate();
        if (! $earliest || $plAccountIds === []) {
            return;
        }

        $closedYears = FiscalYearClosing::pluck('fiscal_year')->map(fn ($y) => (int) $y)->all();

        for ($year = $this->fiscalYearOf($earliest); $year < $fiscalYear; $year++) {
            if (in_array($year, $closedYears, true)) {
                continue;
            }

            [$yearStart, $yearEnd] = $this->fiscalYearRange($year);
            $activity = app(AccountBalanceService::class)
                ->loadJournalTotals($plAccountIds, $yearStart, $yearEnd->copy()->endOfDay(), [self::CLOSING_SOURCE_TYPE])
                ->contains(fn ($row) => ! Money::isZero(Money::of($row->total_debit ?? 0)) || ! Money::isZero(Money::of($row->total_credit ?? 0)));

            if ($activity) {
                throw new FiscalYearNotClosableException("Fiscal year {$year} has revenue or expense postings and must be closed first.");
            }
        }
    }

    /**
     * The saldo_laba role. Only a pure 4.x chart (no template accounts) falls back to the configured code (default
     * the 4.x seed's 3101); on a 5.0 chart 3101 is share capital, so an unmapped role fails instead.
     */
    protected function retainedEarningsAccount(): Account
    {
        $roleAccount = app(AccountRoleService::class)->resolve('saldo_laba');
        if ($roleAccount !== null) {
            $account = Account::find($roleAccount);
        } elseif (Account::query()->whereNotNull('template_key')->exists()) {
            throw new AccountingConfigurationException(__('accounting::messages.roles.unmapped', ['role' => 'saldo_laba']));
        } else {
            $code = (string) (config('accounting.closing.retained_earnings_account') ?? '3101');
            $account = $code !== '' ? Account::where('code', $code)->first() : null;
        }
        $type = $account ? strtoupper((string) $this->categories->findById($account->category_id)?->type) : null;

        if (! $account || $type !== 'EQUITY' || ! $account->status || ! $account->is_postable) {
            throw new AccountingConfigurationException('The retained earnings account (saldo_laba role, or accounting.closing.retained_earnings_account) must be an active, postable equity account.');
        }

        return $account;
    }

    /** Ikhtisar Laba Rugi account when accounting.closing.use_income_summary is on (role ikhtisar_laba_rugi). */
    protected function incomeSummaryAccountId(): ?string
    {
        if (! filter_var(config('accounting.closing.use_income_summary', false), FILTER_VALIDATE_BOOL)) {
            return null;
        }

        return app(AccountRoleService::class)->resolve('ikhtisar_laba_rugi')
            ?? throw new AccountingConfigurationException(__('accounting::messages.roles.unmapped', ['role' => 'ikhtisar_laba_rugi']));
    }

    /**
     * Post a YEAR_END_CLOSING journal into an already-closed month and fold it into
     * that month's snapshot (the period lock is bypassed on purpose).
     */
    protected function postClosingJournal(Carbon $date, array $lines, string $description, ?string $reference, ?JournalEntry $reversalOf = null): JournalEntry
    {
        $service = app(ServiceRepository::class)->findByCode(AccountingServiceCode::YEAR_END_CLOSING->value);

        $journal = JournalEntry::create([
            'journal_no' => app(JournalService::class)->nextJournalNo($date),
            'trx_date' => $date,
            'service_id' => $service?->id,
            'source_type' => self::CLOSING_SOURCE_TYPE,
            'reference_no' => $reference,
            'description' => $description,
            'status' => JournalStatus::DRAFT,
            'reversal_of_id' => $reversalOf?->id,
            'reversal_reason' => $reversalOf ? 'Fiscal year reopened' : null,
            'reversed_at' => $reversalOf ? now() : null,
            'is_reversal' => $reversalOf !== null,
        ]);

        foreach ($lines as $line) {
            JournalEntryDetail::create($line + ['journal_entry_id' => $journal->id]);
        }

        $userId = auth()->id();
        $journal->update(['status' => JournalStatus::POSTED, 'posted_at' => now(), 'posted_by' => $userId === null ? null : (string) $userId]);

        $types = $this->categories->allOrdered()->pluck('type', 'id')->map(fn ($type) => strtoupper((string) $type));
        $accounts = Account::query()->whereIn('id', array_column($lines, 'account_id'))->get()->keyBy('id');

        foreach ($lines as $line) {
            $snapshot = MonthlyBalance::firstOrNew([
                'fiscal_year' => $date->year,
                'fiscal_month' => $date->month,
                'account_id' => $line['account_id'],
            ]);

            $isDebitNormal = in_array($types->get($accounts->get($line['account_id'])?->category_id), ['ASSET', 'EXPENSE'], true);
            $snapshot->fill([
                'opening_balance' => Money::of($snapshot->opening_balance ?? 0),
                'total_debit' => Money::add(Money::of($snapshot->total_debit ?? 0), $line['debit']),
                'total_credit' => Money::add(Money::of($snapshot->total_credit ?? 0), $line['credit']),
                'ending_balance' => Money::applyMovement(Money::of($snapshot->ending_balance ?? 0), $line['debit'], $line['credit'], $isDebitNormal),
                'journal_count' => (int) $snapshot->journal_count + 1,
                'closed_at' => $snapshot->closed_at ?? now(),
            ])->save();

            // Later closed months carry this balance forward: shift their opening and ending.
            $delta = Money::applyMovement(Money::of(0), $line['debit'], $line['credit'], $isDebitNormal);
            MonthlyBalance::query()
                ->where('account_id', $line['account_id'])
                ->where(fn ($q) => $q->where('fiscal_year', '>', $date->year)->orWhere(fn ($q) => $q->where('fiscal_year', $date->year)->where('fiscal_month', '>', $date->month)))
                ->get()
                ->each(fn (MonthlyBalance $later) => $later->update([
                    'opening_balance' => Money::add(Money::of($later->opening_balance), $delta),
                    'ending_balance' => Money::add(Money::of($later->ending_balance), $delta),
                ]));
        }

        return $journal;
    }

    protected function line(string $accountId, bool $debit, string $amount, string $description): array
    {
        return [
            'account_id' => $accountId,
            'debit' => $debit ? $amount : Money::of(0),
            'credit' => $debit ? Money::of(0) : $amount,
            'description' => $description,
        ];
    }

    protected function abs(string $amount): string
    {
        return ltrim($amount, '-');
    }

    protected function transactionConnection(): ?string
    {
        return app(AccountingConnectionResolver::class)->resolveTransactionDataConnection();
    }

    protected function clearCache(): void
    {
        $tags = ['acc_journals'];
        $tenantId = $this->getTenantId();

        if ($tenantId) {
            $tags[] = 'acc_journals_tenant_'.$tenantId;
        }

        AccountingCache::flush($tags);
    }

    protected function getTenantId(): ?string
    {
        return AccountingTenancy::current();
    }

    protected function lockPeriod($year, $month): FiscalPeriod
    {
        $period = FiscalPeriod::where('year', $year)->where('month', $month)->lockForUpdate()->first();

        if (! $period) {
            throw new PeriodStateException(Trans::get('messages.period_not_found', ['period' => $this->label($year, $month)]));
        }

        return $period;
    }

    protected function label($year, $month): string
    {
        return sprintf('%04d-%02d', (int) $year, (int) $month);
    }
}
