<?php

namespace ESolution\LaravelAccounting\Services\Subledger;

use ESolution\LaravelAccounting\Contracts\ReconcilableAccountPolicy;
use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Events\BankReconciliationReopened;
use ESolution\LaravelAccounting\Exceptions\BankReconciliationReopenException;
use ESolution\LaravelAccounting\Exceptions\BankStatementLineException;
use ESolution\LaravelAccounting\Exceptions\SubledgerStateException;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\AuditLog;
use ESolution\LaravelAccounting\Models\FiscalPeriod;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Models\JournalEntryDetail;
use ESolution\LaravelAccounting\Models\Subledger\BankMatch;
use ESolution\LaravelAccounting\Models\Subledger\BankMatchLine;
use ESolution\LaravelAccounting\Models\Subledger\BankReconciliation;
use ESolution\LaravelAccounting\Models\Subledger\BankReconciliationReopenHistory;
use ESolution\LaravelAccounting\Models\Subledger\BankStatementLine;
use ESolution\LaravelAccounting\Services\AccountRoleService;
use ESolution\LaravelAccounting\Services\JournalService;
use ESolution\LaravelAccounting\Support\AccountingConnectionResolver;
use ESolution\LaravelAccounting\Support\AccountingTenancy;
use ESolution\LaravelAccounting\Support\Csv;
use ESolution\LaravelAccounting\Support\Money;
use ESolution\LaravelAccounting\Support\Subledger\BankStatementParser;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Rekonsiliasi bank (5.1 G5b, gap S4): sessions per bank/cash account x statement period, statement import (CSV
 * profiles, deduplicated by line hash), matching statement lines to posted bank-account journal lines (auto by
 * amount + date window + reference, manual 1:1 / 1:n / n:1), adjusting journals through roles, Laporan Rekonsiliasi
 * Bank, close (matches locked) and reopen of the latest closed session (5.3). Posted journal lines are only referenced, never changed.
 * Facade: Accounting::bankReconciliation().
 */
class BankReconciliationService
{
    /** @return list<string> account ids that can be reconciled (Contracts\ReconcilableAccountPolicy; default: roles or cash tag) */
    public function accounts(): array
    {
        return array_map('strval', app(ReconcilableAccountPolicy::class)->accountIds());
    }

    /** New session. $data: account_id, period_start, period_end, statement_closing_balance, statement_opening_balance?, notes? */
    public function create(array $data): BankReconciliation
    {
        $start = Csv::date($this->scalar($data['period_start'] ?? null));
        $end = Csv::date($this->scalar($data['period_end'] ?? null));
        $errors = [];
        if (! in_array((string) ($data['account_id'] ?? ''), $this->accounts(), true)) {
            $errors['account_id'][] = Trans::get('subledger.bank.account_invalid');
        }
        if ($start === null || $end === null || $end < $start) {
            $errors['period_end'][] = Trans::get('subledger.bank.period_invalid');
        }
        $closing = $this->money($data['statement_closing_balance'] ?? null, 'statement_closing_balance', $errors);
        $opening = ($data['statement_opening_balance'] ?? null) === null ? null : $this->money($data['statement_opening_balance'], 'statement_opening_balance', $errors);
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $this->transaction(function () use ($data, $start, $end, $closing, $opening) {
            $this->lockAccountSessions((string) $data['account_id']);
            if ($this->hasEarlierReopenedSession((string) $data['account_id'], (string) $start)) {
                throw new BankReconciliationReopenException(BankReconciliationReopenException::EARLIER_REOPENED, Trans::get('subledger.bank.earlier_reopened'));
            }
            $overlap = BankReconciliation::query()->where('account_id', (string) $data['account_id'])
                ->where('period_start', '<', Carbon::parse($end)->addDay()->toDateString())->where('period_end', '>=', $start)->lockForUpdate()->exists();
            if ($overlap) {
                throw new SubledgerStateException(Trans::get('subledger.bank.period_overlap'));
            }

            return BankReconciliation::create([
                'account_id' => (string) $data['account_id'],
                'period_start' => $start,
                'period_end' => $end,
                'statement_opening_balance' => $opening,
                'statement_closing_balance' => $closing,
                'status' => BankReconciliation::OPEN,
                'notes' => isset($data['notes']) ? mb_substr((string) $data['notes'], 0, 500) : null,
                'created_by' => $this->userKey(),
            ]);
        });
    }

    /** Import a statement CSV with a profile (name in config or array). */
    public function importFile(string $reconciliationId, string $path, string|array $profile = 'default', array $allowDuplicates = []): array
    {
        return $this->store($reconciliationId, BankStatementParser::parseFile($path, $profile), $allowDuplicates);
    }

    /**
     * Import already-structured lines: date (Y-m-d), amount (signed, '.' decimal: money in > 0) or debit + credit
     * (bank view: debit = money out), description?, reference?, balance?.
     */
    public function importLines(string $reconciliationId, array $lines, array $allowDuplicates = []): array
    {
        $signed = ['columns' => ['date' => 0, 'amount' => 0], 'date_format' => 'Y-m-d', 'decimal' => 'dot', 'amount' => 'signed'];
        $rows = [];
        foreach ($lines as $i => $line) { // caller keys kept: returned lines and errors use them
            $line = is_array($line) ? array_map(fn ($v) => is_scalar($v) ? (string) $v : '', $line) : [];
            $profile = ! isset($line['amount']) && (isset($line['debit']) || isset($line['credit']))
                ? ['columns' => ['date' => 0, 'debit' => 0, 'credit' => 0], 'amount' => 'debit_credit', 'debit_is_outflow' => true] + $signed
                : $signed;
            $rows += BankStatementParser::normalise([$i => $line], $profile);
        }

        return $this->store($reconciliationId, $rows, $allowDuplicates);
    }

    /** Auto-match: unmatched statement lines to unreconciled book lines with the same amount inside the date window, reference hits first. */
    public function autoMatch(string $reconciliationId): array
    {
        return $this->transaction(function () use ($reconciliationId) {
            $session = $this->openSession($reconciliationId);
            $window = max(0, (int) config('accounting.bank_reconciliation.match_window_days', 3));
            $statement = BankStatementLine::query()->where('reconciliation_id', $session->id)->whereNull('match_id')->orderBy('line_date')->orderBy('id')->get();
            $book = $this->bookLines($session, true)->groupBy('amount');

            $pairs = [];
            foreach ($statement as $line) {
                foreach ($book->get(Money::of($line->getRawOriginal('amount')), collect()) as $candidate) {
                    $gap = (int) abs($line->line_date->copy()->startOfDay()->diffInDays(Carbon::parse($candidate['trx_date']), false));
                    if ($gap <= $window) {
                        $pairs[] = [$this->referenceHit($line, $candidate) ? 0 : 1, $gap, $line->line_date->toDateString(), $candidate['trx_date'], $line, $candidate];
                    }
                }
            }
            usort($pairs, fn ($a, $b) => [$a[0], $a[1], $a[2], $a[3], $a[4]->id, $a[5]['id']] <=> [$b[0], $b[1], $b[2], $b[3], $b[4]->id, $b[5]['id']]);

            $usedStatement = $usedBook = [];
            $matches = [];
            foreach ($pairs as [, , , , $line, $candidate]) {
                if (isset($usedStatement[$line->id]) || isset($usedBook[$candidate['id']])) {
                    continue;
                }
                $usedStatement[$line->id] = $usedBook[$candidate['id']] = true;
                $matches[] = $this->writeMatch($session, collect([$line]), collect([$candidate]), 'auto');
            }

            return ['matched' => count($matches), 'matches' => $matches];
        });
    }

    /** Manual match (1:1, 1:n, n:1, n:n): the signed totals of both sides must be equal. */
    public function match(string $reconciliationId, array $statementLineIds, array $journalEntryDetailIds): BankMatch
    {
        return $this->transaction(function () use ($reconciliationId, $statementLineIds, $journalEntryDetailIds) {
            $session = $this->openSession($reconciliationId);
            $statementLineIds = array_values(array_unique(array_map('strval', $statementLineIds)));
            $journalEntryDetailIds = array_values(array_unique(array_map('strval', $journalEntryDetailIds)));
            if (count($statementLineIds) + count($journalEntryDetailIds) < 2) {
                throw ValidationException::withMessages(['statement_line_ids' => [Trans::get('subledger.bank.match_min_lines')]]);
            }

            $statement = BankStatementLine::query()->where('reconciliation_id', $session->id)->whereIn('id', $statementLineIds)->lockForUpdate()->get();
            if ($statement->count() !== count($statementLineIds)) {
                throw ValidationException::withMessages(['statement_line_ids' => [Trans::get('subledger.bank.statement_line_unknown')]]);
            }
            if ($statement->whereNotNull('match_id')->isNotEmpty()) {
                throw new SubledgerStateException(Trans::get('subledger.bank.already_matched'));
            }

            $book = $this->bookLines($session, false, $journalEntryDetailIds);
            if ($book->count() !== count($journalEntryDetailIds)) {
                throw ValidationException::withMessages(['journal_entry_detail_ids' => [Trans::get('subledger.bank.book_line_unknown')]]);
            }
            if ($book->where('reconciled', true)->isNotEmpty()) {
                throw new SubledgerStateException(Trans::get('subledger.bank.already_matched'));
            }

            $statementTotal = Money::sum($statement->map(fn ($l) => $l->getRawOriginal('amount')));
            $bookTotal = Money::sum($book->pluck('amount'));
            if (Money::cmp($statementTotal, $bookTotal) !== 0) {
                throw ValidationException::withMessages(['journal_entry_detail_ids' => [Trans::get('subledger.bank.match_unbalanced', ['statement' => $statementTotal, 'book' => $bookTotal])]]);
            }

            return $this->writeMatch($session, $statement, $book, 'manual');
        });
    }

    public function unmatch(string $reconciliationId, string $matchId): void
    {
        $this->transaction(function () use ($reconciliationId, $matchId) {
            $session = $this->openSession($reconciliationId);
            $match = BankMatch::query()->where('reconciliation_id', $session->id)->lockForUpdate()->findOrFail($matchId);
            BankStatementLine::query()->where('match_id', $match->id)->get()->each(fn (BankStatementLine $line) => $line->update(['match_id' => null]));
            BankMatchLine::query()->where('match_id', $match->id)->get()->each(fn (BankMatchLine $line) => $line->delete());
            $match->delete();
        });
    }

    /**
     * Adjusting journal for a statement line the books do not have yet (biaya administrasi bank, pendapatan bunga /
     * jasa giro, PPh final atas bunga): posted through the adjustment type's role (accounting.bank_reconciliation.
     * adjustments) against the bank account, on the statement date (period close applies), then matched.
     * $options: entity_id?, branch_id?, description?. Idempotent per statement line and attempt (5.4: a reversed adjustment starts a new attempt).
     */
    public function adjust(string $reconciliationId, string $statementLineId, string $type, array $options = []): JournalEntry
    {
        $config = config('accounting.bank_reconciliation.adjustments.'.$type);
        if (! is_array($config) || ! isset($config['role'])) {
            throw ValidationException::withMessages(['type' => [Trans::get('subledger.bank.adjustment_type_invalid')]]);
        }

        return $this->transaction(function () use ($reconciliationId, $statementLineId, $type, $config, $options) {
            $session = $this->openSession($reconciliationId);
            $line = BankStatementLine::query()->where('reconciliation_id', $session->id)->lockForUpdate()->findOrFail($statementLineId);
            if ($line->match_id !== null || $this->hasLiveAdjustment($line)) {
                throw new SubledgerStateException(Trans::get('subledger.bank.already_matched'));
            }
            // 5.4: one key per attempt, so a fresh adjustment after a reversed one posts; a retry of the same attempt stays idempotent.
            $attempt = JournalEntry::query()->where('source_type', 'bank_reconciliation')->where('source_id', $line->id)
                ->where('status', JournalStatus::REVERSED->value)->count();
            $amount = Money::of($line->getRawOriginal('amount'));
            $in = Money::cmp($amount, '0') > 0;
            if ($in !== (($config['direction'] ?? 'out') === 'in')) {
                throw ValidationException::withMessages(['type' => [Trans::get('subledger.bank.adjustment_direction')]]);
            }

            $context = array_filter(['entity_id' => $options['entity_id'] ?? null, 'branch_id' => $options['branch_id'] ?? null], fn ($v) => $v !== null && $v !== '');
            $contra = app(AccountRoleService::class)->resolveOrFail((string) $config['role'], $context);
            $absolute = $in ? $amount : Money::sub('0', $amount);
            $journal = app(JournalService::class)->journalManual($context + [
                'trx_date' => $line->line_date->toDateString(),
                'source_type' => 'bank_reconciliation',
                'source_id' => $line->id,
                'reference_no' => $line->reference,
                'idempotency_key' => 'bank-reconciliation:'.$line->id.($attempt > 0 ? ':'.($attempt + 1) : ''),
                'description' => isset($options['description']) && $options['description'] !== ''
                    ? mb_substr((string) $options['description'], 0, 255)
                    : Trans::persisted('subledger.bank.adjustment_description', ['type' => Trans::persisted('subledger.bank.adjustments.'.$type), 'date' => $line->line_date->toDateString()]),
                'details' => [
                    ['account_id' => $session->account_id, 'type' => $in ? 'D' : 'K', 'amount' => $absolute],
                    ['account_id' => $contra, 'type' => $in ? 'K' : 'D', 'amount' => $absolute],
                ],
            ]);

            $line->update(['journal_entry_id' => $journal->id]);
            if ($journal->fresh()?->status === JournalStatus::POSTED) {
                $bankLine = JournalEntryDetail::query()->where('journal_entry_id', $journal->id)->where('account_id', $session->account_id)->value('id');
                $this->writeMatch($session, collect([$line]), $this->bookLines($session, false, [(string) $bankLine]), 'adjustment');
            }

            return $journal;
        });
    }

    /** Close a session whose difference is zero: the report is frozen and its matches can no longer change. */
    public function close(string $reconciliationId): BankReconciliation
    {
        return $this->transaction(function () use ($reconciliationId) {
            $session = $this->openSession($reconciliationId);
            $report = $this->report($session->id);
            if (! Money::isZero($report['difference'])) {
                throw new SubledgerStateException(Trans::get('subledger.bank.difference_not_zero', ['difference' => $report['difference']]));
            }
            $session->update([
                'status' => BankReconciliation::CLOSED,
                'closed_at' => now(),
                'closed_by' => $this->userKey(),
                'report_snapshot' => ['status' => BankReconciliation::CLOSED] + $report,
            ]);

            return $session;
        });
    }

    /**
     * Reopen the latest closed session of its account (5.3): back to open with its matches kept; the frozen report,
     * closed_at/closed_by, who, when and why go to acc_bank_reconciliation_reopen_histories. Refused (409, codes in
     * BankReconciliationReopenException) when the session is not closed, a later session of the account exists, or
     * its period end lies in a closed fiscal month. $reason is required (max 1000): a closed report may already have
     * been handed to the auditor. $userId defaults to the acting user.
     */
    public function reopen(string $reconciliationId, ?string $reason, $userId = null): BankReconciliation
    {
        $reason = trim((string) $reason);
        if ($reason === '' || mb_strlen($reason) > 1000) {
            throw ValidationException::withMessages(['reason' => [Trans::get('subledger.bank.reopen_reason_required')]]);
        }
        $userId = $userId === null ? $this->userKey() : (string) $userId;
        if ($userId !== null && mb_strlen($userId) > 64) { // reopened_by is string(64)
            throw ValidationException::withMessages(['user_id' => [Trans::get('subledger.bank.user_invalid')]]);
        }

        return $this->transaction(function () use ($reconciliationId, $reason, $userId) {
            $this->lockAccountSessions((string) BankReconciliation::query()->findOrFail($reconciliationId)->account_id);
            // Locking reads from here on: MySQL's plain reads would use the snapshot taken before the lock wait.
            $session = BankReconciliation::query()->lockForUpdate()->findOrFail($reconciliationId);
            if ($session->status !== BankReconciliation::CLOSED) {
                throw new BankReconciliationReopenException(BankReconciliationReopenException::NOT_CLOSED, Trans::get('subledger.bank.reopen_not_closed'));
            }
            $later = BankReconciliation::query()->where('account_id', $session->account_id)->whereKeyNot($session->id)
                ->where('period_start', '>', $session->period_end->toDateString())->lockForUpdate()->exists();
            if ($later) {
                throw new BankReconciliationReopenException(BankReconciliationReopenException::NOT_LATEST, Trans::get('subledger.bank.reopen_not_latest'));
            }
            // Locks the month row closeMonth() locks too, so a concurrent month close cannot slip in between.
            $end = $session->period_end;
            if (FiscalPeriod::query()->where('year', $end->year)->where('month', $end->month)->lockForUpdate()->first()?->is_closed) {
                throw new BankReconciliationReopenException(BankReconciliationReopenException::PERIOD_CLOSED, Trans::get('subledger.bank.reopen_period_closed', ['period' => $end->format('m/Y')]));
            }

            $history = new BankReconciliationReopenHistory;
            // The frozen report would be lost without its history row: refuse instead of reopening unrecorded.
            if (! Schema::connection($history->getConnectionName())->hasTable($history->getTable())) {
                throw new SubledgerStateException(Trans::get('subledger.errors.not_migrated'));
            }
            $history = BankReconciliationReopenHistory::create([
                'reconciliation_id' => $session->id,
                'account_id' => $session->account_id,
                'period_start' => $session->period_start->toDateString(),
                'period_end' => $end->toDateString(),
                'closed_at' => $session->closed_at,
                'closed_by' => $session->getAttribute('closed_by'),
                'reopened_at' => now(),
                'reopened_by' => $userId,
                'reason' => $reason,
                'report_snapshot' => $session->report_snapshot,
            ]);
            $session->update(['status' => BankReconciliation::OPEN, 'closed_at' => null, 'closed_by' => null, 'report_snapshot' => null]);

            event(new BankReconciliationReopened($session, $history, $userId, AccountingTenancy::current()));

            return $session;
        });
    }

    /**
     * Reopen history of a session (newest first).
     *
     * @return Collection<int, BankReconciliationReopenHistory>
     */
    public function reopenHistory(string $reconciliationId): Collection
    {
        return BankReconciliationReopenHistory::query()->where('reconciliation_id', $reconciliationId)
            ->orderByDesc('reopened_at')->orderByDesc('created_at')->get();
    }

    /**
     * Correct an unmatched statement line of an open session (5.4): any of date (Y-m-d, inside the period), description
     * (max 500), amount (signed, non-zero), reference (max 100) and balance (running balance, null clears). The dedupe
     * hash is recomputed as if the corrected line were imported (next free occurrence number), so re-importing the
     * corrected row is caught as a duplicate; the first import hash stays in original_hash, so re-importing the
     * original row is still skipped. 409 BankStatementLineException: session closed, line matched (unmatch first) or
     * adjusted by a journal that is not reversed. Audited (who/when).
     */
    public function updateLine(string $reconciliationId, string $lineId, array $data): BankStatementLine
    {
        return $this->transaction(function () use ($reconciliationId, $lineId, $data) {
            [$session, $line] = $this->editableLine($reconciliationId, $lineId);
            $row = [
                'date' => $line->line_date->toDateString(),
                'description' => $line->description,
                'reference' => $line->reference,
                'amount' => Money::of($line->getRawOriginal('amount')),
                'balance' => $line->getRawOriginal('balance') === null ? null : Money::of($line->getRawOriginal('balance')),
            ];
            $errors = [];
            if (array_key_exists('date', $data)) {
                $row['date'] = (string) Csv::date($this->scalar($data['date']));
                if ($row['date'] < $session->period_start->toDateString() || $row['date'] > $session->period_end->toDateString()) {
                    $errors['date'][] = Trans::get('subledger.bank.line_date_invalid');
                }
            }
            if (array_key_exists('balance', $data)) {
                $row['balance'] = $data['balance'] === null ? null : $this->money($data['balance'], 'balance', $errors);
            }
            if (array_key_exists('amount', $data)) {
                $row['amount'] = $this->money($data['amount'], 'amount', $errors);
                if (! isset($errors['amount']) && Money::isZero($row['amount'])) {
                    $errors['amount'][] = Trans::get('subledger.bank.line_amount_zero');
                }
            }
            foreach (['description' => 500, 'reference' => 100] as $field => $max) {
                if (array_key_exists($field, $data)) {
                    $value = $data[$field] === null ? null : $this->scalar($data[$field]);
                    $value = $value === null || trim($value) === '' ? null : trim($value);
                    if ($value !== null && mb_strlen($value) > $max) {
                        $errors[$field][] = Trans::get('subledger.bank.line_text_too_long', ['max' => $max]);
                    }
                    $row[$field] = $value;
                }
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            $tombstones = $this->hasOriginalHash();
            $tuple = $this->hashTuple($session->account_id, $row);
            for ($occurrence = 1; ; $occurrence++) {
                $hash = hash('sha256', json_encode([...$tuple, $occurrence]));
                if (! $this->hashTaken($session->account_id, $hash, $tombstones, $line->id)) {
                    break;
                }
            }

            $before = $line->getRawOriginal();
            $values = ['line_date' => $row['date'], 'description' => $row['description'], 'reference' => $row['reference'], 'amount' => $row['amount'], 'balance' => $row['balance'], 'line_hash' => $hash];
            if ($tombstones && $line->getRawOriginal('original_hash') === null && $hash !== $line->getRawOriginal('line_hash')) {
                $values['original_hash'] = $line->getRawOriginal('line_hash'); // first import hash: later re-imports of that row stay skipped
            }
            if ($line->journal_entry_id !== null) {
                $values['journal_entry_id'] = null; // its adjusting journal was reversed (editableLine): no adjustment left
            }
            $line->forceFill($values)->save();
            // Statement lines are not Audited (imports would write one row per line): corrections are logged here.
            $after = array_diff_key($line->getChanges(), ['updated_at' => true]);
            if ($after !== []) {
                AuditLog::record($line, 'updated', array_intersect_key($before, $after), $after);
            }

            return $line;
        });
    }

    /** Delete an unmatched statement line of an open session (5.4); same refusals as updateLine(). Audited. */
    public function deleteLine(string $reconciliationId, string $lineId): void
    {
        $this->transaction(function () use ($reconciliationId, $lineId) {
            [, $line] = $this->editableLine($reconciliationId, $lineId);
            $line->delete();
            AuditLog::record($line, 'deleted', array_diff_key($line->getRawOriginal(), ['created_at' => true, 'updated_at' => true]), null);
        });
    }

    /**
     * Change saldo menurut bank of an open session (5.4): statement_closing_balance and/or statement_opening_balance
     * (null clears the opening balance). 409 ACCOUNTING_BANK_RECONCILIATION_CLOSED on a closed session. Audited.
     */
    public function updateStatementBalance(string $reconciliationId, array $data): BankReconciliation
    {
        $values = [];
        $errors = [];
        if (array_key_exists('statement_closing_balance', $data)) {
            $values['statement_closing_balance'] = $this->money($data['statement_closing_balance'], 'statement_closing_balance', $errors);
        }
        if (array_key_exists('statement_opening_balance', $data)) {
            $values['statement_opening_balance'] = $data['statement_opening_balance'] === null ? null : $this->money($data['statement_opening_balance'], 'statement_opening_balance', $errors);
        }
        if ($values === []) {
            $errors['statement_closing_balance'][] = Trans::get('subledger.errors.amount_invalid');
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $this->transaction(function () use ($reconciliationId, $values) {
            $session = $this->editableSession($reconciliationId);
            $session->update($values);

            return $session;
        });
    }

    /**
     * Laporan Rekonsiliasi Bank: saldo menurut bank + setoran dalam perjalanan - pembayaran (cek/transfer) beredar =
     * saldo bank setelah penyesuaian; saldo menurut buku + penerimaan / - pengeluaran di bank yang belum dicatat =
     * saldo buku setelah penyesuaian; selisih = 0 when reconciled. Closed sessions return their frozen snapshot.
     */
    public function report(string $reconciliationId): array
    {
        $session = BankReconciliation::query()->findOrFail($reconciliationId);
        if ($session->status === BankReconciliation::CLOSED && is_array($session->report_snapshot)) {
            return $session->report_snapshot;
        }

        $outstanding = $this->bookLines($session, true, null, true);
        $unmatched = BankStatementLine::query()->where('reconciliation_id', $session->id)->whereNull('match_id')->orderBy('line_date')->orderBy('id')->get();
        $positive = fn (Collection $amounts) => Money::sum($amounts->filter(fn ($a) => Money::cmp((string) $a, '0') > 0));
        $negative = fn (Collection $amounts) => Money::sub('0', Money::sum($amounts->filter(fn ($a) => Money::cmp((string) $a, '0') < 0)));

        $statementBalance = Money::of($session->getRawOriginal('statement_closing_balance'));
        $inTransit = $positive($outstanding->pluck('amount'));
        $outstandingPayments = $negative($outstanding->pluck('amount'));
        $adjustedBank = Money::sub(Money::add($statementBalance, $inTransit), $outstandingPayments);

        $unmatchedAmounts = $unmatched->map(fn ($l) => Money::of($l->getRawOriginal('amount')));
        $bookBalance = $this->bookBalance($session);
        $unrecordedCredits = $positive($unmatchedAmounts);
        $unrecordedDebits = $negative($unmatchedAmounts);
        $adjustedBook = Money::sub(Money::add($bookBalance, $unrecordedCredits), $unrecordedDebits);

        $account = Account::query()->find($session->account_id);

        return [
            'report' => 'bank_reconciliation',
            'title' => Trans::get('subledger.titles.bank_reconciliation'),
            'id' => $session->id,
            'account' => ['id' => $session->account_id, 'code' => $account?->code, 'name' => $account?->name],
            'period_start' => $session->period_start->toDateString(),
            'period_end' => $session->period_end->toDateString(),
            'status' => $session->status,
            'statement_balance' => $statementBalance,
            'deposits_in_transit' => $inTransit,
            'outstanding_payments' => $outstandingPayments,
            'adjusted_bank_balance' => $adjustedBank,
            'book_balance' => $bookBalance,
            'unrecorded_credits' => $unrecordedCredits,
            'unrecorded_debits' => $unrecordedDebits,
            'adjusted_book_balance' => $adjustedBook,
            'difference' => Money::sub($adjustedBank, $adjustedBook),
            'matched_count' => BankMatch::query()->where('reconciliation_id', $session->id)->count(),
            'outstanding_book_lines' => $outstanding->map(fn ($l) => array_diff_key($l, ['reconciled' => true]))->values()->all(),
            'unmatched_statement_lines' => $unmatched->map(fn (BankStatementLine $l) => [
                'id' => $l->id, 'line_date' => $l->line_date->toDateString(), 'description' => $l->description,
                'reference' => $l->reference, 'amount' => Money::of($l->getRawOriginal('amount')),
            ])->all(),
        ];
    }

    /**
     * Posted lines of the session's account dated on/before period_end: id, journal_entry_id, journal_no, trx_date,
     * description, reference_no, amount (debit - credit), reconciled. $unreconciledOnly drops matched lines;
     * $asOfSession counts only matches of sessions ending on/before this one and starts at the account's first
     * session (earlier lines are taken as reconciled at cut-over).
     *
     * @return Collection<int, mixed> rows: id, journal_entry_id, journal_no, trx_date, description, reference_no, amount, reconciled
     */
    public function bookLines(BankReconciliation $session, bool $unreconciledOnly, ?array $ids = null, bool $asOfSession = false): Collection
    {
        $headers = (new JournalEntry)->getTable();
        $lines = (new JournalEntryDetail)->getTable();
        $matchLines = (new BankMatchLine)->getTable();
        $sessions = (new BankReconciliation)->getTable();

        $reconciled = BankMatchLine::query()->select($matchLines.'.journal_entry_detail_id');
        if ($asOfSession) {
            $reconciled->join($sessions, $sessions.'.id', '=', $matchLines.'.reconciliation_id')
                ->where($sessions.'.period_end', '<', $session->period_end->copy()->addDay()->toDateString());
        }

        $query = JournalEntryDetail::query()->join($headers, $headers.'.id', '=', $lines.'.journal_entry_id')
            ->where($lines.'.account_id', $session->account_id)
            ->whereIn($headers.'.status', JournalStatus::ledgerValues())
            ->where($headers.'.trx_date', '<', $session->period_end->copy()->addDay()->toDateString())
            ->when($ids !== null, fn ($q) => $q->whereIn($lines.'.id', $ids))
            ->orderBy($headers.'.trx_date')->orderBy($lines.'.id')
            ->select([$lines.'.id', $lines.'.journal_entry_id', $lines.'.debit', $lines.'.credit', $lines.'.description', $headers.'.journal_no', $headers.'.trx_date', $headers.'.reference_no']);
        if ($asOfSession) {
            $cutover = BankReconciliation::query()->where('account_id', $session->account_id)->min('period_start');
            $query->where($headers.'.trx_date', '>=', Carbon::parse($cutover)->toDateString());
        }

        $reconciledIds = array_flip($reconciled->whereIn($matchLines.'.journal_entry_detail_id', (clone $query)->reorder()->select($lines.'.id'))->pluck('journal_entry_detail_id')->map(fn ($id) => (string) $id)->all());

        return $query->toBase()->get()
            ->map(fn ($row) => [
                'id' => (string) $row->id,
                'journal_entry_id' => (string) $row->journal_entry_id,
                'journal_no' => $row->journal_no,
                'trx_date' => Carbon::parse($row->trx_date)->toDateString(),
                'description' => $row->description,
                'reference_no' => $row->reference_no,
                'amount' => Money::sub(Money::of($row->debit ?? 0), Money::of($row->credit ?? 0)),
                'reconciled' => isset($reconciledIds[(string) $row->id]),
            ])
            ->when($unreconciledOnly, fn ($c) => $c->reject(fn ($l) => $l['reconciled']))
            ->values();
    }

    // ------------------------------------------------------------------ internals

    /** @param array<int, array{date: string, description: ?string, reference: ?string, amount: string, balance: ?string}> $rows */
    protected function store(string $reconciliationId, array $rows, array $allowDuplicates = []): array
    {
        $allow = array_map(fn ($line) => (string) $line, $allowDuplicates);

        return $this->transaction(function () use ($reconciliationId, $rows, $allow) {
            $session = $this->openSession($reconciliationId);
            $start = $session->period_start->toDateString();
            $end = $session->period_end->toDateString();
            $errors = [];
            foreach ($rows as $line => $row) {
                if ($row['date'] < $start || $row['date'] > $end) {
                    $errors["rows.{$line}"][] = Trans::get('subledger.bank.line_outside_period', ['line' => $line, 'date' => $row['date']]);
                }
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            $tombstones = $this->hasOriginalHash();
            $occurrences = [];
            $imported = [];
            $duplicates = 0;
            $possible = [];
            foreach ($rows as $line => $row) {
                $tuple = $this->hashTuple($session->account_id, $row);
                $key = json_encode($tuple);
                $occurrences[$key] = ($occurrences[$key] ?? 0) + 1;
                // Identical lines in one file (two equal fees on a day) stay distinct by their occurrence number.
                $hash = hash('sha256', json_encode([...$tuple, $occurrences[$key]]));
                if ($this->hashTaken($session->account_id, $hash, $tombstones)) {
                    if (in_array((string) $line, $allow, true)) {
                        // Confirmed new transaction that looks like an earlier one: its own hash.
                        $hash = hash('sha256', json_encode([...$tuple, $occurrences[$key], (string) \Illuminate\Support\Str::uuid()]));
                    } elseif ($row['balance'] !== null) {
                        $duplicates++; // same running balance too: certainly the same line

                        continue;
                    } else {
                        // Without a running balance the match is only probable: skipped, but reported for review.
                        $possible[] = ['line' => $line, 'date' => $row['date'], 'amount' => $row['amount'], 'description' => $row['description'],
                            'reference' => $row['reference'], 'message' => Trans::get('subledger.bank.possible_duplicate')];

                        continue;
                    }
                }
                $imported[$line] = BankStatementLine::create([
                    'reconciliation_id' => $session->id,
                    'account_id' => $session->account_id,
                    'line_date' => $row['date'],
                    'description' => $row['description'],
                    'reference' => $row['reference'],
                    'amount' => $row['amount'],
                    'balance' => $row['balance'],
                    'line_hash' => $hash,
                ]);
            }

            // lines keyed by file line / input index, so callers map their rows by key, never by position.
            return ['imported' => count($imported), 'duplicates' => $duplicates + count($possible), 'possible_duplicates' => $possible, 'lines' => $imported];
        });
    }

    /**
     * @param  Collection<int, BankStatementLine>  $statement
     * @param  Collection<int, mixed>  $book  bookLines() rows
     */
    protected function writeMatch(BankReconciliation $session, Collection $statement, Collection $book, string $method): BankMatch
    {
        $total = $statement->isNotEmpty() ? Money::sum($statement->map(fn ($l) => $l->getRawOriginal('amount'))) : Money::sum($book->pluck('amount'));
        $match = BankMatch::create([
            'reconciliation_id' => $session->id,
            'account_id' => $session->account_id,
            'method' => $method,
            'amount' => $total,
            'created_by' => $this->userKey(),
        ]);
        foreach ($statement as $line) {
            $line->update(['match_id' => $match->id]);
        }
        foreach ($book as $line) {
            try {
                BankMatchLine::create(['match_id' => $match->id, 'reconciliation_id' => $session->id, 'journal_entry_detail_id' => $line['id'], 'amount' => $line['amount']]);
            } catch (UniqueConstraintViolationException) {
                // A concurrent match took the book line first (unique per tenant): 409, the caller's transaction rolls back.
                throw new SubledgerStateException(Trans::get('subledger.bank.already_matched'));
            }
        }

        return $match->load(['statementLines', 'bookLines']);
    }

    /** Book balance of the account at period end (all posted lines, every entity/branch). */
    protected function bookBalance(BankReconciliation $session): string
    {
        $headers = (new JournalEntry)->getTable();
        $lines = (new JournalEntryDetail)->getTable();
        $query = JournalEntryDetail::query();
        $col = fn (string $column) => $query->getGrammar()->wrap($lines.'.'.$column); // applies the connection prefix
        $row = $query->join($headers, $headers.'.id', '=', $lines.'.journal_entry_id')
            ->where($lines.'.account_id', $session->account_id)->whereIn($headers.'.status', JournalStatus::ledgerValues())
            ->where($headers.'.trx_date', '<', $session->period_end->copy()->addDay()->toDateString())
            ->selectRaw("SUM({$col('debit')}) as debit, SUM({$col('credit')}) as credit")->toBase()->first();

        return Money::sub(Money::of($row->debit ?? 0), Money::of($row->credit ?? 0));
    }

    /** The statement line's reference or description contains the journal's reference_no or journal_no. */
    protected function referenceHit(BankStatementLine $line, array $candidate): bool
    {
        $haystack = mb_strtolower($line->reference.' '.$line->description);
        foreach ([$candidate['reference_no'], $candidate['journal_no']] as $needle) {
            if (is_string($needle) && mb_strlen(trim($needle)) >= 3 && str_contains($haystack, mb_strtolower(trim($needle)))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Serialises create() and reopen() per account: both lock every session row of the account first (the sessions
     * live on the transaction connection; the account row may be on the master connection, where a lock would not
     * hold for this transaction). Locking reads see the latest committed rows, so a concurrent create/reopen is seen.
     */
    protected function lockAccountSessions(string $accountId): void
    {
        BankReconciliation::query()->where('account_id', $accountId)->orderBy('id')->lockForUpdate()->get(['id']);
    }

    /** An open session of the account ending before $start that was reopened: the account's history is being corrected. */
    protected function hasEarlierReopenedSession(string $accountId, string $start): bool
    {
        $history = new BankReconciliationReopenHistory;
        if (! Schema::connection($history->getConnectionName())->hasTable($history->getTable())) {
            return false; // nothing can have been reopened without the table
        }

        return BankReconciliation::query()->where('account_id', $accountId)->where('status', BankReconciliation::OPEN)
            ->where('period_end', '<', $start)
            ->whereIn('id', BankReconciliationReopenHistory::query()->select('reconciliation_id'))->lockForUpdate()->exists();
    }

    /** Session row for a 5.4 correction: locked, open (409 ACCOUNTING_BANK_RECONCILIATION_CLOSED otherwise). */
    protected function editableSession(string $id): BankReconciliation
    {
        $session = BankReconciliation::query()->lockForUpdate()->findOrFail($id);
        if ($session->status !== BankReconciliation::OPEN) {
            throw new BankStatementLineException(BankStatementLineException::SESSION_CLOSED, Trans::get('subledger.bank.closed'));
        }

        return $session;
    }

    /** @return array{0: BankReconciliation, 1: BankStatementLine} open session and its unmatched, unadjusted line (locked) */
    protected function editableLine(string $reconciliationId, string $lineId): array
    {
        $session = $this->editableSession($reconciliationId);
        $line = BankStatementLine::query()->where('reconciliation_id', $session->id)->lockForUpdate()->findOrFail($lineId);
        if ($line->match_id !== null) {
            throw new BankStatementLineException(BankStatementLineException::LINE_MATCHED, Trans::get('subledger.bank.line_matched'));
        }
        if ($this->hasLiveAdjustment($line)) {
            throw new BankStatementLineException(BankStatementLineException::LINE_ADJUSTED, Trans::get('subledger.bank.line_adjusted'));
        }

        return [$session, $line];
    }

    /** A line of the account already carries $hash, as its current hash or (5.4) as the import hash of a corrected line. */
    protected function hashTaken(string $accountId, string $hash, bool $tombstones, ?string $exceptId = null): bool
    {
        return BankStatementLine::query()->where('account_id', $accountId)
            ->where(fn ($q) => $tombstones ? $q->where('line_hash', $hash)->orWhere('original_hash', $hash) : $q->where('line_hash', $hash))
            ->when($exceptId !== null, fn ($q) => $q->whereKeyNot($exceptId))->exists();
    }

    /** original_hash exists (5.4 migration); without it corrections simply do not keep a tombstone. */
    protected function hasOriginalHash(): bool
    {
        $line = new BankStatementLine;

        return Schema::connection($line->getConnectionName())->hasColumn($line->getTable(), 'original_hash');
    }

    /** The line's adjusting journal still counts: a reversed (or deleted draft) one no longer adjusts anything. */
    protected function hasLiveAdjustment(BankStatementLine $line): bool
    {
        $journal = $line->journal_entry_id === null ? null : JournalEntry::query()->find($line->journal_entry_id);

        return $journal !== null && $journal->status !== JournalStatus::REVERSED;
    }

    /** Dedupe tuple of a statement line (the hash adds the occurrence number). */
    protected function hashTuple(string $accountId, array $row): array
    {
        return [$accountId, $row['date'], $row['amount'], mb_strtolower((string) $row['description']), (string) $row['reference'], (string) $row['balance']];
    }

    protected function openSession(string $id): BankReconciliation
    {
        $session = BankReconciliation::query()->lockForUpdate()->findOrFail($id);
        if ($session->status !== BankReconciliation::OPEN) {
            throw new SubledgerStateException(Trans::get('subledger.bank.closed'));
        }

        return $session;
    }

    protected function money(mixed $value, string $field, array &$errors): string
    {
        try {
            return Money::of(is_string($value) || is_int($value) || is_float($value) ? $value : '');
        } catch (\InvalidArgumentException) {
            $errors[$field][] = Trans::get('subledger.errors.amount_invalid');

            return '0';
        }
    }

    protected function scalar(mixed $value): ?string
    {
        return is_scalar($value) ? (string) $value : null;
    }

    protected function userKey(): ?string
    {
        return \ESolution\LaravelAccounting\Support\ActingUser::key();
    }

    protected function transaction(\Closure $callback): mixed
    {
        return DB::connection(app(AccountingConnectionResolver::class)->resolveTransactionDataConnection())->transaction($callback);
    }
}
