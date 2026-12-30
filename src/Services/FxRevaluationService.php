<?php

namespace ESolution\LaravelAccounting\Services;

use ESolution\LaravelAccounting\Enums\AccountType;
use ESolution\LaravelAccounting\Enums\CashFlowTag;
use ESolution\LaravelAccounting\Enums\ExchangeRateSource;
use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Enums\ReversalDate;
use ESolution\LaravelAccounting\Exceptions\ExchangeRateNotFoundException;
use ESolution\LaravelAccounting\Exceptions\FxRevaluationOutdatedException;
use ESolution\LaravelAccounting\Exceptions\PeriodLockedException;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\FiscalPeriod;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Models\JournalEntryDetail;
use ESolution\LaravelAccounting\Support\AccountingConnectionResolver;
use ESolution\LaravelAccounting\Support\AccountingTenancy;
use ESolution\LaravelAccounting\Support\Dimensions;
use ESolution\LaravelAccounting\Support\Money;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Foreign-exchange differences (PSAK 221, ex-PSAK 10).
 *
 * Unrealised (revalue()): at the end of a month, every monetary account's balance in each foreign currency
 * (sum of amount_foreign) is restated at the closing rate; the difference to its booked base amount (sum of the
 * base debit - credit of the lines in that currency) is posted as one FX_REVALUATION journal per entity through
 * the role `laba_rugi_selisih_kurs_belum_direalisasi` (net gain credit, net loss debit), and reversed in full by an
 * FX_REVALUATION_REVERSAL journal on the first day of the next month. Revaluation lines are in the base currency,
 * so the booked basis of the next run is again the historical amounts (reversal method).
 *
 * Realised (settlementLines()): journal lines for settling a foreign receivable / payable at another rate than
 * it was booked at, the difference through the role `laba_rugi_selisih_kurs_direalisasi`.
 */
class FxRevaluationService
{
    public const SOURCE_TYPE = 'FX_REVALUATION';

    public const REVERSAL_SOURCE_TYPE = 'FX_REVALUATION_REVERSAL';

    public const ROLE_UNREALISED = 'laba_rugi_selisih_kurs_belum_direalisasi';

    public const ROLE_REALISED = 'laba_rugi_selisih_kurs_direalisasi';

    /** cash_flow_tag values treated as monetary when the account's is_monetary is null (PSAK 221.16). */
    public const MONETARY_TAGS = [
        CashFlowTag::CASH, CashFlowTag::RECEIVABLES, CashFlowTag::OTHER_CURRENT_ASSETS, CashFlowTag::DEPOSITS,
        CashFlowTag::PAYABLES, CashFlowTag::ACCRUALS, CashFlowTag::OTHER_CURRENT_LIABILITIES, CashFlowTag::BORROWINGS,
        CashFlowTag::LEASE_LIABILITIES,
    ];

    public function __construct(protected ExchangeRateService $rates) {}

    /**
     * Monetary item (money held, or to be received / paid in a fixed number of currency units): an asset or liability
     * with is_monetary true, or is_monetary null and a monetary cash_flow_tag. Prepayments, advances, inventories,
     * fixed assets and contract liabilities are non-monetary and keep their historical rate.
     */
    public static function isMonetary(Account $account): bool
    {
        $element = AccountType::tryFrom((string) $account->account_type)?->element();
        if (! in_array($element, ['asset', 'liability'], true)) {
            return false;
        }
        $flag = $account->getAttribute('is_monetary');
        if ($flag !== null) {
            return (bool) $flag;
        }

        return in_array(CashFlowTag::tryFrom((string) $account->cash_flow_tag), self::MONETARY_TAGS, true);
    }

    /**
     * Revalue the month $period (YYYY-MM). Options: `entity_id` / `branch_id` (absent = every entity / branch with
     * foreign balances, one journal per entity x branch; branch only when the branch dimension is on; null = journals
     * without one), `source` (ExchangeRateSource, default
     * accounting.fx.revaluation_source), `dry_run`, `redo` (reverse a posted revaluation whose figures changed and
     * post it again; without it such a run throws FxRevaluationOutdatedException).
     *
     * @return list<array{status: string, period: string, entity_id: ?string, branch_id: ?string, source: string, rate_date: string, net: string, lines: list<array>, residuals: list<array>, journal: ?JournalEntry, reversal: ?JournalEntry}>
     *                                                                                                                                                                          status: posted | unchanged | nothing | dry_run
     */
    public function revalue(string $period, array $options = []): array
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
            throw ValidationException::withMessages(['period' => [Trans::get('fx.errors.period_invalid')]]);
        }
        $end = Carbon::createFromFormat('Y-m-d', $period.'-01')->endOfMonth()->startOfDay();
        $source = $options['source'] ?? config('accounting.fx.revaluation_source', ExchangeRateSource::BI_KURS_TRANSAKSI->value);
        $source = $source instanceof ExchangeRateSource ? $source : (ExchangeRateSource::tryFrom((string) $source)
            ?? throw ValidationException::withMessages(['source' => [Trans::get('fx.errors.source_invalid', ['sources' => implode(', ', array_column(ExchangeRateSource::cases(), 'value'))])]]));

        $byBranch = Dimensions::enabled('branch');
        $scopes = array_values(array_filter($this->scopes($period, $end, $byBranch), fn (array $scope) => (! array_key_exists('entity_id', $options) || $scope[0] === self::dimension($options['entity_id']))
            && (! $byBranch || ! array_key_exists('branch_id', $options) || $scope[1] === self::dimension($options['branch_id']))));
        if ($scopes === [] && array_key_exists('entity_id', $options) && (! $byBranch || array_key_exists('branch_id', $options))) {
            $scopes = [[self::dimension($options['entity_id']), $byBranch ? self::dimension($options['branch_id'] ?? null) : null]];
        }

        $results = [];
        foreach ($scopes as [$entity, $branch]) {
            $results[] = $this->revalueEntity($period, $end, $entity, $branch, $byBranch, $source, (bool) ($options['dry_run'] ?? false), (bool) ($options['redo'] ?? false));
        }

        return $results;
    }

    protected function revalueEntity(string $period, Carbon $end, ?string $entity, ?string $branch, bool $byBranch, ExchangeRateSource $source, bool $dryRun, bool $redo): array
    {
        $result = ['status' => 'dry_run', 'period' => $period, 'entity_id' => $entity, 'branch_id' => $branch, 'source' => $source->value, 'rate_date' => $end->toDateString()];

        if ($dryRun) {
            ['lines' => $lines, 'residuals' => $residuals] = $this->compute($end, $entity, $source, $byBranch ? $branch : false);

            return $result + ['net' => Money::sum(array_column($lines, 'difference')), 'lines' => $lines, 'residuals' => $residuals, 'journal' => null, 'reversal' => null];
        }

        return DB::connection(app(AccountingConnectionResolver::class)->resolveTransactionDataConnection())->transaction(function () use ($result, $period, $end, $entity, $branch, $byBranch, $source, $redo) {
            // The month's period row lock serializes concurrent runs (posting takes the same lock).
            $fiscal = app(FiscalPeriodService::class)->ensureForJournalDate($end);
            $fiscal = FiscalPeriod::query()->lockForUpdate()->find($fiscal->getKey()) ?? $fiscal;
            if ($fiscal->is_closed) {
                throw new PeriodLockedException;
            }

            ['lines' => $lines, 'residuals' => $residuals] = $this->compute($end, $entity, $source, $byBranch ? $branch : false);
            $result['residuals'] = $residuals;
            $net = Money::sum(array_column($lines, 'difference'));
            $key = $period.'|'.($entity ?? '').'|'.($branch ?? '');
            $posted = JournalEntry::query()->whereIn('source_type', [self::SOURCE_TYPE, self::REVERSAL_SOURCE_TYPE])
                // reverse() copies source_type / source_id onto its reversal journal: those are not candidates.
                ->where('source_id', $key)->where('status', JournalStatus::POSTED->value)->where('is_reversal', false)->lockForUpdate()->get();
            $existing = $posted->firstWhere('source_type', self::SOURCE_TYPE);
            $existingReversal = $posted->firstWhere('source_type', self::REVERSAL_SOURCE_TYPE);

            if ($existing && $this->sameFigures($existing, $lines)) {
                // A reversal reversed by hand is put back; otherwise nothing to do.
                $existingReversal ??= $this->postReversal($existing, $key, $end);

                return ['status' => 'unchanged'] + $result + ['net' => $net, 'lines' => $lines, 'journal' => $existing, 'reversal' => $existingReversal];
            }
            if ($existing && ! $redo) {
                throw new FxRevaluationOutdatedException((string) $existing->journal_no);
            }

            // Redo, or leftovers of a revaluation reversed by hand: undo what is still posted for the key.
            foreach ($posted as $journal) {
                app(JournalService::class)->reverse($journal->id, Trans::persisted('fx.revaluation.redo_reason'), ReversalDate::ORIGINAL);
            }

            if ($lines === []) {
                return ['status' => 'nothing'] + $result + ['net' => $net, 'lines' => [], 'journal' => null, 'reversal' => null];
            }

            $journal = $this->postRevaluation($lines, $net, $key, $period, $end, $entity, $branch, $source);

            return ['status' => 'posted'] + $result + ['net' => $net, 'lines' => $lines, 'journal' => $journal, 'reversal' => $this->postReversal($journal, $key, $end)];
        });
    }

    /**
     * Revaluation lines of one entity (and branch; false = all branches) at $end: per monetary account x foreign
     * currency with a non-zero difference. `residuals`: base amounts left on a zero foreign balance (a settlement booked
     * without settlementLines()); they are realised differences, never revalued as unrealised (which would repeat every
     * month), only reported. Book them once with a base-currency journal to the `laba_rugi_selisih_kurs_direalisasi` role.
     *
     * @return array{lines: list<array{account_id: string, account_code: string, account_name: string, currency_code: string, foreign_balance: string, booked: string, rate: string, revalued: string, difference: string}>, residuals: list<array{account_id: string, account_code: string, currency_code: string, booked: string}>}
     *
     * @throws ExchangeRateNotFoundException listing every currency without a rate
     */
    public function compute(Carbon $end, ?string $entity, ExchangeRateSource $source, string|null|false $branch = false): array
    {
        $balances = $this->foreignBalances($end, $entity, $branch);
        $accounts = Account::query()->whereIn('id', array_unique(array_column($balances, 'account_id')))->get()->keyBy(fn (Account $a) => (string) $a->id);

        $lines = [];
        $residuals = [];
        $missing = [];
        foreach ($balances as $row) {
            $account = $accounts->get($row['account_id']);
            if (! $account || ! self::isMonetary($account)) {
                continue;
            }
            if (Money::isZero($row['foreign'])) {
                if (! Money::isZero($row['booked'])) {
                    $residuals[] = ['account_id' => (string) $account->id, 'account_code' => (string) $account->code, 'currency_code' => $row['currency_code'], 'booked' => $row['booked']];
                }

                continue;
            }
            try {
                $rate = $this->rates->rateFor($row['currency_code'], $end, $source);
            } catch (ExchangeRateNotFoundException) {
                $missing[$row['currency_code']] = true;

                continue;
            }
            $revalued = ExchangeRateService::multiply($row['foreign'], $rate);
            $difference = Money::sub($revalued, $row['booked']);
            if (Money::isZero($difference)) {
                continue;
            }
            $lines[] = [
                'account_id' => (string) $account->id, 'account_code' => (string) $account->code, 'account_name' => (string) $account->name,
                'currency_code' => $row['currency_code'], 'foreign_balance' => $row['foreign'], 'booked' => $row['booked'],
                'rate' => $rate, 'revalued' => $revalued, 'difference' => $difference,
            ];
        }

        if ($missing !== []) {
            $currencies = array_keys($missing);
            sort($currencies);
            throw new ExchangeRateNotFoundException($currencies, $end->toDateString(), $source->value);
        }
        usort($lines, fn ($a, $b) => [$a['account_code'], $a['currency_code']] <=> [$b['account_code'], $b['currency_code']]);

        return ['lines' => $lines, 'residuals' => $residuals];
    }

    /**
     * Journal lines settling a foreign receivable or payable: the settled account at the booked rate, the cash/bank
     * account at the settlement rate (both carry currency_code / exchange_rate / amount_foreign) and the realised
     * difference on the `laba_rugi_selisih_kurs_direalisasi` role account. Feed `lines` to journalManual()'s details.
     *
     * Input: currency_code, amount_foreign, booked_rate, settlement_rate, settled_account_id, cash_account_id,
     * side (receivable|payable), entity_id? / branch_id? (role override context).
     *
     * @return array{difference: string, lines: list<array<string, mixed>>} difference > 0 = gain, < 0 = loss
     */
    public function settlementLines(array $input): array
    {
        $errors = [];
        $decimal = fn ($v) => (is_int($v) || is_string($v)) && preg_match('/^\+?(\d+(\.\d*)?|\.\d+)$/', trim((string) $v)) === 1 && bccomp(trim((string) $v), '0', 6) > 0;
        foreach (['amount_foreign', 'booked_rate', 'settlement_rate'] as $field) {
            if (! $decimal($input[$field] ?? null)) {
                $errors[$field] = [Trans::get('fx.errors.positive', ['field' => $field])];
            }
        }
        $currency = strtoupper(trim((string) ($input['currency_code'] ?? '')));
        if (! preg_match('/^[A-Z]{3}$/', $currency) || $currency === Dimensions::baseCurrency()) {
            $errors['currency_code'] = [Trans::get('fx.errors.foreign_currency')];
        }
        if (! in_array($input['side'] ?? null, ['receivable', 'payable'], true)) {
            $errors['side'] = [Trans::get('fx.errors.side')];
        }
        foreach (['settled_account_id', 'cash_account_id'] as $field) {
            if (! is_scalar($input[$field] ?? null) || (string) $input[$field] === '') {
                $errors[$field] = [Trans::get('fx.errors.account_required')];
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $foreign = Money::of(trim((string) $input['amount_foreign']));
        $booked = ExchangeRateService::multiply($foreign, (string) $input['booked_rate']);
        $settled = ExchangeRateService::multiply($foreign, (string) $input['settlement_rate']);
        $receivable = $input['side'] === 'receivable';
        $difference = $receivable ? Money::sub($settled, $booked) : Money::sub($booked, $settled);

        $line = fn (string $accountId, string $type, string $rate) => [
            'account_id' => $accountId, 'type' => $type, 'currency_code' => $currency,
            'exchange_rate' => ExchangeRateService::normalizeRate($rate), 'amount_foreign' => $foreign,
        ];
        $lines = $receivable
            ? [$line((string) $input['cash_account_id'], 'D', (string) $input['settlement_rate']), $line((string) $input['settled_account_id'], 'K', (string) $input['booked_rate'])]
            : [$line((string) $input['settled_account_id'], 'D', (string) $input['booked_rate']), $line((string) $input['cash_account_id'], 'K', (string) $input['settlement_rate'])];

        if (! Money::isZero($difference)) {
            $context = array_filter(['entity_id' => $input['entity_id'] ?? null, 'branch_id' => $input['branch_id'] ?? null], fn ($v) => $v !== null && $v !== '');
            $lines[] = [
                'account_id' => app(AccountRoleService::class)->resolveOrFail(self::ROLE_REALISED, $context),
                'type' => Money::cmp($difference, '0') > 0 ? 'K' : 'D',
                'amount' => ltrim($difference, '-'),
                'description' => Trans::persisted('fx.settlement.line'),
            ];
        }

        return ['difference' => $difference, 'lines' => $lines];
    }

    /** @return list<array{account_id: string, currency_code: string, foreign: string, booked: string}> */
    /** @param  string|null|false  $branch  false = every branch */
    protected function foreignBalances(Carbon $end, ?string $entity, string|null|false $branch = false): array
    {
        $details = (new JournalEntryDetail)->getTable();
        $headers = (new JournalEntry)->getTable();
        $query = DB::connection((new JournalEntryDetail)->getConnectionName())->table($details)
            ->join($headers, $headers.'.id', '=', $details.'.journal_entry_id')
            ->whereIn($headers.'.status', JournalStatus::ledgerValues())
            ->where($headers.'.trx_date', '<', $end->copy()->addDay()->toDateString())
            ->whereNotNull($details.'.currency_code')
            ->where($details.'.currency_code', '!=', Dimensions::baseCurrency());
        $entity === null ? $query->whereNull($headers.'.entity_id') : $query->where($headers.'.entity_id', $entity);
        if ($branch !== false) {
            $branch === null ? $query->whereNull($headers.'.branch_id') : $query->where($headers.'.branch_id', $branch);
        }
        AccountingTenancy::scope($query, $headers);

        $grammar = $query->getGrammar();
        $sum = fn (string $column) => 'SUM('.$grammar->wrap($details.'.'.$column).')';
        $rows = $query->groupBy($details.'.account_id', $details.'.currency_code')
            ->select($details.'.account_id', $details.'.currency_code')
            ->selectRaw($sum('debit').' as debit')->selectRaw($sum('credit').' as credit')
            ->selectRaw($sum('debit_foreign').' as debit_foreign')->selectRaw($sum('credit_foreign').' as credit_foreign')
            ->get();

        return $rows->map(fn ($row) => [
            'account_id' => (string) $row->account_id,
            'currency_code' => (string) $row->currency_code,
            'foreign' => Money::sub(Money::of($row->debit_foreign ?? 0), Money::of($row->credit_foreign ?? 0)),
            'booked' => Money::sub(Money::of($row->debit ?? 0), Money::of($row->credit ?? 0)),
        ])->values()->all();
    }

    /**
     * [entity, branch] pairs with foreign-currency lines up to $end, plus those with a revaluation of the period still
     * posted; branch is always null unless $byBranch (one revaluation journal per entity x branch).
     *
     * @return list<array{0: ?string, 1: ?string}>
     */
    protected function scopes(string $period, Carbon $end, bool $byBranch): array
    {
        $details = (new JournalEntryDetail)->getTable();
        $headers = (new JournalEntry)->getTable();
        $query = DB::connection((new JournalEntryDetail)->getConnectionName())->table($details)
            ->join($headers, $headers.'.id', '=', $details.'.journal_entry_id')
            ->whereIn($headers.'.status', JournalStatus::ledgerValues())
            ->where($headers.'.trx_date', '<', $end->copy()->addDay()->toDateString())
            ->whereNotNull($details.'.currency_code')
            ->where($details.'.currency_code', '!=', Dimensions::baseCurrency());
        AccountingTenancy::scope($query, $headers);
        $pair = fn ($row) => [self::dimension($row->entity_id), $byBranch ? self::dimension($row->branch_id) : null];
        $scopes = $query->distinct()->get([$headers.'.entity_id', $headers.'.branch_id'])->map($pair)->all();

        foreach (JournalEntry::query()->where('source_type', self::SOURCE_TYPE)->where('source_id', 'like', $period.'|%')
            ->where('status', JournalStatus::POSTED->value)->where('is_reversal', false)->get(['entity_id', 'branch_id']) as $journal) {
            $scopes[] = $pair($journal);
        }

        $scopes = array_values(array_unique($scopes, SORT_REGULAR));
        usort($scopes, fn ($a, $b) => [(string) $a[0], (string) $a[1]] <=> [(string) $b[0], (string) $b[1]]);

        return $scopes;
    }

    /** Posted figures per monetary account (debit - credit) equal the recomputed differences. */
    protected function sameFigures(JournalEntry $journal, array $lines): bool
    {
        $current = [];
        foreach ($lines as $line) {
            $current[$line['account_id']] = Money::add($current[$line['account_id']] ?? '0', $line['difference']);
        }
        $posted = [];
        $details = JournalEntryDetail::query()->where('journal_entry_id', $journal->id)->get();
        $accounts = Account::query()->whereIn('id', $details->pluck('account_id')->unique()->all())->get()->keyBy(fn (Account $a) => (string) $a->id);
        foreach ($details as $detail) {
            $id = (string) $detail->account_id;
            // The gain/loss line is the only profit-or-loss account of the journal.
            if (AccountType::tryFrom((string) $accounts->get($id)?->account_type)?->isProfitOrLoss() ?? false) {
                continue;
            }
            $posted[$id] = Money::add($posted[$id] ?? '0', Money::sub(Money::of($detail->getRawOriginal('debit')), Money::of($detail->getRawOriginal('credit'))));
        }
        $clean = fn (array $map) => array_filter($map, fn ($v) => ! Money::isZero($v));
        $current = $clean($current);
        $posted = $clean($posted);
        ksort($current);
        ksort($posted);

        return $current === $posted;
    }

    protected function postRevaluation(array $lines, string $net, string $key, string $period, Carbon $end, ?string $entity, ?string $branch, ExchangeRateSource $source): JournalEntry
    {
        $details = [];
        foreach ($lines as $line) {
            $details[] = [
                'account_id' => $line['account_id'],
                'type' => Money::cmp($line['difference'], '0') > 0 ? 'D' : 'K',
                'amount' => ltrim($line['difference'], '-'),
                'description' => Trans::persisted('fx.revaluation.line', ['currency' => $line['currency_code'], 'foreign' => $line['foreign_balance'], 'rate' => $line['rate']]),
            ];
        }
        if (! Money::isZero($net)) {
            $details[] = [
                'account_id' => app(AccountRoleService::class)->resolveOrFail(self::ROLE_UNREALISED, array_filter(['entity_id' => $entity, 'branch_id' => $branch], fn ($v) => $v !== null)),
                'type' => Money::cmp($net, '0') > 0 ? 'K' : 'D',
                'amount' => ltrim($net, '-'),
                'description' => Trans::persisted('fx.revaluation.role_line'),
            ];
        }

        return $this->post(self::SOURCE_TYPE, [
            'trx_date' => $end->toDateString(),
            'source_id' => $key,
            'description' => Trans::persisted('fx.revaluation.description', ['period' => $period, 'source' => $source->value]),
            'details' => $details,
        ] + array_filter(['entity_id' => $entity, 'branch_id' => $branch], fn ($v) => $v !== null));
    }

    /** Full reversal of a revaluation on the first day of the next month (separate journal, so a redo can reverse both). */
    protected function postReversal(JournalEntry $journal, string $key, Carbon $end): JournalEntry
    {
        $details = JournalEntryDetail::query()->where('journal_entry_id', $journal->id)->get()->map(fn (JournalEntryDetail $d) => [
            'account_id' => (string) $d->account_id,
            'type' => Money::isZero(Money::of($d->getRawOriginal('debit'))) ? 'D' : 'K',
            'amount' => Money::isZero(Money::of($d->getRawOriginal('debit'))) ? Money::of($d->getRawOriginal('credit')) : Money::of($d->getRawOriginal('debit')),
            'description' => $d->description,
        ])->all();

        return $this->post(self::REVERSAL_SOURCE_TYPE, [
            'trx_date' => $end->copy()->addDay()->toDateString(),
            'source_id' => $key,
            'reference_no' => (string) $journal->journal_no,
            'description' => Trans::persisted('fx.revaluation.reversal_description', ['journal' => $journal->journal_no]),
            'details' => $details,
        ] + array_filter(['entity_id' => $journal->entity_id, 'branch_id' => $journal->branch_id], fn ($v) => $v !== null && $v !== ''));
    }

    /** A closed (or, without the permission, soft-closed) month answers 409 like the revalued month, not 422. */
    protected function post(string $sourceType, array $data): JournalEntry
    {
        try {
            return app(JournalService::class)->journalManualForPackage($sourceType, $data);
        } catch (ValidationException $e) {
            if (isset($e->errors()['trx_date'])) {
                throw new PeriodLockedException(Trans::get('fx.errors.period_closed', ['date' => $data['trx_date'], 'reason' => $e->errors()['trx_date'][0]]));
            }

            throw $e;
        }
    }

    protected static function dimension(mixed $value): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? mb_substr(trim((string) $value), 0, 64) : null;
    }
}
