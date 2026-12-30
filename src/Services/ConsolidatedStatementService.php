<?php

namespace ESolution\LaravelAccounting\Services;

use Closure;
use ESolution\LaravelAccounting\Contracts\TenantRunner;
use ESolution\LaravelAccounting\Exceptions\AccountingException;
use ESolution\LaravelAccounting\Models\AccountRole;
use ESolution\LaravelAccounting\Support\AccountingCache;
use ESolution\LaravelAccounting\Support\AccountingTenancy;
use ESolution\LaravelAccounting\Support\Money;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Combined statements across tenants (5.2 G7a, docs/consolidated-reports.md): every tenant's own SAK statement
 * (StatementService, run inside the tenant by the TenantRunner) added up per account, with one column per tenant
 * and a total. Simple aggregation, no elimination of intra-group balances or transactions and no non-controlling
 * interest: the output is labelled "Gabungan" (combined), never "Konsolidasian" (PSAK 110), see the docs.
 *
 * Rows are matched across tenants by account code (group_by=code, default) or by the account's role
 * (group_by=role: accounts mapped to the same role key merge even when their codes differ; unmapped accounts
 * fall back to the code). Section totals never depend on the matching: they are the sums of each tenant's own
 * statement totals.
 *
 * A tenant that fails is reported in tenants[] with status failed and its error, never silently dropped;
 * complete = false and the totals cover the succeeded tenants only.
 */
class ConsolidatedStatementService
{
    public const CACHE_TAG = 'accounting_consolidated';

    public const GROUP_BY = ['code', 'role'];

    public function __construct(protected StatementService $statements) {}

    /** Laporan Posisi Keuangan Gabungan. */
    public function financialPosition(array $tenants, string|Carbon $asOf, string|Carbon|null $compareAsOf = null, array $filters = [], array $options = []): array
    {
        $filters = self::dimensionFilters($filters);
        $args = [$this->date($asOf), $this->date($compareAsOf), $filters, $options['tier'] ?? null];

        return $this->combineRows('financial_position', $tenants, $args, $options,
            fn () => $this->statements->financialPosition($args[0], $args[1], $filters, $args[3]));
    }

    /** Laporan Laba Rugi (dan Penghasilan Komprehensif Lain) Gabungan. */
    public function profitOrLoss(array $tenants, string|Carbon $start, string|Carbon $end, string|Carbon|null $compareStart = null, string|Carbon|null $compareEnd = null, array $filters = [], array $options = []): array
    {
        $filters = self::dimensionFilters($filters);
        $args = [$this->date($start), $this->date($end), $this->date($compareStart), $this->date($compareEnd), $filters, $options['tier'] ?? null];

        return $this->combineRows('profit_or_loss', $tenants, $args, $options,
            fn () => $this->statements->profitOrLoss($args[0], $args[1], $args[2], $args[3], $filters, $args[5]));
    }

    /** Neraca Saldo Gabungan: per account net saldo awal / saldo akhir, summed mutasi. */
    public function trialBalance(array $tenants, string|Carbon $start, string|Carbon $end, array $filters = [], array $options = []): array
    {
        $groupBy = $this->groupBy($options);
        $filters = self::dimensionFilters($filters);
        $args = [$this->date($start), $this->date($end), $filters];
        $run = $this->forEachTenant($tenants, fn () => [
            'statement' => $this->statements->trialBalance($args[0], $args[1], $filters),
            'roles' => $groupBy === 'role' ? $this->roleMap() : [],
        ], $this->cacheKey('trial_balance', $args, $groupBy, $options));

        $fields = ['opening_debit', 'opening_credit', 'movement_debit', 'movement_credit', 'closing_debit', 'closing_credit'];
        /** @var array<string, array<string, mixed>> $merged */
        $merged = [];
        $first = null;
        foreach ($run['results'] as $tenant => $result) {
            $first ??= $result['statement'];
            foreach ($result['statement']['rows'] as $row) {
                $role = $result['roles'][(string) $row['account_id']] ?? null;
                // Account type is part of the key: a legacy chart (e.g. 4xx = equity) never merges into another tenant's 4xx revenue.
                $identity = $role !== null ? 'role:'.$role : 'code:'.$row['code'];
                $key = $identity.'|'.$row['account_type'];
                $merged[$key] ??= ['identity' => $identity, 'code' => $row['code'], 'name' => $role !== null ? $this->roleLabel($role) : $row['name'], 'role' => $role,
                    'account_type' => $row['account_type'], 'normal_balance' => $row['normal_balance'], 'opening' => '0.00', 'closing' => '0.00',
                    'movement_debit' => '0.00', 'movement_credit' => '0.00', 'tenants' => [], 'codes' => [], 'names' => []];
                $m = &$merged[$key];
                $m['opening'] = Money::add($m['opening'], Money::sub($row['opening_debit'], $row['opening_credit']));
                $m['closing'] = Money::add($m['closing'], Money::sub($row['closing_debit'], $row['closing_credit']));
                $m['movement_debit'] = Money::add($m['movement_debit'], $row['movement_debit']);
                $m['movement_credit'] = Money::add($m['movement_credit'], $row['movement_credit']);
                $m['tenants'][$tenant] = array_intersect_key($row, array_flip($fields));
                $m['names'][$tenant] = $row['name'];
                if ($role !== null) {
                    $m['codes'][$tenant] = $row['code'];
                }
                unset($m);
            }
        }
        uasort($merged, fn (array $a, array $b) => [$a['code'], $a['account_type']] <=> [$b['code'], $b['account_type']]);
        $types = [];
        foreach ($merged as $m) {
            $types[$m['identity']][$m['account_type']] = true;
        }

        $sums = array_fill_keys($fields, '0.00');
        $zero = array_fill_keys($fields, '0.00');
        $rows = [];
        foreach ($merged as $m) {
            $row = ['code' => $m['code'], 'name' => $m['name']] + ($m['role'] !== null ? ['role' => $m['role'], 'codes' => $m['codes']] : []) + [
                'account_type' => $m['account_type'], 'normal_balance' => $m['normal_balance'],
                'opening_debit' => $this->debitSide($m['opening']), 'opening_credit' => $this->creditSide($m['opening']),
                'movement_debit' => $m['movement_debit'], 'movement_credit' => $m['movement_credit'],
                'closing_debit' => $this->debitSide($m['closing']), 'closing_credit' => $this->creditSide($m['closing']),
                // The same code (or role) has another account type in some tenant: shown as separate rows, flagged.
                'type_conflict' => count($types[$m['identity']]) > 1,
            ] + $this->nameConflict($m['names']);
            foreach ($fields as $field) {
                $sums[$field] = Money::add($sums[$field], $row[$field]);
            }
            $row['tenants'] = array_map(fn (string $t) => $m['tenants'][$t] ?? $zero, array_combine(array_keys($run['results']), array_keys($run['results'])));
            $rows[] = $row;
        }

        return $this->envelope('trial_balance', $run, $groupBy, [
            'period' => $first['period'] ?? ['start_date' => $args[0], 'end_date' => $args[1]],
            'columns' => $first['columns'] ?? [],
            'filters' => $first['filters'] ?? [],
            'rows' => $rows,
            'totals' => $sums,
            'tenant_totals' => array_map(fn (array $r) => $r['statement']['totals'], $run['results']),
            'checks' => ['is_balanced' => Money::cmp($sums['closing_debit'], $sums['closing_credit']) === 0
                && Money::cmp($sums['movement_debit'], $sums['movement_credit']) === 0
                && Money::cmp($sums['opening_debit'], $sums['opening_credit']) === 0],
        ]);
    }

    /**
     * Run $report inside each tenant (TenantRunner), in order. A failing tenant is recorded, the others still run.
     * $cacheKey: cache each tenant's result (accounting.consolidation.cache_ttl seconds, tagged stores only) until
     * that tenant posts or reverses a journal (forget()).
     *
     * @param  list<string>  $tenants
     * @return array{results: array<string, mixed>, tenants: list<array{tenant: string, status: string, error?: string}>, complete: bool}
     */
    public function forEachTenant(array $tenants, Closure $report, ?string $cacheKey = null): array
    {
        $tenants = $this->validateTenants($tenants);
        $runner = app(TenantRunner::class);
        $results = [];
        $statuses = [];

        foreach ($tenants as $tenant) {
            try {
                $results[$tenant] = $runner->run($tenant, fn () => $cacheKey === null ? $report() : AccountingCache::remember(
                    [self::CACHE_TAG, self::CACHE_TAG.'_tenant_'.$tenant], $cacheKey.':'.$tenant, $report, (int) config('accounting.consolidation.cache_ttl')
                ));
                $statuses[] = ['tenant' => $tenant, 'status' => 'succeeded'];
            } catch (Throwable $e) {
                $statuses[] = ['tenant' => $tenant, 'status' => 'failed', 'error' => $this->errorMessage($e)];
            }
        }

        return ['results' => $results, 'tenants' => $statuses, 'complete' => count($results) === count($tenants)];
    }

    /** The dimension filters StatementService applies (entity_id, branch_id, project_id, cost_center_id), non-empty. */
    public static function dimensionFilters(array $filters): array
    {
        return array_filter(array_intersect_key($filters, StatementService::DIMENSIONS), fn ($v) => $v !== null && $v !== '');
    }

    /** Drop cached consolidated results of one tenant (null = all tenants). Wired to JournalPosted / JournalReversed. */
    public function forget(?string $tenant = null): void
    {
        AccountingCache::flush([$tenant === null || $tenant === '' ? self::CACHE_TAG : self::CACHE_TAG.'_tenant_'.$tenant]);
    }

    /**
     * Account / role save hook: forget the model's tenant (column: its tenant_id; connection: the initialized tenant),
     * every tenant when none is known. Never throws: a maintenance save outside a tenant must not abort.
     */
    public function forgetFor(Model $model): void
    {
        try {
            $tenant = AccountingTenancy::columnMode() ? (string) $model->getAttribute(AccountingTenancy::COLUMN) : AccountingTenancy::current();
        } catch (Throwable) {
            $tenant = null;
        }
        $this->forget($tenant === '' ? null : $tenant);
    }

    // ------------------------------------------------------------------ merging

    protected function combineRows(string $name, array $tenants, array $args, array $options, Closure $statement): array
    {
        $groupBy = $this->groupBy($options);
        $run = $this->forEachTenant($tenants, fn () => [
            'statement' => $statement(),
            'roles' => $groupBy === 'role' ? $this->roleMap() : [],
        ], $this->cacheKey($name, $args, $groupBy, $options));

        /** @var list<string> $order */
        $order = [];
        $rows = [];
        $first = null;
        foreach ($run['results'] as $tenant => $result) {
            $first ??= $result['statement'];
            $previous = null;
            $context = '';
            foreach ($result['statement']['rows'] as $row) {
                if ($row['type'] === 'heading') {
                    $context = $row['key'];
                }
                $role = isset($row['account_id']) ? ($result['roles'][(string) $row['account_id']] ?? null) : null;
                $key = match (true) {
                    ! isset($row['account_id']) => $row['type'].':'.($row['key'] ?? $row['label']),
                    $role !== null => $context.'|role:'.$role,
                    default => $context.'|code:'.$row['code'],
                };
                if (! isset($rows[$key])) {
                    $rows[$key] = array_diff_key($row, ['account_id' => 1, 'amounts' => 1])
                        + ($role !== null ? ['role' => $role, 'label' => $this->roleLabel($role)] : []);
                    // Ordered merge: a row first seen in a later tenant goes right after its predecessor there.
                    $position = $previous === null ? 0 : array_search($previous, $order, true) + 1;
                    array_splice($order, $position, 0, [$key]);
                }
                if ($role !== null) {
                    $rows[$key]['codes'][$tenant] = $row['code'];
                } elseif (isset($row['account_id'])) {
                    $rows[$key]['names'][$tenant] = $row['label'];
                }
                if (isset($row['amounts'])) {
                    $rows[$key]['tenants'][$tenant] = isset($rows[$key]['tenants'][$tenant]) ? $this->add($rows[$key]['tenants'][$tenant], $row['amounts']) : $row['amounts'];
                }
                $previous = $key;
            }
        }

        $succeeded = array_keys($run['results']);
        $zero = ['current' => '0.00', 'comparative' => '0.00'];
        $merged = [];
        foreach ($order as $key) {
            $row = $rows[$key];
            if (isset($row['names'])) {
                $names = $row['names'];
                unset($row['names']);
                $row += $this->nameConflict($names);
            }
            if ($row['type'] !== 'heading') {
                $perTenant = array_combine($succeeded, array_map(fn (string $t) => $row['tenants'][$t] ?? $zero, $succeeded));
                unset($row['tenants']);
                $row['amounts'] = array_reduce($perTenant, fn (array $sum, array $a) => $this->add($sum, $a), $zero);
                $row['tenants'] = $perTenant;
            }
            $merged[] = $row;
        }

        $totals = [];
        foreach ($run['results'] as $result) {
            foreach ($result['statement']['totals'] as $key => $amounts) {
                $totals[$key] = isset($totals[$key]) ? $this->add($totals[$key], $amounts) : $amounts;
            }
        }
        $checks = $name === 'financial_position' && isset($totals['total_aset'], $totals['total_liabilitas_dan_ekuitas'])
            ? ['is_balanced' => array_map(fn ($c) => Money::cmp($totals['total_aset'][$c], $totals['total_liabilitas_dan_ekuitas'][$c]) === 0, ['current' => 'current', 'comparative' => 'comparative'])]
            : [];

        $tier = $first['tier'] ?? null;

        return $this->envelope($name === 'profit_or_loss' && $tier === 'sak_emkm' ? 'profit_or_loss_emkm' : $name, $run, $groupBy, [
            'tier' => $tier,
            'currency' => $first['currency'] ?? 'IDR',
            'columns' => $first['columns'] ?? [],
            'filters' => $first['filters'] ?? [],
            'rows' => $merged,
            'totals' => $totals,
            'tenant_totals' => array_map(fn (array $r) => $r['statement']['totals'], $run['results']),
            'checks' => $checks,
        ], $name);
    }

    protected function envelope(string $titleKey, array $run, string $groupBy, array $body, ?string $name = null): array
    {
        return [
            'statement' => 'consolidated_'.($name ?? $titleKey),
            'title' => $this->label('titles.'.$titleKey),
            'basis' => 'aggregation',
            'eliminations' => false,
            'note' => $this->label('note'),
            'group_by' => $groupBy,
            'tenants' => $run['tenants'],
            'complete' => $run['complete'],
        ] + $body;
    }

    /**
     * account id => role key (default scope), for group_by=role. An account with several roles takes a required role
     * first (AccountRoleService::requiredRoles()), then the alphabetically first.
     */
    protected function roleMap(): array
    {
        $required = array_flip(app(AccountRoleService::class)->requiredRoles());
        $roles = AccountRole::query()->where('scope_type', '')->get(['role_key', 'account_id'])
            ->sortBy(fn (AccountRole $r) => [isset($required[$r->role_key]) ? 0 : 1, (string) $r->role_key]);
        $map = [];
        foreach ($roles as $role) {
            $map[(string) $role->account_id] ??= (string) $role->role_key;
        }

        return $map;
    }

    /** {name_conflict} and, when tenants name the account differently, {names: tenant => name}. */
    protected function nameConflict(array $names): array
    {
        $conflict = count(array_unique($names)) > 1;

        return ['name_conflict' => $conflict] + ($conflict ? ['names' => $names] : []);
    }

    protected function roleLabel(string $role): string
    {
        return app(AccountRoleService::class)->label($role);
    }

    // ------------------------------------------------------------------ helpers

    /** @return list<string> */
    protected function validateTenants(array $tenants): array
    {
        $max = max(1, (int) config('accounting.consolidation.max_tenants', 100));
        validator(['tenants' => $tenants], [
            'tenants' => ['required', 'array', 'list', 'max:'.$max],
            'tenants.*' => ['required', 'string', 'max:191'],
        ], [], ['tenants' => Trans::get('consolidation.attributes.tenants')])->validate();

        return array_values(array_unique($tenants));
    }

    protected function cacheKey(string $name, array $args, string $groupBy, array $options): ?string
    {
        if (! (int) config('accounting.consolidation.cache_ttl') || ($options['cache'] ?? true) === false) {
            return null;
        }

        return 'consolidated:'.$name.':'.sha1(json_encode([$args, $groupBy, config('accounting.default_language')]) ?: '');
    }

    protected function groupBy(array $options): string
    {
        $groupBy = $options['group_by'] ?? 'code';
        if (! in_array($groupBy, self::GROUP_BY, true)) {
            throw ValidationException::withMessages(['group_by' => [Trans::get('consolidation.group_by_invalid')]]);
        }

        return $groupBy;
    }

    /** Safe, user-readable reason; unexpected errors are reported and replaced by a generic message. */
    protected function errorMessage(Throwable $e): string
    {
        if ($e instanceof ValidationException) {
            return (string) (collect($e->errors())->flatten()->first() ?? $e->getMessage());
        }
        if ($e instanceof AccountingException || $e instanceof AuthorizationException || $e instanceof HttpExceptionInterface) {
            return $e->getMessage();
        }
        report($e);

        return Trans::get('consolidation.tenant_failed');
    }

    protected function date(string|Carbon|null $date): ?string
    {
        return $date === null || $date === '' ? null : Carbon::parse($date)->toDateString();
    }

    protected function add(array $a, array $b): array
    {
        foreach ($b as $key => $value) {
            $a[$key] = Money::add($a[$key] ?? '0', $value);
        }

        return $a;
    }

    protected function debitSide(string $balance): string
    {
        return Money::cmp($balance, '0') > 0 ? Money::of($balance) : Money::of(0);
    }

    protected function creditSide(string $balance): string
    {
        return Money::cmp($balance, '0') < 0 ? Money::sub('0', $balance) : Money::of(0);
    }

    protected function label(string $key): string
    {
        // Captions follow accounting.default_language like the single-tenant statements.
        return (string) __('accounting::consolidation.'.$key, [], (string) config('accounting.default_language', 'id'));
    }
}
