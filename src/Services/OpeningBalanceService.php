<?php

namespace ESolution\LaravelAccounting\Services;

use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Enums\PeriodStatus;
use ESolution\LaravelAccounting\Enums\ReversalDate;
use ESolution\LaravelAccounting\Exceptions\OpeningBalanceConflictException;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\FiscalPeriod;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Support\AccountingConnectionResolver;
use ESolution\LaravelAccounting\Support\Csv;
use ESolution\LaravelAccounting\Support\Money;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Opening balances (saldo awal) at a cut-over date: one OPENING_BALANCE journal per entity / branch / date.
 *
 * Idempotent: the same lines again return the posted journal (status "unchanged"); different lines are refused
 * (OpeningBalanceConflictException, 409) unless `replace`, which reverses the posted one on its own date and
 * posts the new lines. An unbalanced input is refused, or its difference goes to the account role named in
 * accounting.opening_balance.difference_role (e.g. ekuitas_saldo_awal). Errors name the input line.
 */
class OpeningBalanceService
{
    public const SOURCE_TYPE = 'OPENING_BALANCE';

    public const LINE_DIMENSIONS = ['project_id', 'cost_center_id', 'counterparty_type', 'counterparty_id'];

    /** Lines of a CSV file (columns account_code, debit, credit, optional description + line dimensions). */
    public static function linesFromCsv(string $path): array
    {
        $lines = [];
        foreach (Csv::read($path, ['account_code', 'debit', 'credit']) as $number => $row) {
            $lines[] = ['line' => $number] + $row;
        }

        return $lines;
    }

    /**
     * @param  list<array{line?: int, account_code?: string, debit?: mixed, credit?: mixed}>  $lines  `line` = number shown in errors
     * @param  array{entity_id?: ?string, branch_id?: ?string, replace?: bool, dry_run?: bool}  $options
     * @return array{status: string, journal: ?JournalEntry, total_debit: string, total_credit: string, difference: string, lines: int}
     *                                                                                                                                  status: created | replaced | unchanged | dry_run
     *
     * @throws ValidationException|OpeningBalanceConflictException
     */
    public function import(array $lines, string $date, array $options = []): array
    {
        if (Csv::date($date) === null) {
            throw ValidationException::withMessages(['date' => [Trans::get('integration.opening_balance.date_invalid')]]);
        }
        $date = Carbon::parse($date)->toDateString();
        $entity = $this->dimension($options['entity_id'] ?? null);
        $branch = $this->dimension($options['branch_id'] ?? null);
        $dryRun = (bool) ($options['dry_run'] ?? false);

        [$details, $debit, $credit] = $this->validateLines($lines);
        $difference = Money::sub($debit, $credit);

        if (! Money::isZero($difference)) {
            $details[] = $this->differenceLine($difference, $entity, $branch);
        }

        // The difference line's description is translated text: leave it out so a locale switch is not "different content".
        $hash = hash('sha256', json_encode([$entity, $branch, $date, array_map(fn ($d) => ($d['difference'] ?? false) ? array_diff_key($d, ['description' => 1]) : $d, $details)]));
        $details = array_map(fn ($d) => array_diff_key($d, ['difference' => 1]), $details);
        $summary = ['total_debit' => $debit, 'total_credit' => $credit, 'difference' => $difference, 'lines' => count($details)];

        if ($dryRun) {
            $this->assertOpenPeriod($date, false);
            $existing = $this->active($date, $entity, $branch);
            if ($existing && ! $this->sameContent($existing, $hash) && ! ($options['replace'] ?? false)) {
                throw $this->conflict($existing, $date);
            }

            return ['status' => 'dry_run', 'journal' => $existing] + $summary;
        }

        $journals = app(JournalService::class);

        return DB::connection(app(AccountingConnectionResolver::class)->resolveTransactionDataConnection())->transaction(function () use ($journals, $details, $date, $entity, $branch, $hash, $options, $summary) {
            // The period row lock serializes concurrent imports for the same month.
            $this->assertOpenPeriod($date, true);
            $existing = $this->active($date, $entity, $branch, true);
            $status = 'created';

            if ($existing) {
                if ($this->sameContent($existing, $hash)) {
                    return ['status' => 'unchanged', 'journal' => $existing] + $summary;
                }
                if (! ($options['replace'] ?? false)) {
                    throw $this->conflict($existing, $date);
                }
                $journals->reverse($existing->id, Trans::get('integration.opening_balance.replace_reason'), ReversalDate::ORIGINAL);
                $status = 'replaced';
            }

            // Revision suffix: a re-import of an earlier, replaced file is a new journal, not the reversed one.
            $revision = $this->scope($date, $entity, $branch)->count();
            $journal = $journals->journalManualForPackage(self::SOURCE_TYPE, [
                'trx_date' => $date,
                'idempotency_key' => "opening-balance:{$hash}:{$revision}",
                'source_id' => $date,
                'reference_no' => 'SALDO-AWAL/'.$date,
                'description' => Trans::get('integration.opening_balance.description', ['date' => $date]),
                'entity_id' => $entity,
                'branch_id' => $branch,
                'details' => $details,
            ]);

            return ['status' => $status, 'journal' => $journal] + $summary;
        });
    }

    /** @return array{0: list<array>, 1: string, 2: string} journalManual details, total debit, total credit */
    protected function validateLines(array $lines): array
    {
        $errors = [];
        $details = [];
        $debit = Money::of(0);
        $credit = Money::of(0);
        $codes = array_filter(array_map(fn ($line) => trim((string) ($line['account_code'] ?? '')), $lines));
        $accounts = Account::query()->whereIn('code', array_values(array_unique($codes)))->get()->keyBy('code');

        foreach (array_values($lines) as $index => $line) {
            $number = (int) ($line['line'] ?? $index + 1);
            $key = "lines.{$number}";
            $code = trim((string) ($line['account_code'] ?? ''));
            $account = $accounts->get($code);

            $error = match (true) {
                $code === '' => Trans::get('integration.opening_balance.account_missing', ['line' => $number]),
                $account === null => Trans::get('integration.opening_balance.account_unknown', ['line' => $number, 'code' => $code]),
                ! $account->status => Trans::get('integration.opening_balance.account_inactive', ['line' => $number, 'code' => $code]),
                ! $account->is_postable => Trans::get('integration.opening_balance.account_not_postable', ['line' => $number, 'code' => $code]),
                default => null,
            };

            try {
                $lineDebit = Money::of($this->amount($line['debit'] ?? null));
                $lineCredit = Money::of($this->amount($line['credit'] ?? null));
                if (Money::cmp($lineDebit, '0') < 0 || Money::cmp($lineCredit, '0') < 0) {
                    throw new InvalidArgumentException;
                }
            } catch (InvalidArgumentException) {
                $errors[$key][] = Trans::get('integration.opening_balance.amount_invalid', ['line' => $number]);

                continue;
            }

            if (! Money::isZero($lineDebit) && ! Money::isZero($lineCredit)) {
                $errors[$key][] = Trans::get('integration.opening_balance.both_sides', ['line' => $number]);

                continue;
            }
            if ($error !== null) {
                $errors[$key][] = $error;

                continue;
            }
            // Zero rows (common in trial-balance exports) carry nothing.
            if (Money::isZero($lineDebit) && Money::isZero($lineCredit)) {
                continue;
            }

            $isDebit = ! Money::isZero($lineDebit);
            $debit = Money::add($debit, $lineDebit);
            $credit = Money::add($credit, $lineCredit);
            $details[] = array_filter([
                'account_id' => (string) $account->id,
                'type' => $isDebit ? 'D' : 'K',
                'amount' => $isDebit ? $lineDebit : $lineCredit,
                'description' => ($line['description'] ?? '') !== '' ? (string) $line['description'] : null,
            ] + array_map(fn ($v) => $v === '' ? null : $v, array_intersect_key($line, array_flip(self::LINE_DIMENSIONS))), fn ($v) => $v !== null);
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        if ($details === []) {
            throw ValidationException::withMessages(['lines' => [Trans::get('integration.opening_balance.empty')]]);
        }

        return [$details, $debit, $credit];
    }

    protected function differenceLine(string $difference, ?string $entity, ?string $branch): array
    {
        $role = config('accounting.opening_balance.difference_role');
        $abs = Money::cmp($difference, '0') < 0 ? Money::sub('0', $difference) : $difference;

        if (! is_string($role) || $role === '') {
            throw ValidationException::withMessages(['lines' => [Trans::get('integration.opening_balance.unbalanced', ['difference' => $abs])]]);
        }

        $accountId = app(AccountRoleService::class)->resolveOrFail($role, array_filter(['entity_id' => $entity, 'branch_id' => $branch]));

        return [
            'account_id' => $accountId,
            // More debit than credit: the difference is a credit, and vice versa.
            'type' => Money::cmp($difference, '0') > 0 ? 'K' : 'D',
            'amount' => $abs,
            'description' => Trans::get('integration.opening_balance.difference_line'),
            'difference' => true,
        ];
    }

    protected function assertOpenPeriod(string $date, bool $lock): void
    {
        $day = Carbon::parse($date);
        if ($lock) {
            app(FiscalPeriodService::class)->ensureForDate($day);
        }
        $query = FiscalPeriod::query()->where('year', $day->year)->where('month', $day->month);
        $period = $lock ? $query->lockForUpdate()->first() : $query->first();

        if ($period && $period->status() !== PeriodStatus::OPEN) {
            throw ValidationException::withMessages(['date' => [Trans::get('integration.opening_balance.period_closed', ['date' => $date])]]);
        }
    }

    /** Opening-balance journals (any status) of one entity / branch / date. */
    protected function scope(string $date, ?string $entity, ?string $branch)
    {
        return JournalEntry::query()
            ->where('source_type', self::SOURCE_TYPE)
            ->where('source_id', $date)
            ->where(fn ($q) => $entity === null ? $q->whereNull('entity_id') : $q->where('entity_id', $entity))
            ->where(fn ($q) => $branch === null ? $q->whereNull('branch_id') : $q->where('branch_id', $branch));
    }

    protected function active(string $date, ?string $entity, ?string $branch, bool $lock = false): ?JournalEntry
    {
        // The reversal of a replaced opening balance carries the same source; it is never the active one.
        $query = $this->scope($date, $entity, $branch)->where('is_reversal', false)->where('status', '!=', JournalStatus::REVERSED->value);

        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    protected function sameContent(JournalEntry $journal, string $hash): bool
    {
        return str_starts_with((string) $journal->idempotency_key, "opening-balance:{$hash}:");
    }

    protected function conflict(JournalEntry $journal, string $date): OpeningBalanceConflictException
    {
        return new OpeningBalanceConflictException(Trans::get('integration.opening_balance.conflict', ['date' => $date, 'journal' => $journal->journal_no]));
    }

    /** Plain digits with optional '.' decimals; "150.000" (thousands separator) is refused, not read as 150. */
    protected function amount(mixed $value): string
    {
        return Csv::amount(is_scalar($value) ? (string) $value : '') ?? throw new InvalidArgumentException;
    }

    protected function dimension(mixed $value): ?string
    {
        $value = $value === null ? '' : trim((string) $value);

        return $value === '' ? null : $value;
    }
}
