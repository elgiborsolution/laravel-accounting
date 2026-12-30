<?php

namespace ESolution\LaravelAccounting\Services;

use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\LaravelAccounting\Database\Seeders\TaxCodeSeeder;
use ESolution\LaravelAccounting\Enums\AccountType;
use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\AccountCategory;
use ESolution\LaravelAccounting\Models\AccountRole;
use ESolution\LaravelAccounting\Models\AuditLog;
use ESolution\LaravelAccounting\Models\FiscalPeriod;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Models\JournalEntryDetail;
use ESolution\LaravelAccounting\Models\JournalTaxLine;
use ESolution\LaravelAccounting\Models\Service;
use ESolution\LaravelAccounting\Models\ServiceAccount;
use ESolution\LaravelAccounting\Models\TaxCode;
use ESolution\LaravelAccounting\Support\AccountingCache;
use ESolution\LaravelAccounting\Support\AccountingConnectionResolver;
use ESolution\LaravelAccounting\Support\AccountingTableResolver;
use ESolution\LaravelAccounting\Support\AccountingTenancy;
use ESolution\LaravelAccounting\Support\Coa\CoaTemplate;
use ESolution\LaravelAccounting\Support\DateRange;
use ESolution\LaravelAccounting\Support\LedgerDatabaseGuards;
use ESolution\LaravelAccounting\Support\Money;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Database\Connection;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Health check of an installed ledger (`accounting:doctor`, gap I4). Each finding: code, severity
 * (ok | warning | error), title, message, hint (Indonesian by default, accounting.locale), details.
 * Read-only: never writes.
 */
class DoctorService
{
    /** laravel-authentication's permission model, checked when that package is installed. */
    public static string $permissionModel = 'ElgiborSolution\\Authentication\\Models\\Permission';

    /** Months scanned by balance_drift without $deep (ending at the last posting). */
    public const DRIFT_SAMPLE_MONTHS = 3;

    protected array $findings = [];

    /** @return list<array{code: string, severity: string, title: string, message: string, hint: ?string, details: array}> */
    public function run(bool $deep = false): array
    {
        $this->findings = [];

        if (! $this->schema()) {
            return $this->findings;
        }

        $this->cacheTags();
        $this->databaseGuards();
        $this->permissions();

        if (! $this->tenancy()) {
            return $this->findings;
        }

        $this->requiredRoles();
        $this->mappedAccounts();
        $this->servicesWithoutMappings();
        $this->saldoLaba();
        $this->retainedEarningsFallback();
        $this->accountAttributes();
        $this->fiscalPeriods();
        $this->closedYearProfitAndLoss();
        $this->unbalancedJournals($deep);
        $this->balanceDrift($deep);
        $this->taxCodes();
        $this->taxServices();
        $this->subledgerControl();
        $this->closingRuns();

        return $this->findings;
    }

    public static function hasErrors(array $findings): bool
    {
        return in_array('error', array_column($findings, 'severity'), true);
    }

    // ------------------------------------------------------------------ checks

    protected function schema(): bool
    {
        $missing = [];
        foreach ([AccountCategory::class, Account::class, Service::class, ServiceAccount::class, AccountRole::class, TaxCode::class, JournalEntry::class, JournalEntryDetail::class, FiscalPeriod::class, JournalTaxLine::class, AuditLog::class] as $class) {
            $model = new $class;
            if (! $model->getConnection()->getSchemaBuilder()->hasTable($model->getTable())) {
                $missing[] = $model->getTable();
            }
        }
        $daily = app(AccountingTableResolver::class)->table('daily_balances');
        if (! $this->transactionDb()->getSchemaBuilder()->hasTable($daily)) {
            $missing[] = $daily;
        }

        return $this->add('schema', $missing === [] ? 'ok' : 'error', ['tables' => implode(', ', $missing)], ['missing_tables' => $missing]);
    }

    protected function tenancy(): bool
    {
        if (! AccountingTenancy::columnMode()) {
            $stamped = Account::query()->where(AccountingTenancy::COLUMN, '!=', '')->exists()
                || JournalEntry::query()->where(AccountingTenancy::COLUMN, '!=', '')->exists();

            // A config published by 3.x/4.x keeps its own tenancy block without `mode` (connection is assumed).
            $modeMissing = config('accounting.tenancy.mode') === null;
            $this->add('tenancy', $stamped || $modeMissing ? 'warning' : 'ok', [], [], $stamped ? 'connection_stamped' : ($modeMissing ? 'mode_missing' : null));

            return true;
        }

        $noColumn = [];
        foreach ([Account::class, AccountCategory::class, Service::class, ServiceAccount::class, AccountRole::class, TaxCode::class, JournalEntry::class, JournalEntryDetail::class, FiscalPeriod::class, JournalTaxLine::class] as $class) {
            $model = new $class;
            if (! $model->getConnection()->getSchemaBuilder()->hasColumn($model->getTable(), AccountingTenancy::COLUMN)) {
                $noColumn[] = $model->getTable();
            }
        }
        if ($noColumn !== []) {
            return $this->add('tenancy', 'error', ['tables' => implode(', ', $noColumn)], ['tables_without_tenant_id' => $noColumn], 'column_missing');
        }

        $tenant = app(TenantResolver::class)->current();
        if ($tenant === null || $tenant === '') {
            $this->add('tenancy', 'warning', [], [], 'no_tenant');

            return false;
        }

        return $this->add('tenancy', 'ok', [], ['tenant' => $tenant]);
    }

    protected function requiredRoles(): void
    {
        $roles = app(AccountRoleService::class);
        $unmapped = array_values(array_filter($roles->requiredRoles(), fn ($role) => $roles->resolve($role) === null));
        // 5.2 `install --chart=none`: no chart yet is a setup step to finish (coa:import, roles:map), not a broken ledger.
        $empty = $unmapped !== [] && ! Account::query()->exists();

        $this->add('roles_required', $unmapped === [] ? 'ok' : ($empty ? 'warning' : 'error'), ['roles' => implode(', ', $unmapped)], ['roles' => $unmapped], $empty ? 'empty_chart' : null);
    }

    protected function mappedAccounts(): void
    {
        $catalog = app(AccountRoleService::class)->catalog();
        $problems = [];
        $accounts = Account::query()->get(['id', 'code', 'status', 'is_postable', 'account_type'])->keyBy(fn ($a) => (string) $a->id);
        $issue = function (?string $accountId, ?string $expectedType = null) use ($accounts): ?string {
            $account = $accountId === null ? null : $accounts->get($accountId);

            return match (true) {
                $account === null => 'missing',
                ! $account->status => 'inactive',
                ! $account->is_postable => 'not_postable',
                $expectedType !== null && AccountType::tryFrom((string) $account->account_type)?->element() !== $expectedType => 'wrong_type',
                default => null,
            };
        };

        foreach (AccountRole::query()->whereNotNull('account_id')->get() as $mapping) {
            if ($problem = $issue((string) $mapping->account_id, $catalog[$mapping->role_key]['type'] ?? null)) {
                $problems[] = ['role' => $mapping->role_key, 'scope' => trim($mapping->scope_type.':'.$mapping->scope_id, ':'), 'account' => $accounts->get((string) $mapping->account_id)?->code, 'problem' => $problem];
            }
        }
        foreach (ServiceAccount::query()->where('status', true)->whereNotNull('account_id')->get() as $line) {
            if ($problem = $issue((string) $line->account_id)) {
                $problems[] = ['mapping_key' => $line->mapping_key, 'account' => $accounts->get((string) $line->account_id)?->code, 'problem' => $problem];
            }
        }

        $list = implode(', ', array_map(fn ($p) => ($p['role'] ?? $p['mapping_key']).' → '.($p['account'] ?? '?').' ('.$p['problem'].')', array_slice($problems, 0, 10)));
        $this->add('mapped_accounts', $problems === [] ? 'ok' : 'error', ['list' => $list, 'count' => count($problems)], $problems);
    }

    protected function servicesWithoutMappings(): void
    {
        $withLines = ServiceAccount::query()->where('status', true)->distinct()->pluck('service_id')->map(fn ($id) => (string) $id)->all();
        $services = Service::query()->where('is_active', true)->get(['id', 'service_code'])
            ->reject(fn ($s) => in_array((string) $s->id, $withLines, true))->pluck('service_code')->values()->all();

        $this->add('services_unmapped', $services === [] ? 'ok' : 'warning', ['services' => implode(', ', $services)], ['services' => $services]);
    }

    protected function saldoLaba(): void
    {
        if (! Account::query()->whereNotNull('template_key')->exists()) {
            $this->add('saldo_laba', 'ok', [], ['skipped' => 'legacy chart, see retained_earnings_fallback']);

            return;
        }

        $accountId = app(AccountRoleService::class)->resolve('saldo_laba');
        $account = $accountId ? Account::query()->find($accountId) : null;
        $valid = $account && $account->status && $account->is_postable && AccountType::tryFrom((string) $account->account_type) === AccountType::EQUITY;

        $this->add('saldo_laba', $valid ? 'ok' : 'error', ['account' => $account->code ?? '-'], ['account' => $account?->code]);
    }

    protected function retainedEarningsFallback(): void
    {
        // No chart at all (5.2 install --chart=none): roles_required already says what to do.
        if (! Account::query()->exists() || Account::query()->whereNotNull('template_key')->exists() || app(AccountRoleService::class)->resolve('saldo_laba') !== null) {
            $this->add('retained_earnings_fallback', 'ok');

            return;
        }

        // ClosingService falls back to this code on a pure 4.x chart.
        $code = (string) (config('accounting.closing.retained_earnings_account') ?? '3101');
        $account = Account::query()->where('code', $code)->first();
        $category = $account ? AccountCategory::query()->find($account->category_id) : null;
        $valid = $account && $account->status && $account->is_postable && strtoupper((string) $category?->type) === 'EQUITY';

        $this->add('retained_earnings_fallback', $valid ? 'warning' : 'error', ['code' => $code], ['code' => $code], $valid ? null : 'invalid');
    }

    protected function accountAttributes(): void
    {
        $missing = ['account_type' => [], 'cash_flow_tag' => [], 'fiscal_treatment' => []];
        foreach (Account::query()->where('status', true)->where('is_postable', true)->get(['code', 'account_type', 'cash_flow_tag', 'fiscal_treatment']) as $account) {
            $type = AccountType::tryFrom((string) $account->account_type);
            if ($type === null) {
                $missing['account_type'][] = $account->code;

                continue;
            }
            if ($account->cash_flow_tag === null || $account->cash_flow_tag === '') {
                $missing['cash_flow_tag'][] = $account->code;
            }
            if ($type->isProfitOrLoss() && ($account->fiscal_treatment === null || $account->fiscal_treatment === '')) {
                $missing['fiscal_treatment'][] = $account->code;
            }
        }
        $missing = array_filter($missing);
        $summary = implode('; ', array_map(fn ($attribute, $codes) => $attribute.': '.implode(', ', array_slice($codes, 0, 10)).(count($codes) > 10 ? ' …' : ''), array_keys($missing), $missing));

        $this->add('account_attributes', $missing === [] ? 'ok' : 'warning', ['list' => $summary], $missing);
    }

    protected function fiscalPeriods(): void
    {
        $months = FiscalPeriod::query()->orderBy('year')->orderBy('month')->get(['year', 'month'])
            ->map(fn ($p) => sprintf('%04d-%02d', $p->year, $p->month))->unique()->values()->all();
        $gaps = [];
        if (count($months) > 1) {
            for ($month = Carbon::parse($months[0].'-01'); $month->format('Y-m') < end($months); $month->addMonth()) {
                if (! in_array($month->format('Y-m'), $months, true)) {
                    $gaps[] = $month->format('Y-m');
                }
            }
        }

        // A month without postings needs no period row (periods are created on demand when posting).
        $gaps = array_values(array_filter($gaps, function (string $month) {
            $start = Carbon::parse($month.'-01');

            return JournalEntry::query()->whereIn('status', JournalStatus::ledgerValues())->where('trx_date', '>=', $start->toDateString())->where('trx_date', '<', $start->copy()->addMonth()->toDateString())->exists();
        }));

        $this->add('fiscal_periods', $gaps === [] ? 'ok' : 'warning', ['months' => implode(', ', array_slice($gaps, 0, 12))], ['missing_months' => $gaps]);
    }

    /** Every closed fiscal year: no revenue/expense balance left at its year end, per entity / branch closing group. */
    protected function closedYearProfitAndLoss(): void
    {
        $closing = app(ClosingService::class);
        $plIds = $closing->profitAndLossAccountIds();
        $open = [];
        foreach (\ESolution\LaravelAccounting\Models\FiscalYearClosing::query()->orderBy('fiscal_year')->pluck('fiscal_year') as $year) {
            [, $end] = $closing->fiscalYearRange((int) $year);
            foreach ($closing->profitAndLossBalances($plIds, $end) as $group) {
                $open[] = ['fiscal_year' => (int) $year, 'entity_id' => $group['entity_id'], 'branch_id' => $group['branch_id'], 'accounts' => count($group['balances'])];
            }
        }

        $this->add('closed_year_profit_loss', $open === [] ? 'ok' : 'error', [
            'years' => collect($open)->map(fn ($o) => $o['fiscal_year'].($o['entity_id'] !== null ? ' ('.$o['entity_id'].($o['branch_id'] !== null ? '/'.$o['branch_id'] : '').')' : ''))->unique()->take(10)->implode(', '),
        ], ['groups' => $open]);
    }

    /** Journals whose lines do not balance; hard-closed months are skipped unless $deep (they were checked when closed). */
    protected function unbalancedJournals(bool $deep = false): void
    {
        [$headers, $lines] = $this->journalTables();
        $grammar = $this->transactionDb()->getQueryGrammar();
        [$debit, $credit] = ['SUM('.$grammar->wrap($lines.'.debit').')', 'SUM('.$grammar->wrap($lines.'.credit').')'];

        $query = $this->transactionDb()->table($lines)->join($headers, $headers.'.id', '=', $lines.'.journal_entry_id')
            ->whereIn($headers.'.status', JournalStatus::ledgerValues())
            ->groupBy($headers.'.id', $headers.'.journal_no', $headers.'.trx_date')
            ->select($headers.'.journal_no', $headers.'.trx_date')
            ->selectRaw("{$debit} as debit")->selectRaw("{$credit} as credit")
            ->havingRaw("{$debit} <> {$credit}");
        AccountingTenancy::scope($query, $headers);
        if (! $deep) {
            foreach (FiscalPeriod::query()->where('is_closed', true)->get(['year', 'month']) as $closed) {
                $start = Carbon::create((int) $closed->year, (int) $closed->month, 1)->toDateString();
                $next = Carbon::create((int) $closed->year, (int) $closed->month, 1)->addMonth()->toDateString();
                $query->where(fn ($q) => $q->where($headers.'.trx_date', '<', $start)->orWhere($headers.'.trx_date', '>=', $next));
            }
        }
        $rows = $query->limit(100)->get();

        $periods = $rows->map(fn ($r) => Carbon::parse($r->trx_date)->format('Y-m'))->unique()->sort()->values()->all();
        $this->add('unbalanced_periods', $rows->isEmpty() ? 'ok' : 'error', ['periods' => implode(', ', $periods), 'journals' => $rows->pluck('journal_no')->take(10)->implode(', ')], [
            'periods' => $periods,
            'journals' => $rows->map(fn ($r) => ['journal_no' => $r->journal_no, 'debit' => Money::of($r->debit ?? 0), 'credit' => Money::of($r->credit ?? 0)])->all(),
        ]);
    }

    protected function balanceDrift(bool $deep): void
    {
        [$headers, $lines] = $this->journalTables();
        $ledger = AccountingTenancy::scope($this->transactionDb()->table($headers)->whereIn('status', JournalStatus::ledgerValues()));
        $max = (clone $ledger)->max('trx_date');
        if ($max === null) {
            $this->add('balance_drift', 'ok', [], ['range' => null]);

            return;
        }

        $to = Carbon::parse($max)->startOfDay();
        $from = $deep ? Carbon::parse((clone $ledger)->min('trx_date'))->startOfDay() : $to->copy()->subMonths(self::DRIFT_SAMPLE_MONTHS - 1)->startOfMonth();
        $daily = app(DailyBalanceService::class)->totals(null, $from, $to) ?? collect();

        $grammar = $this->transactionDb()->getQueryGrammar();
        $query = $this->transactionDb()->table($lines)->join($headers, $headers.'.id', '=', $lines.'.journal_entry_id')
            ->whereIn($headers.'.status', JournalStatus::ledgerValues())
            ->groupBy($lines.'.account_id')
            ->select($lines.'.account_id')
            ->selectRaw('SUM('.$grammar->wrap($lines.'.debit').') as total_debit')
            ->selectRaw('SUM('.$grammar->wrap($lines.'.credit').') as total_credit');
        DateRange::apply($query, $headers.'.trx_date', $from, $to);
        $actual = AccountingTenancy::scope($query, $headers)->get()->keyBy('account_id');

        $drift = [];
        foreach ($actual->keys()->merge($daily->keys())->unique() as $accountId) {
            $expected = [Money::of($actual->get($accountId)->total_debit ?? 0), Money::of($actual->get($accountId)->total_credit ?? 0)];
            $stored = [Money::of($daily->get($accountId)->total_debit ?? 0), Money::of($daily->get($accountId)->total_credit ?? 0)];
            if (Money::cmp($expected[0], $stored[0]) !== 0 || Money::cmp($expected[1], $stored[1]) !== 0) {
                $drift[] = ['account_id' => (string) $accountId, 'lines' => $expected, 'daily_balances' => $stored];
            }
        }

        $codes = Account::query()->whereIn('id', array_column($drift, 'account_id'))->pluck('code', 'id');
        $this->add('balance_drift', $drift === [] ? 'ok' : 'error', [
            'accounts' => collect($drift)->map(fn ($d) => $codes[$d['account_id']] ?? $d['account_id'])->take(10)->implode(', '),
            'from' => $from->toDateString(), 'to' => $to->toDateString(),
        ], ['range' => [$from->toDateString(), $to->toDateString()], 'deep' => $deep, 'accounts' => $drift]);
    }

    /** 4.x chart (no template accounts): the TAX_* services exist and their roles are mapped. */
    protected function taxServices(): void
    {
        if (! Account::query()->exists() || Account::query()->whereNotNull('template_key')->exists()) {
            $this->add('tax_services', 'ok', [], ['skipped' => 'template chart: seeded with the template']);

            return;
        }

        $template = array_filter(CoaTemplate::make()->services(), fn ($code) => str_starts_with((string) $code, 'TAX_'), ARRAY_FILTER_USE_KEY);
        $missing = array_values(array_diff(array_keys($template), Service::query()->whereIn('service_code', array_keys($template))->pluck('service_code')->all()));
        if ($missing !== []) {
            $this->add('tax_services', 'warning', ['services' => implode(', ', $missing)], ['services' => $missing], 'missing');

            return;
        }

        $roles = app(AccountRoleService::class);
        $unmapped = collect($template)->flatMap(fn ($service) => array_column($service['lines'], 'role'))->unique()
            ->reject(fn ($role) => $roles->resolve($role) !== null)->sort()->values()->all();

        $this->add('tax_services', $unmapped === [] ? 'ok' : 'warning', ['roles' => implode(', ', $unmapped)], ['roles' => $unmapped]);
    }

    protected function taxCodes(): void
    {
        $today = now()->toDateString();
        if (! TaxCode::query()->exists()) {
            $this->add('tax_codes', 'error', [], [], 'none');

            return;
        }

        $missing = [];
        foreach (TaxCodeSeeder::rows() as $row) {
            if ($row['effective_from'] > $today || ($row['effective_to'] !== null && $row['effective_to'] < $today)) {
                continue;
            }
            $effective = TaxCode::query()->where('code', $row['code'])->where('is_active', true)
                ->whereDate('effective_from', '<=', $today)
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $today))->exists();
            if (! $effective) {
                $missing[$row['code']] = $row['code'];
            }
        }

        $this->add('tax_codes', $missing === [] ? 'ok' : 'warning', ['codes' => implode(', ', $missing)], ['codes' => array_values($missing)]);
    }

    protected function cacheTags(): void
    {
        $this->add('cache_tags', AccountingCache::supportsTags() ? 'ok' : 'warning', ['store' => (string) config('cache.default')]);
    }

    protected function databaseGuards(): void
    {
        $guards = app(LedgerDatabaseGuards::class);
        if (! $guards->supported()) {
            $this->add('db_guards', 'ok', [], ['driver' => $this->transactionDb()->getDriverName(), 'note' => 'model guards only']);

            return;
        }
        if (! filter_var(config('accounting.integrity.database_guards', true), FILTER_VALIDATE_BOOL)) {
            $this->add('db_guards', 'warning', [], [], 'disabled');

            return;
        }

        $this->add('db_guards', $guards->installed() ? 'ok' : 'error');
    }

    protected function permissions(): void
    {
        $model = static::$permissionModel;
        if (! class_exists($model)) {
            $this->add('permissions', 'ok', [], ['skipped' => 'laravel-authentication not installed']);

            return;
        }

        $names = array_values(array_unique(array_filter(Arr::flatten((array) config('accounting.permissions', [])), fn ($n) => is_string($n) && $n !== '')));
        try {
            $existing = $model::query()->whereIn('name', $names)->pluck('name')->all();
        } catch (Throwable) {
            $existing = [];
        }
        $missing = array_values(array_diff($names, $existing));

        $this->add('permissions', $missing === [] ? 'ok' : 'warning', ['count' => count($missing), 'names' => implode(', ', array_slice($missing, 0, 10))], ['missing' => $missing]);
    }

    /** 5.1 G5b: AR/AP open items add up to each subledger control account (warning only, never an error). */
    protected function subledgerControl(): void
    {
        $finding = fn (string $severity, ?string $message, ?string $hint, array $details) => $this->findings[] = [
            'code' => 'subledger_control', 'severity' => $severity, 'title' => Trans::get('subledger.doctor.title'),
            'message' => $message ?? Trans::get('integration.doctor.ok'), 'hint' => $hint, 'details' => $details,
        ];
        if (! app(Subledger\OpenItemService::class)->ready()) {
            $finding('warning', Trans::get('subledger.doctor.not_migrated_message'), Trans::get('subledger.doctor.not_migrated_hint'), []);

            return;
        }

        $differences = app(Subledger\SubledgerReportService::class)->controlDifferences();
        if ($differences === []) {
            $finding('ok', null, null, []);

            return;
        }
        $codes = Account::query()->whereIn('id', array_column($differences, 'account_id'))->pluck('code', 'id');
        $finding('warning', Trans::get('subledger.doctor.message', ['accounts' => collect($differences)->map(fn ($d) => $codes[$d['account_id']] ?? $d['account_id'])->take(10)->implode(', ')]),
            Trans::get('subledger.doctor.hint'), ['accounts' => $differences]);
    }

    /**
     * 5.2: tenants whose month close failed in a closing run that was not retried or re-run successfully, or that stay `running`
     * longer than closing_runs.stale_after_minutes (crashed worker: the period stays locked to that run). Warning only.
     */
    protected function closingRuns(): void
    {
        $prefix = config('accounting.table_prefix', 'acc_');
        $db = DB::connection(\ESolution\LaravelAccounting\Models\ClosingRun::connectionName());
        try {
            if (! $db->getSchemaBuilder()->hasTable($prefix.'closing_run_items')) {
                return;
            }
            $failed = $db->table($prefix.'closing_run_items as i')
                ->join($prefix.'closing_runs as r', 'r.id', '=', 'i.closing_run_id')
                ->where(fn ($q) => $q->where('i.status', 'failed')->orWhere(fn ($q) => $q->where('i.status', 'running')
                    ->where('i.started_at', '<', now()->subMinutes(max(1, (int) config('accounting.closing_runs.stale_after_minutes', 60))))))
                ->where('r.status', '<>', 'cancelled')
                // A later run that closed (or found closed) the same tenant + period supersedes the failure.
                ->whereNotExists(fn ($q) => $q->from($prefix.'closing_run_items as i2')
                    ->join($prefix.'closing_runs as r2', 'r2.id', '=', 'i2.closing_run_id')
                    ->whereColumn('i2.tenant_key', 'i.tenant_key')->whereColumn('r2.period', 'r.period')
                    ->whereColumn('i2.id', '<>', 'i.id')->where('r2.status', '<>', 'cancelled')
                    ->whereIn('i2.status', ['succeeded', 'skipped'])->whereColumn('i2.finished_at', '>=', 'i.finished_at'))
                // Run for one tenant (column tenancy, or an initialized stancl tenant): only its items.
                ->when(AccountingTenancy::current() !== null, fn ($q) => $q->where('i.tenant_key', AccountingTenancy::current()))
                ->orderBy('r.period')->orderBy('i.tenant_key')
                ->limit(100)->get(['r.id as run_id', 'r.period', 'i.tenant_key', 'i.status', 'i.attempts', 'i.started_at', 'i.last_error']);
        } catch (Throwable) {
            return;
        }

        $this->findings[] = [
            'code' => 'closing_runs', 'severity' => $failed->isEmpty() ? 'ok' : 'warning', 'title' => Trans::get('closing_runs.doctor.title'),
            'message' => $failed->isEmpty() ? Trans::get('integration.doctor.ok') : Trans::get('closing_runs.doctor.message', [
                'count' => $failed->count(),
                'list' => $failed->take(10)->map(fn ($f) => $f->period.' '.$f->tenant_key)->implode(', '),
            ]),
            'hint' => $failed->isEmpty() ? null : Trans::get('closing_runs.doctor.hint'),
            'details' => ['failed' => $failed->map(fn ($f) => (array) $f)->all()],
        ];
    }

    // ------------------------------------------------------------------ helpers

    /** Records a finding; returns true when the severity is not an error. $variant picks message/hint keys "<code>.<variant>". */
    protected function add(string $code, string $severity, array $replace = [], array $details = [], ?string $variant = null): bool
    {
        $base = 'integration.doctor.'.$code;
        $key = $variant === null ? $base : $base.'.'.$variant;
        $message = $severity === 'ok' ? Trans::get('integration.doctor.ok') : Trans::get(($variant === null ? $base : $key).'.message', $replace);
        $hint = $severity === 'ok' ? null : Trans::get(($variant === null ? $base : $key).'.hint', $replace);

        $this->findings[] = [
            'code' => $code,
            'severity' => $severity,
            'title' => Trans::get($base.'.title'),
            'message' => $message,
            'hint' => $hint,
            'details' => $details,
        ];

        return $severity !== 'error';
    }

    protected function journalTables(): array
    {
        $tables = app(AccountingTableResolver::class);

        return [$tables->table('journal_entries'), $tables->table('journal_entry_details')];
    }

    protected function transactionDb(): Connection
    {
        return DB::connection(app(AccountingConnectionResolver::class)->resolveTransactionDataConnection());
    }
}
