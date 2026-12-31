<?php

namespace ESolution\LaravelAccounting\Services;

use ESolution\LaravelAccounting\Enums\AccountType;
use ESolution\LaravelAccounting\Enums\BudgetStatus;
use ESolution\LaravelAccounting\Exceptions\BudgetConflictException;
use ESolution\LaravelAccounting\Exceptions\BudgetNotEditableException;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\Budget;
use ESolution\LaravelAccounting\Models\BudgetLine;
use ESolution\LaravelAccounting\Support\AccountingConnectionResolver;
use ESolution\LaravelAccounting\Support\Csv;
use ESolution\LaravelAccounting\Support\Money;
use ESolution\LaravelAccounting\Support\Trans;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Budgets (Anggaran, gap S3). A budget is one fiscal year (accounting.fiscal.start_month) for an optional entity /
 * branch, named and versioned, with monthly amounts per account (x optional project / cost centre) in the account's
 * normal-balance direction. Lifecycle draft -> approved -> locked; only drafts change (a change after approval is a
 * new version: copyFromBudget() with the same year and name). The report compares it with the posted ledger
 * (Laporan Anggaran vs Realisasi).
 */
class BudgetService
{
    /** CSV columns: account_code, project_id, cost_center_id, m01..m12 (months of the fiscal year). */
    public const CSV_COLUMNS = ['account_code', 'project_id', 'cost_center_id', 'm01', 'm02', 'm03', 'm04', 'm05', 'm06', 'm07', 'm08', 'm09', 'm10', 'm11', 'm12'];

    /**
     * New draft budget: fiscal_year, name, entity_id?, branch_id?, notes?, lines? (see replaceLines()).
     * The version is the next free one for the year and name.
     */
    public function create(array $data): Budget
    {
        $header = $this->validateHeader($data, true);

        return $this->transaction(function () use ($header, $data) {
            $budget = Budget::create($header + ['version' => $this->nextVersion($header), 'status' => BudgetStatus::DRAFT]);
            if (isset($data['lines'])) {
                $this->writeLines($budget, $this->validateLines((array) $data['lines']));
            }

            return $budget->load('lines');
        });
    }

    /** Header fields of a draft (name, entity_id, branch_id, notes). */
    public function update(string $id, array $data): Budget
    {
        $header = $this->validateHeader($data, false);

        return $this->transaction(function () use ($id, $header) {
            $budget = $this->lockedDraft($id, 'edit');
            $scope = $header + ['fiscal_year' => $budget->fiscal_year, 'name' => $budget->name, 'entity_id' => $budget->entity_id, 'branch_id' => $budget->branch_id];
            if ([$scope['name'], $scope['entity_id'], $scope['branch_id']] !== [$budget->name, $budget->entity_id, $budget->branch_id]) {
                $header['version'] = $this->nextVersion($scope);
            }
            $budget->update($header);

            return $budget->load('lines');
        });
    }

    /**
     * Replace all lines of a draft. Each line: account_id | account_code, project_id?, cost_center_id?, and either
     * `amounts` (12 monthly amounts, fiscal month 1..12) or `annual` with `spread` = even (default) | pattern
     * (`pattern`: 12 non-negative weights). Rounding remainders go to the last month that gets an amount.
     */
    public function replaceLines(string $id, array $lines): Budget
    {
        $rows = $this->validateLines($lines);

        return $this->transaction(function () use ($id, $rows) {
            $budget = $this->lockedDraft($id, 'edit');
            BudgetLine::query()->where('budget_id', $budget->id)->delete();
            $this->writeLines($budget, $rows);
            $budget->touch();

            return $budget->load('lines');
        });
    }

    public function approve(string $id, ?string $userId = null): Budget
    {
        $userId ??= \ESolution\LaravelAccounting\Support\ActingUser::key(); // 5.3
        return $this->transaction(function () use ($id, $userId) {
            $budget = $this->locked($id);
            if ($budget->status !== BudgetStatus::DRAFT) {
                throw new BudgetNotEditableException($budget->status->value, 'approve');
            }
            $budget->update(['status' => BudgetStatus::APPROVED, 'approved_by' => $userId, 'approved_at' => now()]);

            return $budget;
        });
    }

    public function lock(string $id): Budget
    {
        return $this->transaction(function () use ($id) {
            $budget = $this->locked($id);
            if ($budget->status !== BudgetStatus::APPROVED) {
                throw new BudgetNotEditableException($budget->status->value, 'lock');
            }
            $budget->update(['status' => BudgetStatus::LOCKED, 'locked_at' => now()]);

            return $budget;
        });
    }

    public function delete(string $id): void
    {
        $this->transaction(function () use ($id) {
            $budget = $this->lockedDraft($id, 'delete');
            BudgetLine::query()->where('budget_id', $budget->id)->delete();
            $budget->delete();
        });
    }

    /**
     * New draft from another budget's lines x (1 + adjust_percent / 100). Same fiscal year and name = next version.
     * $data: fiscal_year, name, adjust_percent?, entity_id?, branch_id?, notes? (entity / branch default to the source's).
     */
    public function copyFromBudget(string $sourceId, array $data): Budget
    {
        $source = Budget::query()->with('lines')->findOrFail($sourceId);
        $factor = $this->factor($data);
        $data += ['entity_id' => $source->entity_id, 'branch_id' => $source->branch_id];

        return $this->createWithRows($data, $source->lines->map(fn (BudgetLine $line) => [
            'account_id' => (string) $line->account_id, 'period' => (int) $line->period, 'project_id' => $line->project_id,
            'cost_center_id' => $line->cost_center_id, 'amount' => Money::round(bcmul(Money::of($line->getRawOriginal('amount')), $factor, Money::scale() + 6)),
        ])->all());
    }

    /**
     * New draft from the posted movements of $sourceYear (per account and fiscal month, normal-balance direction,
     * closing and opening-balance journals excluded) x (1 + adjust_percent / 100). Profit-or-loss accounts only
     * unless `include_balance_sheet`. Entity / branch of the new budget filter the actuals.
     */
    public function copyFromActuals(int $sourceYear, array $data): Budget
    {
        $factor = $this->factor($data);
        $filters = array_filter(['entity_id' => $data['entity_id'] ?? null, 'branch_id' => $data['branch_id'] ?? null], fn ($v) => $v !== null && $v !== '');
        $accounts = Account::query()->get()->keyBy(fn (Account $a) => (string) $a->id);
        $includeBalanceSheet = (bool) ($data['include_balance_sheet'] ?? false);
        [$start] = app(ClosingService::class)->fiscalYearRange($sourceYear);

        $rows = [];
        for ($period = 1; $period <= 12; $period++) {
            $from = $start->copy()->addMonthsNoOverflow($period - 1);
            foreach ($this->movements($from, $from->copy()->endOfMonth()->startOfDay(), $filters) as $accountId => $net) {
                $account = $accounts->get((string) $accountId);
                if (! $account || (! $includeBalanceSheet && ! $this->type($account)->isProfitOrLoss())) {
                    continue;
                }
                $amount = Money::round(bcmul($this->normal($account, $net), $factor, Money::scale() + 6));
                if (! Money::isZero($amount)) {
                    $rows[] = ['account_id' => (string) $accountId, 'period' => $period, 'project_id' => null, 'cost_center_id' => null, 'amount' => $amount];
                }
            }
        }

        return $this->createWithRows($data, $rows);
    }

    /**
     * Replace a draft's lines from a CSV file (CSV_COLUMNS; empty month cells = 0; amounts with a dot decimal separator).
     * Errors are keyed `lines.{file line}`.
     */
    public function importCsv(string $id, string $path): Budget
    {
        try {
            $rows = Csv::read($path, ['account_code']);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['file' => [$e->getMessage()]]);
        }

        $lines = [];
        $errors = [];
        foreach ($rows as $number => $row) {
            $amounts = [];
            for ($m = 1; $m <= 12; $m++) {
                $cell = $row[sprintf('m%02d', $m)] ?? '';
                $amount = $cell === '' ? '0' : Csv::amount($cell);
                if ($amount === null) {
                    $errors["lines.{$number}"][] = Trans::get('budgets.errors.amount_invalid', ['period' => $m]);
                }
                $amounts[] = $amount ?? '0';
            }
            $lines[$number] = ['account_code' => $row['account_code'], 'project_id' => $row['project_id'] ?? null, 'cost_center_id' => $row['cost_center_id'] ?? null, 'amounts' => $amounts];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $this->replaceLines($id, $lines);
    }

    /** Lines as CSV rows (CSV_COLUMNS): one row per account x project x cost centre. @return list<array<string, string>> */
    public function exportRows(string $id): array
    {
        $budget = Budget::query()->with('lines')->findOrFail($id);
        $accounts = Account::query()->whereIn('id', $budget->lines->pluck('account_id')->unique()->all())->get()->keyBy(fn (Account $a) => (string) $a->id);

        $rows = [];
        foreach ($this->grouped($budget->lines) as $group) {
            $row = ['account_code' => (string) $accounts->get($group['account_id'])?->code, 'project_id' => (string) $group['project_id'], 'cost_center_id' => (string) $group['cost_center_id']];
            for ($m = 1; $m <= 12; $m++) {
                $row[sprintf('m%02d', $m)] = $group['amounts'][$m];
            }
            $rows[] = $row;
        }
        usort($rows, fn ($a, $b) => [$a['account_code'], $a['project_id'], $a['cost_center_id']] <=> [$b['account_code'], $b['project_id'], $b['cost_center_id']]);

        return $rows;
    }

    /**
     * Laporan Anggaran vs Realisasi for fiscal month $period (1..12, default 12): per budget line group, the month and
     * year-to-date budget, actual (posted movements in the account's normal-balance direction, closing and opening
     * balance journals excluded, filtered by the budget's entity / branch and the line's project / cost centre),
     * variance = actual - budget and variance % of budget (null when the budget is 0), plus the annual budget.
     * favourable: revenue above / expense below budget (null for balance-sheet accounts). Profit-or-loss accounts
     * with actuals but no budget line are listed with a zero budget. Dimensioned lines get exactly their project /
     * cost centre actuals; the account's undimensioned line (or an `is_remainder` row) gets the rest, so the totals equal
     * the profit or loss. Balance-sheet lines only with $includeBalanceSheet.
     */
    public function report(string $id, int $period = 12, bool $includeBalanceSheet = false): array
    {
        if ($period < 1 || $period > 12) {
            throw ValidationException::withMessages(['period' => [Trans::get('budgets.errors.period_invalid')]]);
        }
        $budget = Budget::query()->with('lines')->findOrFail($id);
        $accounts = Account::query()->get()->keyBy(fn (Account $a) => (string) $a->id);
        [$start] = app(ClosingService::class)->fiscalYearRange($budget->fiscal_year);
        $monthStart = $start->copy()->addMonthsNoOverflow($period - 1);
        $monthEnd = $monthStart->copy()->endOfMonth()->startOfDay();
        $filters = array_filter(['entity_id' => $budget->entity_id, 'branch_id' => $budget->branch_id], fn ($v) => $v !== null && $v !== '');

        $groups = array_filter($this->grouped($budget->lines), function (array $group) use ($accounts, $includeBalanceSheet) {
            $account = $accounts->get($group['account_id']);

            return $account && ($includeBalanceSheet || $this->type($account)->isProfitOrLoss());
        });

        // Actual movements per dimension combination (month and year to date).
        $actuals = [];
        $actual = function (?string $project, ?string $costCenter) use (&$actuals, $filters, $start, $monthStart, $monthEnd) {
            $key = $project.'|'.$costCenter;
            $dims = $filters + array_filter(['project_id' => $project, 'cost_center_id' => $costCenter], fn ($v) => $v !== null);

            return $actuals[$key] ??= ['month' => $this->movements($monthStart, $monthEnd, $dims), 'ytd' => $this->movements($start, $monthEnd, $dims)];
        };

        $budgeted = array_flip(array_column($groups, 'account_id'));
        foreach ($actual(null, null)['ytd'] as $accountId => $net) {
            $account = $accounts->get((string) $accountId);
            if ($account && ! isset($budgeted[(string) $accountId]) && $this->type($account)->isProfitOrLoss() && ! Money::isZero($net)) {
                $groups[] = ['account_id' => (string) $accountId, 'project_id' => null, 'cost_center_id' => null, 'amounts' => array_fill(1, 12, Money::of(0))];
            }
        }

        // Per account: a line with a project / cost centre gets the actuals of exactly those dimensions; the line
        // without dimensions gets the account total minus those (a remainder row "sisa" when the budget has none), so
        // every account's rows add up to its ledger movement and the totals equal the profit or loss.
        $total = $actual(null, null);
        $byAccount = [];
        foreach ($groups as $i => $group) {
            $byAccount[$group['account_id']][] = $i;
        }
        foreach ($byAccount as $accountId => $indexes) {
            $rest = ['month' => Money::of($total['month'][$accountId] ?? 0), 'ytd' => Money::of($total['ytd'][$accountId] ?? 0)];
            $plain = null;
            foreach ($indexes as $i) {
                if ($groups[$i]['project_id'] === null && $groups[$i]['cost_center_id'] === null) {
                    $plain = $i;

                    continue;
                }
                $found = $actual($groups[$i]['project_id'], $groups[$i]['cost_center_id']);
                foreach (['month', 'ytd'] as $span) {
                    $groups[$i]['actual'][$span] = Money::of($found[$span][$accountId] ?? 0);
                    $rest[$span] = Money::sub($rest[$span], $groups[$i]['actual'][$span]);
                }
            }
            if ($plain === null && (! Money::isZero($rest['month']) || ! Money::isZero($rest['ytd']))) {
                $groups[] = ['account_id' => (string) $accountId, 'project_id' => null, 'cost_center_id' => null, 'amounts' => array_fill(1, 12, Money::of(0)), 'remainder' => true];
                $plain = array_key_last($groups);
            }
            if ($plain !== null) {
                $groups[$plain]['actual'] = $rest;
            }
        }

        $rows = [];
        $totals = [];
        foreach ($groups as $group) {
            $account = $accounts->get($group['account_id']);
            $type = $this->type($account);
            $element = $type->element();
            $budgetMonth = $group['amounts'][$period];
            $budgetYtd = Money::sum(array_slice($group['amounts'], 0, $period));
            $actualMonth = $this->normal($account, $group['actual']['month'] ?? '0');
            $actualYtd = $this->normal($account, $group['actual']['ytd'] ?? '0');
            $varianceYtd = Money::sub($actualYtd, $budgetYtd);

            $rows[] = [
                'code' => (string) $account->code,
                'account' => (string) $account->name,
                'account_id' => $group['account_id'],
                'element_key' => $element,
                'element' => Trans::get('budgets.elements.'.$element),
                'project_id' => $group['project_id'],
                'cost_center_id' => $group['cost_center_id'],
                // Actuals of the account outside its dimensioned lines, when the budget has no line without dimensions.
                'is_remainder' => (bool) ($group['remainder'] ?? false),
                'budget_period' => $budgetMonth,
                'actual_period' => $actualMonth,
                'variance_period' => Money::sub($actualMonth, $budgetMonth),
                'variance_period_percent' => $this->percent(Money::sub($actualMonth, $budgetMonth), $budgetMonth),
                'budget_ytd' => $budgetYtd,
                'actual_ytd' => $actualYtd,
                'variance_ytd' => $varianceYtd,
                'variance_ytd_percent' => $this->percent($varianceYtd, $budgetYtd),
                'budget_annual' => Money::sum($group['amounts']),
                'favourable' => $type->isProfitOrLoss() ? ($element === 'revenue' ? Money::cmp($varianceYtd, '0') >= 0 : Money::cmp($varianceYtd, '0') <= 0) : null,
            ];

            foreach (['budget_period' => $budgetMonth, 'actual_period' => $actualMonth, 'budget_ytd' => $budgetYtd, 'actual_ytd' => $actualYtd, 'budget_annual' => Money::sum($group['amounts'])] as $column => $value) {
                $totals[$element][$column] = Money::add($totals[$element][$column] ?? '0', $value);
            }
        }
        usort($rows, fn ($a, $b) => [$a['code'], (string) $a['project_id'], (string) $a['cost_center_id']] <=> [$b['code'], (string) $b['project_id'], (string) $b['cost_center_id']]);

        // Laba (rugi): revenue - expense, budget against actual.
        $zero = ['budget_period' => '0', 'actual_period' => '0', 'budget_ytd' => '0', 'actual_ytd' => '0', 'budget_annual' => '0'];
        $revenue = ($totals['revenue'] ?? []) + $zero;
        $expense = ($totals['expense'] ?? []) + $zero;
        $profit = [];
        foreach (array_keys($zero) as $column) {
            $profit[$column] = Money::sub(Money::of($revenue[$column]), Money::of($expense[$column]));
        }
        $profit['variance_ytd'] = Money::sub($profit['actual_ytd'], $profit['budget_ytd']);
        $profit['variance_ytd_percent'] = $this->percent($profit['variance_ytd'], $profit['budget_ytd']);

        return [
            'report' => 'budget_vs_actual',
            'title' => Trans::get('budgets.title'),
            'budget' => ['id' => (string) $budget->id, 'name' => $budget->name, 'fiscal_year' => $budget->fiscal_year, 'version' => $budget->version, 'status' => $budget->status->value, 'entity_id' => $budget->entity_id, 'branch_id' => $budget->branch_id],
            'period' => $period,
            'period_start' => $monthStart->toDateString(),
            'period_end' => $monthEnd->toDateString(),
            'ytd_start' => $start->toDateString(),
            'rows' => $rows,
            'totals' => array_map(fn (array $t) => array_map(fn ($v) => Money::of($v), $t), $totals) + ['laba_rugi' => $profit],
        ];
    }

    // ------------------------------------------------------------------ internals

    protected function createWithRows(array $data, array $rows): Budget
    {
        $header = $this->validateHeader($data, true);

        return $this->transaction(function () use ($header, $rows) {
            $budget = Budget::create($header + ['version' => $this->nextVersion($header), 'status' => BudgetStatus::DRAFT]);
            $merged = [];
            foreach ($rows as $row) {
                $key = implode('|', [$row['account_id'], $row['period'], $row['project_id'], $row['cost_center_id']]);
                $merged[$key] = isset($merged[$key]) ? ['amount' => Money::add($merged[$key]['amount'], $row['amount'])] + $merged[$key] : $row;
            }
            $this->writeLines($budget, array_values($merged));

            return $budget->load('lines');
        });
    }

    protected function writeLines(Budget $budget, array $rows): void
    {
        foreach ($rows as $row) {
            if (! Money::isZero($row['amount'])) {
                BudgetLine::create($row + ['budget_id' => $budget->id]);
            }
        }
    }

    protected function validateHeader(array $data, bool $creating): array
    {
        $validator = validator($data, [
            'fiscal_year' => [$creating ? 'required' : 'prohibited', 'integer', 'min:2000', 'max:2999'],
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:255'],
            'entity_id' => ['nullable', 'string', 'max:64'],
            'branch_id' => ['nullable', 'string', 'max:64'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        return array_intersect_key($validator->validate(), array_flip(['fiscal_year', 'name', 'entity_id', 'branch_id', 'notes']));
    }

    /** @return list<array{account_id: string, period: int, project_id: ?string, cost_center_id: ?string, amount: string}> */
    protected function validateLines(array $lines): array
    {
        $errors = [];
        $rows = [];
        $seen = [];
        $dimensioned = [];
        foreach ($lines as $index => $line) {
            $at = "lines.{$index}";
            if (! is_array($line)) {
                $errors[$at][] = Trans::get('budgets.errors.line_invalid');

                continue;
            }
            $account = $this->account($line);
            if (! $account) {
                $errors[$at][] = Trans::get('budgets.errors.account_invalid');

                continue;
            }
            $amounts = $this->amounts($line);
            if ($amounts === null) {
                $errors[$at][] = Trans::get('budgets.errors.amounts_invalid');

                continue;
            }
            $project = $this->dimension($line['project_id'] ?? null);
            $costCenter = $this->dimension($line['cost_center_id'] ?? null);
            $key = $account->id.'|'.$project.'|'.$costCenter;
            if (isset($seen[$key])) {
                $errors[$at][] = Trans::get('budgets.errors.duplicate', ['code' => $account->code]);

                continue;
            }
            $seen[$key] = true;
            // Dimensioned lines of one account must not overlap ((P1, C1) vs (P1, -)): the report would count the same
            // actuals on both rows. Only the line without any dimension takes the remainder.
            if ($project !== null || $costCenter !== null) {
                foreach ($dimensioned[$account->id] ?? [] as [$p, $c]) {
                    if (($p === null || $project === null || $p === $project) && ($c === null || $costCenter === null || $c === $costCenter)) {
                        $errors[$at][] = Trans::get('budgets.errors.overlap', ['code' => $account->code]);

                        continue 2;
                    }
                }
                $dimensioned[$account->id][] = [$project, $costCenter];
            }
            foreach ($amounts as $period => $amount) {
                $rows[] = ['account_id' => (string) $account->id, 'period' => $period, 'project_id' => $project, 'cost_center_id' => $costCenter, 'amount' => $amount];
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $rows;
    }

    protected function account(array $line): ?Account
    {
        $id = $line['account_id'] ?? null;
        $code = $line['account_code'] ?? null;
        $account = is_scalar($id) && $id !== '' ? Account::query()->find((string) $id)
            : (is_scalar($code) && $code !== '' ? Account::query()->where('code', (string) $code)->first() : null);

        return $account && $account->is_postable ? $account : null;
    }

    /** @return array<int, string>|null fiscal month (1..12) => amount */
    protected function amounts(array $line): ?array
    {
        $decimal = fn ($v) => (is_int($v) || is_float($v) || is_string($v)) && preg_match('/^[+-]?(\d+(\.\d*)?|\.\d+)$/', trim((string) $v)) === 1;

        if (array_key_exists('amounts', $line)) {
            $values = $line['amounts'];
            if (! is_array($values) || count($values) !== 12 || array_filter($values, fn ($v) => ! $decimal($v)) !== []) {
                return null;
            }

            return array_combine(range(1, 12), array_map(fn ($v) => Money::of(trim((string) $v)), array_values($values)));
        }

        if (! $decimal($line['annual'] ?? null)) {
            return null;
        }
        $annual = Money::of(trim((string) $line['annual']));
        $spread = $line['spread'] ?? 'even';
        if ($spread === 'even') {
            $weights = array_fill(0, 12, '1');
        } elseif ($spread === 'pattern' && is_array($line['pattern'] ?? null) && count($line['pattern']) === 12
            && array_filter($line['pattern'], fn ($w) => ! $decimal($w) || bccomp(trim((string) $w), '0', 6) < 0) === []) {
            $weights = array_map(fn ($w) => trim((string) $w), array_values($line['pattern']));
        } else {
            return null;
        }
        $total = array_reduce($weights, fn ($carry, $w) => bcadd($carry, $w, 6), '0');
        if (bccomp($total, '0', 6) <= 0) {
            return null;
        }

        $amounts = [];
        $last = max(array_keys(array_filter($weights, fn ($w) => bccomp($w, '0', 6) > 0)));
        $allocated = '0';
        foreach ($weights as $i => $weight) {
            $amounts[$i + 1] = $i === $last ? '0' : Money::round(bcdiv(bcmul($annual, $weight, Money::scale() + 6), $total, Money::scale() + 6));
            $allocated = Money::add($allocated, $amounts[$i + 1]);
        }
        $amounts[$last + 1] = Money::sub($annual, $allocated);

        return $amounts;
    }

    /** @return list<array{account_id: string, project_id: ?string, cost_center_id: ?string, amounts: array<int, string>}> */
    protected function grouped(Collection $lines): array
    {
        $groups = [];
        foreach ($lines as $line) {
            $key = $line->account_id.'|'.$line->project_id.'|'.$line->cost_center_id;
            $groups[$key] ??= ['account_id' => (string) $line->account_id, 'project_id' => $line->project_id, 'cost_center_id' => $line->cost_center_id, 'amounts' => array_fill(1, 12, Money::of(0))];
            $groups[$key]['amounts'][(int) $line->period] = Money::add($groups[$key]['amounts'][(int) $line->period], Money::of($line->getRawOriginal('amount')));
        }

        return array_values($groups);
    }

    /** Posted debit - credit per account in [from, to], closing and opening-balance journals excluded. */
    protected function movements(Carbon $from, Carbon $to, array $filters): array
    {
        return app(StatementService::class)->totals($from, $to, $filters, true, null, false, true);
    }

    /** debit - credit turned into the account's normal-balance direction. */
    protected function normal(Account $account, string $net): string
    {
        return $account->normal_balance === 'credit' ? Money::sub('0', Money::of($net)) : Money::of($net);
    }

    protected function percent(string $variance, string $budget): ?string
    {
        return Money::isZero($budget) ? null : Money::round(bcdiv(bcmul($variance, '100', 6), $budget, 6));
    }

    protected function factor(array $data): string
    {
        $percent = $data['adjust_percent'] ?? 0;
        if (! is_numeric($percent) || bccomp((string) $percent, '-100', 6) < 0) {
            throw ValidationException::withMessages(['adjust_percent' => [Trans::get('budgets.errors.adjust_invalid')]]);
        }

        return bcadd('1', bcdiv((string) $percent, '100', 8), 8);
    }

    protected function type(Account $account): AccountType
    {
        return AccountType::tryFrom((string) $account->account_type) ?? AccountType::ASSET;
    }

    /** Next version per fiscal year x entity x branch x name (a concurrent duplicate hits the unique key: 409). */
    protected function nextVersion(array $scope): int
    {
        return (int) Budget::query()->where('fiscal_year', $scope['fiscal_year'])->where('name', $scope['name'])
            ->where('entity_id', (string) ($scope['entity_id'] ?? ''))->where('branch_id', (string) ($scope['branch_id'] ?? ''))
            ->max('version') + 1;
    }

    protected function locked(string $id): Budget
    {
        return Budget::query()->lockForUpdate()->findOrFail($id);
    }

    protected function lockedDraft(string $id, string $action): Budget
    {
        $budget = $this->locked($id);
        if ($budget->status !== BudgetStatus::DRAFT) {
            throw new BudgetNotEditableException($budget->status->value, $action);
        }

        return $budget;
    }

    protected function dimension(mixed $value): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? mb_substr(trim((string) $value), 0, 64) : null;
    }

    protected function transaction(Closure $callback)
    {
        try {
            return DB::connection(app(AccountingConnectionResolver::class)->resolveTransactionDataConnection())->transaction($callback);
        } catch (UniqueConstraintViolationException) {
            throw new BudgetConflictException;
        }
    }
}
