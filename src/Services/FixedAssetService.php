<?php

namespace ESolution\LaravelAccounting\Services;

use Closure;
use ESolution\LaravelAccounting\Enums\AccountType;
use ESolution\LaravelAccounting\Enums\FiscalGroup;
use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Exceptions\PeriodLockedException;
use ESolution\LaravelAccounting\Exceptions\StructureLockedException;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\FiscalPeriod;
use ESolution\LaravelAccounting\Models\FixedAsset;
use ESolution\LaravelAccounting\Models\FixedAssetCategory;
use ESolution\LaravelAccounting\Models\FixedAssetDepreciation;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Support\FixedAssets\DepreciationCalculator;
use ESolution\LaravelAccounting\Support\Money;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Fixed assets (5.1 G5a, docs/fixed-assets.md), facade Accounting::fixedAssets(): categories and the asset register,
 * commercial and fiscal (PMK 72/2023) schedules, the monthly depreciation run, disposal, the Daftar Aset Tetap and
 * the deferred-tax feed (commercial vs fiscal book value; annual timing difference for the fiscal reconciliation).
 *
 * Every posting goes through JournalService::journalManual() (balance, period lock, idempotency key, immutability)
 * on accounts from the category or, when the category leaves them empty, the account roles.
 */
class FixedAssetService
{
    public const DEPRECIATION_SOURCE = 'FIXED_ASSET_DEPRECIATION';

    public const DISPOSAL_SOURCE = 'FIXED_ASSET_DISPOSAL';

    /** Account roles per kind: [tangible, intangible]. */
    protected const ROLES = [
        'asset' => ['aset_tetap', 'aset_takberwujud'],
        'accumulated' => ['akumulasi_penyusutan', 'akumulasi_amortisasi'],
        'expense' => ['beban_penyusutan', 'beban_amortisasi'],
    ];

    public function __construct(protected JournalService $journals, protected AccountRoleService $roles) {}

    // ---- Master data ------------------------------------------------------------------------------------------

    public function saveCategory(array $data, ?FixedAssetCategory $category = null): FixedAssetCategory
    {
        $required = $category === null ? 'required' : 'sometimes';
        $unique = FixedAssetCategory::uniqueRule('code');
        $data = $this->validate($data, [
            'code' => [$required, 'string', 'regex:/^[A-Za-z0-9._-]{1,30}$/', $category ? $unique->ignore($category->id) : $unique],
            'name' => [$required, 'string', 'max:255'],
            'method' => ['sometimes', Rule::in(FixedAssetCategory::METHODS)],
            'useful_life_months' => 'nullable|integer|min:1|max:1200',
            'declining_rate' => 'nullable|numeric|gt:0|max:100',
            'fiscal_group' => [$required, Rule::enum(FiscalGroup::class)],
            'fiscal_method' => ['sometimes', Rule::in(FixedAssetCategory::FISCAL_METHODS)],
            'asset_account_id' => ['nullable', 'string', Account::existsRule()],
            'accumulated_account_id' => ['nullable', 'string', Account::existsRule()],
            'expense_account_id' => ['nullable', 'string', Account::existsRule()],
            'is_active' => 'sometimes|boolean',
        ]);

        $category ??= new FixedAssetCategory(['method' => 'straight_line', 'fiscal_method' => 'straight_line']);
        $category->fill($data);
        if ($category->fiscal_group === FiscalGroup::TANAH && ! isset($data['method'])) {
            $category->method = 'none';
        }
        // Accounts already holding cost / accumulated depreciation (posted, or opening balance via opening_period) must not move.
        if ($category->exists && $category->isDirty(['asset_account_id', 'accumulated_account_id'])
            && $category->assets()->where(fn (Builder $q) => $q->where('status', FixedAsset::STATUS_DISPOSED)->orWhereHas('depreciations')->orWhereNotNull('opening_period'))->exists()) {
            throw new StructureLockedException(Trans::get('fixed_assets.errors.category_accounts_locked'));
        }
        $this->assertDepreciationTerms($category->method, $category->useful_life_months, $category->fiscal_group, $category->fiscal_method, null);
        foreach (['asset_account_id' => 'asset', 'accumulated_account_id' => 'asset', 'expense_account_id' => 'expense'] as $field => $element) {
            $account = $category->{$field} ? Account::query()->find($category->{$field}) : null;
            if ($account && (! $account->is_postable || AccountType::tryFrom((string) $account->account_type)?->element() !== $element)) {
                throw ValidationException::withMessages([$field => [Trans::get('fixed_assets.validation.account_type', ['type' => Trans::get('fixed_assets.elements.'.$element)])]]);
            }
        }
        $category->save();

        return $category;
    }

    public function deleteCategory(FixedAssetCategory $category): void
    {
        if ($category->assets()->exists()) {
            throw ValidationException::withMessages(['category' => [Trans::get('fixed_assets.validation.category_in_use')]]);
        }
        $category->delete();
    }

    /**
     * Register or edit an asset. Omitted method / life / declining rate / fiscal group / fiscal method come from the
     * category. Once a depreciation is posted (or the asset is disposed) only code, name and description change.
     */
    public function saveAsset(array $data, ?FixedAsset $asset = null): FixedAsset
    {
        $required = $asset === null ? 'required' : 'sometimes';
        $unique = FixedAsset::uniqueRule('code');
        $data = $this->validate($data, [
            'category_id' => [$required, 'string', FixedAssetCategory::existsRule()],
            'code' => [$required, 'string', 'max:50', $asset ? $unique->ignore($asset->id) : $unique],
            'name' => [$required, 'string', 'max:255'],
            'description' => 'nullable|string|max:2000',
            'entity_id' => 'nullable|string|max:64',
            'branch_id' => 'nullable|string|max:64',
            'acquisition_date' => [$required, 'date'],
            'cost' => [$required, 'numeric', 'gt:0', 'max:9999999999999999'],
            'residual_value' => 'sometimes|numeric|min:0|max:9999999999999999',
            'method' => ['sometimes', Rule::in(FixedAssetCategory::METHODS)],
            'useful_life_months' => 'nullable|integer|min:1|max:1200',
            'declining_rate' => 'nullable|numeric|gt:0|max:100',
            'fiscal_group' => ['sometimes', Rule::enum(FiscalGroup::class)],
            'fiscal_method' => ['sometimes', Rule::in(FixedAssetCategory::FISCAL_METHODS)],
            'fiscal_useful_life_months' => 'nullable|integer|min:1|max:1200',
            'opening_period' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
        ]);

        return DB::connection((new FixedAsset)->getConnectionName())->transaction(function () use ($data, $asset) {
            if ($asset !== null) {
                $asset = FixedAsset::query()->lockForUpdate()->findOrFail($asset->id);
                $this->assertUnlocked($asset, $data);
            } else {
                $category = FixedAssetCategory::query()->findOrFail($data['category_id']);
                $asset = new FixedAsset([
                    'method' => $category->method, 'useful_life_months' => $category->useful_life_months, 'declining_rate' => $category->declining_rate,
                    'fiscal_group' => $category->fiscal_group, 'fiscal_method' => $category->fiscal_method, 'residual_value' => '0',
                ]);
            }
            $asset->fill($data);
            if ($asset->fiscal_group === FiscalGroup::TANAH && ! isset($data['method'])) {
                $asset->method = 'none';
            }

            if (Money::cmp(Money::of($asset->residual_value), Money::of($asset->cost)) >= 0) {
                throw ValidationException::withMessages(['residual_value' => [Trans::get('fixed_assets.validation.residual')]]);
            }
            if (! $asset->fiscal_group->decliningAllowed()) {
                $asset->fiscal_method = 'straight_line';
            }
            $this->assertDepreciationTerms($asset->method, $asset->useful_life_months, $asset->fiscal_group, $asset->fiscal_method, $asset->fiscal_useful_life_months);
            if ($asset->opening_period !== null && $asset->opening_period < $asset->acquisition_date->format('Y-m')) {
                throw ValidationException::withMessages(['opening_period' => [Trans::get('fixed_assets.validation.opening_period')]]);
            }
            $asset->save();

            return $asset;
        });
    }

    public function deleteAsset(FixedAsset $asset): void
    {
        if ($asset->status !== FixedAsset::STATUS_ACTIVE || $asset->depreciations()->exists()) {
            throw ValidationException::withMessages(['asset' => [Trans::get('fixed_assets.validation.asset_in_use')]]);
        }
        $asset->delete();
    }

    protected function assertDepreciationTerms(string $method, ?int $life, FiscalGroup $group, string $fiscalMethod, ?int $fiscalLife): void
    {
        if ($group === FiscalGroup::TANAH && $method !== 'none') {
            throw ValidationException::withMessages(['method' => [Trans::get('fixed_assets.validation.land_method')]]);
        }
        if ($method !== 'none' && ! $life) {
            throw ValidationException::withMessages(['useful_life_months' => [Trans::get('fixed_assets.validation.life_required')]]);
        }
        if ($fiscalMethod === 'declining_balance' && ! $group->decliningAllowed()) {
            throw ValidationException::withMessages(['fiscal_method' => [Trans::get('fixed_assets.validation.fiscal_method', ['group' => $group->label()])]]);
        }
        if ($fiscalLife !== null && (! $group->allowsLongerLife() || $fiscalLife <= $group->usefulLifeMonths() || $fiscalMethod !== 'straight_line')) {
            throw ValidationException::withMessages(['fiscal_useful_life_months' => [Trans::get('fixed_assets.validation.fiscal_life', ['months' => $group->usefulLifeMonths()])]]);
        }
    }

    protected function assertUnlocked(FixedAsset $asset, array $data): void
    {
        if ($asset->status === FixedAsset::STATUS_ACTIVE && ! $asset->depreciations()->exists()) {
            return;
        }
        $probe = (clone $asset)->fill(array_intersect_key($data, array_flip(FixedAsset::LOCKED_FIELDS)));
        $changed = array_keys(array_intersect_key($probe->getDirty(), array_flip(FixedAsset::LOCKED_FIELDS)));
        if ($changed !== []) {
            throw new StructureLockedException(Trans::get('fixed_assets.errors.locked', ['field' => $changed[0]]));
        }
    }

    // ---- Schedules ---------------------------------------------------------------------------------------------

    /** Commercial schedule 'YYYY-MM' => amount (whole life, disposal ignored). Start month per accounting.fixed_assets.commercial_convention. */
    public function commercialSchedule(FixedAsset $asset): array
    {
        $date = $asset->acquisition_date->copy()->startOfMonth();
        $start = match ((string) config('accounting.fixed_assets.commercial_convention', 'full_month')) {
            'next_month' => $date->addMonthNoOverflow(),
            'mid_month' => $asset->acquisition_date->day <= 15 ? $date : $date->addMonthNoOverflow(),
            default => $date,
        };

        return DepreciationCalculator::schedule(Money::of($asset->cost), Money::of($asset->residual_value), $asset->method, (int) $asset->useful_life_months, $start, $asset->declining_rate, $this->fiscalYearStartMonth());
    }

    /** Fiscal schedule (PMK 72/2023): from the month of acquisition, no residual, group life (or the allowed longer life). */
    public function fiscalSchedule(FixedAsset $asset): array
    {
        $group = $asset->fiscal_group;
        $method = $group->decliningAllowed() ? $asset->fiscal_method : 'straight_line';
        $life = $group->depreciable() ? ($asset->fiscal_useful_life_months ?: $group->usefulLifeMonths()) : 0;

        return DepreciationCalculator::schedule(Money::of($asset->cost), '0', $method, $life, $asset->acquisition_date, null, $this->fiscalYearStartMonth());
    }

    /**
     * Kartu Aset: the asset with, per month, the commercial amount (posted or not, with its journal) and the fiscal
     * amount, each with the accumulated amount and book value. Commercial months from the disposal month are dropped;
     * fiscal months after the disposal month are dropped.
     */
    public function card(FixedAsset $asset): array
    {
        $posted = $asset->depreciations()->get()->keyBy('period');
        $commercial = $this->commercialSchedule($asset);
        $fiscal = $this->fiscalSchedule($asset);
        $disposal = $asset->disposed_at?->format('Y-m');
        $periods = array_unique(array_merge(array_keys($commercial), array_keys($fiscal), $posted->keys()->all()));
        sort($periods);
        $cost = Money::of($asset->cost);
        $commercialTotal = $fiscalTotal = '0.00';
        $rows = [];
        foreach ($periods as $period) {
            $row = $posted->get($period);
            $amount = $row !== null ? Money::of($row->amount) : ($disposal !== null && $period >= $disposal ? '0.00' : ($commercial[$period] ?? '0.00'));
            $fiscalAmount = $disposal !== null && $period > $disposal ? '0.00' : ($fiscal[$period] ?? '0.00');
            $commercialTotal = Money::add($commercialTotal, $amount);
            $fiscalTotal = Money::add($fiscalTotal, $fiscalAmount);
            $rows[] = [
                'period' => $period,
                'depreciation' => $amount,
                'accumulated' => $commercialTotal,
                'book_value' => Money::sub($cost, $commercialTotal),
                'status' => $row !== null ? 'posted' : ($this->inOpening($asset, $period) ? 'opening' : 'scheduled'),
                'journal_entry_id' => $row?->journal_entry_id,
                'fiscal_depreciation' => $fiscalAmount,
                'fiscal_accumulated' => $fiscalTotal,
                'fiscal_book_value' => Money::sub($cost, $fiscalTotal),
            ];
        }

        return ['report' => 'fixed_asset_card', 'title' => Trans::get('fixed_assets.reports.card'), 'asset' => $asset->loadMissing('category'), 'rows' => $rows];
    }

    // ---- Monthly run -------------------------------------------------------------------------------------------

    /**
     * Post the depreciation / amortisation of $period (YYYY-MM) for every active asset that has an amount due and no
     * posting for that period yet: one journal per entity x branch, dated the last day of the period, one debit and
     * one credit line per asset. Idempotent per asset x period (unique acc_fixed_asset_depreciations row): a rerun
     * posts only what is missing, nothing when complete. Refuses a closed period. Options: entity_id, branch_id,
     * dry_run (compute and resolve accounts, write nothing).
     *
     * @return array{period: string, dry_run: bool, total: string, journals: list<array{id: string, journal_no: string}>, rows: list<array<string, mixed>>}
     */
    public function depreciate(string $period, array $options = []): array
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
            throw ValidationException::withMessages(['period' => [Trans::get('fixed_assets.validation.period')]]);
        }
        $end = Carbon::parse($period.'-01')->endOfMonth()->startOfDay();
        $dryRun = (bool) ($options['dry_run'] ?? false);
        $closed = FiscalPeriod::query()->where('year', $end->year)->where('month', $end->month)->first()?->is_closed;
        if ($closed) {
            throw new PeriodLockedException;
        }

        try {
            return DB::connection((new FixedAsset)->getConnectionName())->transaction(fn () => $this->runPeriod($period, $end, $options, $dryRun));
        } catch (UniqueConstraintViolationException) {
            // Safety net: a concurrent run of the same period got there first (normally serialized by the period lock).
            throw new StructureLockedException(Trans::get('fixed_assets.errors.concurrent_run', ['period' => $period]));
        }
    }

    protected function runPeriod(string $period, Carbon $end, array $options, bool $dryRun): array
    {
        if (! $dryRun) {
            // Period row lock: a second run of the same month waits, then sees the first run's rows and posts nothing.
            app(FiscalPeriodService::class)->ensureForJournalDate($end);
            if (FiscalPeriod::query()->where('year', $end->year)->where('month', $end->month)->lockForUpdate()->first()?->is_closed) {
                throw new PeriodLockedException;
            }
        }
        $query = FixedAsset::query()->with('category')->where('status', FixedAsset::STATUS_ACTIVE)
            ->whereDate('acquisition_date', '<=', $end->toDateString())
            ->whereDoesntHave('depreciations', fn (Builder $q) => $q->where('period', $period))
            ->orderBy('code');
        $this->filter($query, $options);
        $assets = $dryRun ? $query->get() : $query->lockForUpdate()->get();

        $rows = [];
        foreach ($assets as $asset) {
            $amount = $this->inOpening($asset, $period) ? '0.00' : ($this->commercialSchedule($asset)[$period] ?? '0.00');
            if (Money::isZero($amount)) {
                continue;
            }
            $rows[] = [
                'asset' => $asset,
                'amount' => $amount,
                'expense_account_id' => $this->account($asset, 'expense'),
                'accumulated_account_id' => $this->account($asset, 'accumulated'),
            ];
        }

        $journals = [];
        if (! $dryRun) {
            foreach (collect($rows)->groupBy(fn (array $r) => $r['asset']->entity_id.'|'.$r['asset']->branch_id) as $group) {
                $journals[] = $this->postDepreciation($period, $end, $group->all());
            }
        }

        return [
            'period' => $period,
            'dry_run' => $dryRun,
            'total' => Money::sum(array_column($rows, 'amount')),
            'journals' => array_map(fn (JournalEntry $j) => ['id' => (string) $j->id, 'journal_no' => (string) $j->journal_no], $journals),
            'rows' => array_map(fn (array $r) => [
                'asset_id' => (string) $r['asset']->id,
                'code' => $r['asset']->code,
                'name' => $r['asset']->name,
                'kind' => $r['asset']->fiscal_group->intangible() ? 'amortisation' : 'depreciation',
                'amount' => $r['amount'],
                'expense_account_id' => $r['expense_account_id'],
                'accumulated_account_id' => $r['accumulated_account_id'],
            ], $rows),
        ];
    }

    /** @param  list<array{asset: FixedAsset, amount: string, expense_account_id: string, accumulated_account_id: string}>  $rows */
    protected function postDepreciation(string $period, Carbon $end, array $rows): JournalEntry
    {
        $first = $rows[0]['asset'];
        $details = [];
        foreach ($rows as $row) {
            $key = $row['asset']->fiscal_group->intangible() ? 'amortisation_line' : 'depreciation_line';
            $description = Trans::persisted('fixed_assets.journal.'.$key, ['code' => $row['asset']->code, 'name' => $row['asset']->name, 'period' => $period]);
            $details[] = ['account_id' => $row['expense_account_id'], 'type' => 'D', 'amount' => $row['amount'], 'description' => $description];
            $details[] = ['account_id' => $row['accumulated_account_id'], 'type' => 'K', 'amount' => $row['amount'], 'description' => $description];
        }
        $ids = array_map(fn (array $r) => (string) $r['asset']->id, $rows);
        $base = 'fixed-assets:depreciation:'.$period.':'.sha1($first->entity_id.'|'.$first->branch_id.'|'.implode(',', $ids));

        $journal = $this->postVersioned($base, fn (string $key) => array_filter([
            'idempotency_key' => $key,
            'trx_date' => $end->toDateString(),
            'source_type' => self::DEPRECIATION_SOURCE,
            'source_id' => $period,
            'description' => Trans::persisted('fixed_assets.journal.depreciation', ['period' => $period]),
            'entity_id' => $first->entity_id,
            'branch_id' => $first->branch_id,
            'details' => $details,
        ], fn ($v) => $v !== null));

        foreach ($rows as $row) {
            FixedAssetDepreciation::create([
                'fixed_asset_id' => $row['asset']->id, 'period' => $period, 'amount' => $row['amount'], 'journal_entry_id' => $journal->id,
                'expense_account_id' => $row['expense_account_id'], 'accumulated_account_id' => $row['accumulated_account_id'],
            ]);
            $this->fixAccounts($row['asset'], $row['accumulated_account_id']);
        }

        return $journal;
    }

    // ---- Disposal ----------------------------------------------------------------------------------------------

    /**
     * Sale or write-off (penjualan / penghapusan): removes cost and accumulated depreciation, books the proceeds and
     * the gain (laba_pelepasan_aset_tetap) or loss (rugi_pelepasan_aset_tetap) and stops depreciation. No depreciation
     * in the disposal month; every earlier scheduled month must be posted first. Keys: disposed_at, type (sale |
     * write_off), proceeds, proceeds_account_id (cash, bank or receivable; required when proceeds > 0). PPN on the
     * sale is not posted here (use Accounting::taxPosting()). Reversing the disposal journal reactivates the asset.
     *
     * @return array{asset: FixedAsset, journal: JournalEntry, book_value: string, fiscal_book_value: string, gain_loss: string}
     */
    public function dispose(FixedAsset $asset, array $data): array
    {
        $data = $this->validate($data, [
            'disposed_at' => 'required|date',
            'type' => ['required', Rule::in(FixedAsset::DISPOSAL_TYPES)],
            'proceeds' => 'nullable|numeric|min:0|max:9999999999999999',
            'proceeds_account_id' => ['nullable', 'string', Account::existsRule()],
        ]);
        $proceeds = $data['type'] === 'write_off' ? '0.00' : Money::of($data['proceeds'] ?? 0);
        if (Money::cmp($proceeds, '0') > 0 && empty($data['proceeds_account_id'])) {
            throw ValidationException::withMessages(['proceeds_account_id' => [Trans::get('fixed_assets.validation.proceeds_account')]]);
        }

        return DB::connection((new FixedAsset)->getConnectionName())->transaction(function () use ($asset, $data, $proceeds) {
            $asset = FixedAsset::query()->with('category')->lockForUpdate()->findOrFail($asset->id);
            $date = Carbon::parse($data['disposed_at'])->startOfDay();
            if ($asset->status !== FixedAsset::STATUS_ACTIVE) {
                throw ValidationException::withMessages(['asset' => [Trans::get('fixed_assets.validation.already_disposed')]]);
            }
            if ($date->lt($asset->acquisition_date)) {
                throw ValidationException::withMessages(['disposed_at' => [Trans::get('fixed_assets.validation.disposal_before_acquisition')]]);
            }
            $period = $date->format('Y-m');
            $posted = $asset->depreciations()->pluck('amount', 'period');
            if ($late = $posted->keys()->first(fn (string $p) => $p >= $period)) {
                throw ValidationException::withMessages(['disposed_at' => [Trans::get('fixed_assets.validation.posted_after_disposal', ['period' => $late])]]);
            }
            foreach ($this->commercialSchedule($asset) as $p => $amount) {
                if ($p < $period && ! Money::isZero($amount) && ! $posted->has($p) && ! $this->inOpening($asset, $p)) {
                    throw ValidationException::withMessages(['disposed_at' => [Trans::get('fixed_assets.validation.depreciation_missing', ['period' => $p])]]);
                }
            }

            $cost = Money::of($asset->cost);
            $accumulated = $this->commercialAccumulated($asset, $this->previousPeriod($period));
            // Debit back each account that holds the depreciation: the one stored on every posted row, the asset's for the opening part.
            $byAccount = [];
            foreach ($asset->depreciations as $row) {
                $byAccount[$row->accumulated_account_id] = Money::add($byAccount[$row->accumulated_account_id] ?? '0', Money::of($row->amount));
            }
            $opening = Money::sub($accumulated, Money::sum($byAccount));
            if (Money::cmp($opening, '0') > 0) {
                $account = $this->account($asset, 'accumulated');
                $byAccount[$account] = Money::add($byAccount[$account] ?? '0', $opening);
            }
            $book = Money::sub($cost, $accumulated);
            $result = Money::sub($proceeds, $book);
            $context = $this->context($asset);
            $description = Trans::persisted('fixed_assets.journal.disposal_'.$data['type'], ['code' => $asset->code, 'name' => $asset->name]);
            $accumulatedLines = [];
            foreach ($byAccount as $account => $amount) {
                $accumulatedLines[] = ['account_id' => (string) $account, 'type' => 'D', 'amount' => $amount];
            }
            $details = array_values(array_filter([
                ...$accumulatedLines,
                Money::cmp($proceeds, '0') > 0 ? ['account_id' => $data['proceeds_account_id'], 'type' => 'D', 'amount' => $proceeds] : null,
                Money::cmp($result, '0') < 0 ? ['account_id' => $this->roles->resolveOrFail('rugi_pelepasan_aset_tetap', $context), 'type' => 'D', 'amount' => Money::sub('0', $result)] : null,
                ['account_id' => $this->account($asset, 'asset'), 'type' => 'K', 'amount' => $cost],
                Money::cmp($result, '0') > 0 ? ['account_id' => $this->roles->resolveOrFail('laba_pelepasan_aset_tetap', $context), 'type' => 'K', 'amount' => $result] : null,
            ]));
            $details = array_map(fn (array $d) => $d + ['description' => $description], $details);

            $journal = $this->postVersioned('fixed-assets:disposal:'.$asset->id, fn (string $key) => array_filter([
                'idempotency_key' => $key,
                'trx_date' => $date->toDateString(),
                'source_type' => self::DISPOSAL_SOURCE,
                'source_id' => (string) $asset->id,
                'description' => $description,
                'entity_id' => $asset->entity_id,
                'branch_id' => $asset->branch_id,
                'details' => $details,
            ], fn ($v) => $v !== null));

            $asset->forceFill([
                'asset_account_id' => $asset->asset_account_id ?? $this->account($asset, 'asset'),
                'status' => FixedAsset::STATUS_DISPOSED, 'disposed_at' => $date, 'disposal_type' => $data['type'],
                'disposal_proceeds' => $proceeds, 'disposal_journal_id' => $journal->id,
            ])->save();

            return ['asset' => $asset, 'journal' => $journal, 'book_value' => $book, 'fiscal_book_value' => Money::sub($cost, $this->fiscalAccumulated($asset, $period)), 'gain_loss' => $result];
        });
    }

    /**
     * Called inside the reversal transaction when a journal becomes `reversed`: a reversed depreciation journal frees
     * its periods (refused with 409 while one of its assets is disposed: reverse the disposal first); a reversed
     * disposal reactivates the asset.
     */
    public function journalReversed(JournalEntry $journal): void
    {
        if ($journal->source_type === self::DEPRECIATION_SOURCE) {
            $rows = FixedAssetDepreciation::query()->with('asset')->where('journal_entry_id', $journal->id)->get();
            if ($disposed = $rows->first(fn (FixedAssetDepreciation $r) => $r->asset->status !== FixedAsset::STATUS_ACTIVE)) {
                throw new StructureLockedException(Trans::get('fixed_assets.errors.reverse_disposed', ['code' => $disposed->asset->code]));
            }
            FixedAssetDepreciation::query()->where('journal_entry_id', $journal->id)->delete();
        } elseif ($journal->source_type === self::DISPOSAL_SOURCE) {
            FixedAsset::query()->where('disposal_journal_id', $journal->id)->get()->each(fn (FixedAsset $asset) => $asset->forceFill([
                'status' => FixedAsset::STATUS_ACTIVE, 'disposed_at' => null, 'disposal_type' => null, 'disposal_proceeds' => null, 'disposal_journal_id' => null,
            ])->save());
        }
    }

    // ---- Reports and deferred-tax feed -------------------------------------------------------------------------

    /**
     * Daftar Aset Tetap as of a date, also the deferred-tax feed: per asset the commercial and fiscal accumulated
     * depreciation and book value and the temporary difference (commercial - fiscal book value; positive = taxable
     * temporary difference). Months count when they end on or before $asOf. Filters: entity_id, branch_id, category_id.
     */
    public function register(mixed $asOf = null, array $filters = []): array
    {
        $asOf = Carbon::parse($asOf ?? now())->startOfDay();
        $through = $asOf->copy()->addDay()->day === 1 ? $asOf->format('Y-m') : $this->previousPeriod($asOf->format('Y-m'));
        $query = FixedAsset::query()->with(['category', 'depreciations'])->whereDate('acquisition_date', '<=', $asOf->toDateString())
            ->where(fn (Builder $q) => $q->whereNull('disposed_at')->orWhereDate('disposed_at', '>', $asOf->toDateString()))
            ->orderBy('code');
        $this->filter($query, $filters);
        if (! empty($filters['category_id'])) {
            $query->where('category_id', $filters['category_id']);
        }

        $rows = [];
        $totals = array_fill_keys(['cost', 'accumulated', 'book_value', 'fiscal_accumulated', 'fiscal_book_value', 'temporary_difference'], '0.00');
        foreach ($query->get() as $asset) {
            $cost = Money::of($asset->cost);
            $book = Money::sub($cost, $this->commercialAccumulated($asset, $through));
            $fiscalBook = Money::sub($cost, $this->fiscalAccumulated($asset, $through));
            $row = [
                'asset_id' => (string) $asset->id,
                'code' => $asset->code,
                'name' => $asset->name,
                'category' => $asset->category->name,
                'fiscal_group_key' => $asset->fiscal_group->value,
                'fiscal_group' => $asset->fiscal_group->label(),
                'acquisition_date' => $asset->acquisition_date->toDateString(),
                'entity_id' => $asset->entity_id,
                'branch_id' => $asset->branch_id,
                'cost' => $cost,
                'accumulated' => Money::sub($cost, $book),
                'book_value' => $book,
                'fiscal_accumulated' => Money::sub($cost, $fiscalBook),
                'fiscal_book_value' => $fiscalBook,
                'temporary_difference' => Money::sub($book, $fiscalBook),
            ];
            foreach (array_keys($totals) as $key) {
                $totals[$key] = Money::add($totals[$key], $row[$key]);
            }
            $rows[] = $row;
        }

        return ['report' => 'fixed_asset_register', 'title' => Trans::get('fixed_assets.reports.register'), 'as_of' => $asOf->toDateString(), 'rows' => $rows, 'totals' => $totals];
    }

    /**
     * Beda waktu (timing difference) of a fiscal year per asset: commercial depreciation booked in the year, fiscal
     * depreciation of the year, and on disposal the difference between the commercial and fiscal book value disposed.
     * koreksi = commercial - fiscal + disposal difference (positive = koreksi positif). Used by the fiscal reconciliation.
     */
    public function annualDifferences(int $year, array $filters = []): array
    {
        [$start, $end] = app(ClosingService::class)->fiscalYearRange($year);
        $from = $start->format('Y-m');
        $to = $end->format('Y-m');
        $query = FixedAsset::query()->with('depreciations')->whereDate('acquisition_date', '<=', $end->toDateString())
            ->where(fn (Builder $q) => $q->whereNull('disposed_at')->orWhereDate('disposed_at', '>=', $start->toDateString()))
            ->orderBy('code');
        $this->filter($query, $filters);

        $rows = [];
        $totals = array_fill_keys(['commercial_depreciation', 'fiscal_depreciation', 'disposal_difference', 'koreksi'], '0.00');
        foreach ($query->get() as $asset) {
            $inYear = fn (string $p) => $p >= $from && $p <= $to;
            $commercial = Money::sub($this->commercialAccumulated($asset, $to), $this->commercialAccumulated($asset, $this->previousPeriod($from)));
            $fiscal = Money::sub($this->fiscalAccumulated($asset, $to), $this->fiscalAccumulated($asset, $this->previousPeriod($from)));
            $disposal = '0.00';
            if ($asset->disposed_at !== null && $inYear($period = $asset->disposed_at->format('Y-m'))) {
                // commercial book value - fiscal book value at disposal = fiscal accumulated - commercial accumulated
                $disposal = Money::sub($this->fiscalAccumulated($asset, $period), $this->commercialAccumulated($asset, $period));
            }
            $row = [
                'asset_id' => (string) $asset->id,
                'code' => $asset->code,
                'name' => $asset->name,
                'fiscal_group' => $asset->fiscal_group->label(),
                'commercial_depreciation' => $commercial,
                'fiscal_depreciation' => $fiscal,
                'disposal_difference' => $disposal,
                'koreksi' => Money::add(Money::sub($commercial, $fiscal), $disposal),
            ];
            if (Money::isZero($commercial) && Money::isZero($fiscal) && Money::isZero($disposal)) {
                continue;
            }
            foreach (array_keys($totals) as $key) {
                $totals[$key] = Money::add($totals[$key], $row[$key]);
            }
            $rows[] = $row;
        }

        return ['year' => $year, 'rows' => $rows, 'totals' => $totals];
    }

    /** annualDifferences() for the fiscal reconciliation report; null before the 5.1 migration ran or without assets. */
    public function fiscalReconciliationFeed(int $year, array $filters = []): ?array
    {
        $model = new FixedAsset;
        if (! Schema::connection($model->getConnectionName())->hasTable($model->getTable()) || ! FixedAsset::query()->exists()) {
            return null;
        }

        return ['title' => Trans::get('fixed_assets.reports.timing_difference')] + $this->annualDifferences($year, $filters);
    }

    // ---- Helpers -----------------------------------------------------------------------------------------------

    /** Commercial accumulated depreciation through $period: posted rows plus the months covered by the opening balance. */
    public function commercialAccumulated(FixedAsset $asset, string $period): string
    {
        $posted = Money::sum($asset->depreciations->filter(fn (FixedAssetDepreciation $d) => $d->period <= $period)->map(fn (FixedAssetDepreciation $d) => Money::of($d->amount)));
        $opening = '0.00';
        if ($asset->opening_period !== null) {
            $limit = min($period, $asset->opening_period);
            $opening = Money::sum(array_filter($this->commercialSchedule($asset), fn (string $p) => $p <= $limit, ARRAY_FILTER_USE_KEY));
        }

        return Money::add($posted, $opening);
    }

    /** Fiscal accumulated depreciation through $period (no fiscal depreciation after the disposal month). */
    public function fiscalAccumulated(FixedAsset $asset, string $period): string
    {
        $limit = $asset->disposed_at !== null ? min($period, $asset->disposed_at->format('Y-m')) : $period;

        return Money::sum(array_filter($this->fiscalSchedule($asset), fn (string $p) => $p <= $limit, ARRAY_FILTER_USE_KEY));
    }

    /** Account for 'asset' | 'accumulated' | 'expense': the category's, else the (entity/branch-scoped) account role. */
    protected function account(FixedAsset $asset, string $kind): string
    {
        $own = ($kind === 'expense' ? null : $asset->{$kind.'_account_id'}) ?: $asset->category->{$kind.'_account_id'};

        return $own ? (string) $own : $this->roles->resolveOrFail(self::ROLES[$kind][$asset->fiscal_group->intangible() ? 1 : 0], $this->context($asset));
    }

    /** Fix the asset and accumulated accounts on the asset at its first posting (kept for later postings and the disposal). */
    protected function fixAccounts(FixedAsset $asset, ?string $accumulated): void
    {
        if ($asset->asset_account_id === null || $asset->accumulated_account_id === null) {
            $asset->forceFill([
                'asset_account_id' => $asset->asset_account_id ?? $this->account($asset, 'asset'),
                'accumulated_account_id' => $asset->accumulated_account_id ?? $accumulated ?? $this->account($asset, 'accumulated'),
            ])->save();
        }
    }

    protected function context(FixedAsset $asset): array
    {
        return array_filter(['entity_id' => $asset->entity_id, 'branch_id' => $asset->branch_id], fn ($v) => $v !== null && $v !== '');
    }

    protected function inOpening(FixedAsset $asset, string $period): bool
    {
        return $asset->opening_period !== null && $period <= $asset->opening_period;
    }

    /** Journal with idempotency key $base, or `$base:vN` when earlier versions were reversed. */
    protected function postVersioned(string $base, Closure $payload): JournalEntry
    {
        for ($version = 1; ; $version++) {
            $key = $version === 1 ? $base : $base.':v'.$version;
            if (JournalEntry::query()->where('idempotency_key', $key)->where('status', JournalStatus::REVERSED)->exists()) {
                continue;
            }

            return $this->journals->journalManual($payload($key));
        }
    }

    protected function filter(Builder $query, array $filters): void
    {
        foreach (['entity_id', 'branch_id'] as $column) {
            if (isset($filters[$column]) && $filters[$column] !== '') {
                $query->where($column, (string) $filters[$column]);
            }
        }
    }

    protected function previousPeriod(string $period): string
    {
        return Carbon::parse($period.'-01')->subMonthNoOverflow()->format('Y-m');
    }

    protected function fiscalYearStartMonth(): int
    {
        return min(12, max(1, (int) config('accounting.fiscal.start_month', 1)));
    }

    protected function validate(array $data, array $rules): array
    {
        return Validator::make($data, $rules)->validate();
    }
}
