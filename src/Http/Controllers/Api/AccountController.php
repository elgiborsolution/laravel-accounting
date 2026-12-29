<?php

namespace ESolution\LaravelAccounting\Http\Controllers\Api;

use Dedoc\Scramble\Attributes\QueryParameter;
use Dedoc\Scramble\Attributes\Response;
use ESolution\LaravelAccounting\Http\Controllers\BaseController;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\AccountCategory;
use ESolution\LaravelAccounting\Models\JournalEntryDetail;
use ESolution\LaravelAccounting\Models\MonthlyBalance;
use ESolution\LaravelAccounting\Services\AccountBalanceService;
use ESolution\LaravelAccounting\Repositories\AccountCategoryRepository;
use ESolution\LaravelAccounting\Repositories\AccountRepository;
use Illuminate\Http\Request;
use ESolution\LaravelAccounting\Support\AccountingCache;
use ESolution\LaravelAccounting\Support\Coa\AccountAttributes;
use Illuminate\Validation\Rule;

class AccountController extends BaseController
{
    protected $cacheKey = 'acc_accounts';

    /**
     * List accounts (optionally with category, category tree and balance).
     */
    #[QueryParameter('with', 'Comma-separated or array: `category`, `tree_category`, `balance`.', type: 'string')]
    #[QueryParameter('year', 'Balance year (default: current year).', type: 'int')]
    #[QueryParameter('month', 'Balance month 1-12 (default: current month).', type: 'int')]
    #[Response(200, type: 'array{status: int, message: string, data: list<Account>}')]
    public function index(Request $request, $tenantId = null)
    {
        $this->initializeTenantIfNeeded($tenantId);

        $search = $request->query('search');
        $with = $this->normalizeWithParameter($request->query('with'));
        $includeCategory = in_array('category', $with, true);
        $includeTreeCategory = in_array('tree_category', $with, true);
        $includeBalance = in_array('balance', $with, true);
        $balanceYear = (int) $request->query('year', now()->year);
        $balanceMonth = (int) $request->query('month', now()->month);
        $cacheKey = 'index_'
            .($search ? 'search_'.md5($search) : 'all')
            .'_with_'.($with ? implode('-', $with) : 'none')
            .($includeBalance ? '_period_'.$balanceYear.'_'.$balanceMonth : '');

        $cacheTags = $this->getCacheTags($tenantId);
        if ($includeBalance) {
            $cacheTags = array_values(array_unique(array_merge(
                $cacheTags,
                ['acc_account_categories', 'acc_journals'],
                $this->tenantTag($tenantId) ? ['acc_account_categories_tenant_'.$this->tenantTag($tenantId), 'acc_journals_tenant_'.$this->tenantTag($tenantId)] : []
            )));
        }

        $accounts = AccountingCache::remember($cacheTags, $cacheKey, function () use ($search, $includeCategory, $includeTreeCategory, $includeBalance, $balanceYear, $balanceMonth) {
            $data = Account::when($search, function ($query, $search) {
                $query->where('code', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%");
                })
                ->orderBy('code')
                ->get();

            if ($includeCategory) {
                $data = app(AccountRepository::class)->attachCategories($data);
            }

            if ($includeTreeCategory) {
                $data = $this->attachTreeCategories($data);
            }

            if ($includeBalance) {
                $data = $this->attachBalances($data, $balanceYear, $balanceMonth);
            }

            return $data;
        });

        return $this->successResponse('Accounts retrieved successfully', $accounts);
    }

    /**
     * Create an account.
     */
    public function store(Request $request, $tenantId = null)
    {
        $this->initializeTenantIfNeeded($tenantId);

        $validated = $request->validate([
            'category_id' => ['required', Rule::exists(AccountCategory::validationTable(), 'id')],
            'code' => ['required', 'string', 'max:30', Rule::unique(Account::validationTable(), 'code')],
            'name' => 'required|string|max:200',
            'is_postable' => 'nullable|boolean',
            'status' => 'nullable|boolean',
        ] + AccountAttributes::rules());

        $account = Account::create($validated);
        $this->clearCache($tenantId);

        return $this->successResponse('Account created successfully', $account, 201);
    }

    /**
     * Show an account with its balance for the given period.
     */
    #[QueryParameter('year', 'Balance year (default: current year).', type: 'int')]
    #[QueryParameter('month', 'Balance month 1-12 (default: current month).', type: 'int')]
    #[Response(200, type: 'array{status: int, message: string, data: Account}')]
    public function show(Request $request, $tenantId = null, $id = null)
    {
        if ($id === null) {
            $id = $tenantId;
            $tenantId = null;
        }
        $this->initializeTenantIfNeeded($tenantId);

        $balanceYear = (int) $request->query('year', now()->year);
        $balanceMonth = (int) $request->query('month', now()->month);
        $cacheKey = 'show_'.$id.'_period_'.$balanceYear.'_'.$balanceMonth;

        $cacheTags = $this->getCacheTags($tenantId);
        $cacheTags = array_values(array_unique(array_merge(
            $cacheTags,
            ['acc_account_categories', 'acc_journals'],
            $this->tenantTag($tenantId) ? ['acc_account_categories_tenant_'.$this->tenantTag($tenantId), 'acc_journals_tenant_'.$this->tenantTag($tenantId)] : []
        )));

        $account = AccountingCache::remember($cacheTags, $cacheKey, function () use ($id, $balanceYear, $balanceMonth) {
            $acc = Account::findOrFail($id);
            $acc = app(AccountRepository::class)->attachCategories(collect([$acc]))->first();
            $balance = app(AccountBalanceService::class)->getBalances([$acc->id], $balanceYear, $balanceMonth)->get($acc->id);

            if ($balance) {
                $acc->setRelation('balance', collect($balance));
            }

            return $acc;
        });

        return $this->successResponse('Account retrieved successfully', $account);
    }

    /**
     * Update an account.
     */
    public function update(Request $request, $tenantId = null, $id = null)
    {
        if ($id === null) {
            $id = $tenantId;
            $tenantId = null;
        }
        $this->initializeTenantIfNeeded($tenantId);

        $account = Account::findOrFail($id);

        $validated = $request->validate([
            'category_id' => ['nullable', Rule::exists(AccountCategory::validationTable(), 'id')],
            'code' => ['nullable', 'string', 'max:30', Rule::unique(Account::validationTable(), 'code')->ignore($id)],
            'name' => 'nullable|string|max:200',
            'is_postable' => 'nullable|boolean',
            'status' => 'nullable|boolean',
        ] + AccountAttributes::rules());

        $account->update($validated);
        $this->clearCache($tenantId);

        return $this->successResponse('Account updated successfully', $account);
    }

    /**
     * Delete an account; one with ledger history is deactivated instead.
     */
    public function destroy(Request $request, $tenantId = null, $id = null)
    {
        if ($id === null) {
            $id = $tenantId;
            $tenantId = null;
        }
        $this->initializeTenantIfNeeded($tenantId);

        $account = Account::findOrFail($id);

        // Ledger lines must survive: accounts with ledger history are deactivated, not deleted.
        // shortcut: only the current transaction connection is checked; with a shared master DB other tenants' ledgers are not (the FK is absent there too).
        if (JournalEntryDetail::query()->where('account_id', $account->id)->exists()
            || MonthlyBalance::query()->where('account_id', $account->id)->exists()) {
            $account->status = false;
            $account->save();
            $this->clearCache($tenantId);

            return $this->successResponse('Account has ledger history and cannot be deleted; it was deactivated instead.', [
                'deleted' => false,
                'deactivated' => true,
                'account' => $account,
            ]);
        }

        $account->delete();
        $this->clearCache($tenantId);

        return $this->successResponse('Account deleted successfully');
    }

    /**
     * Toggle an account's active status.
     */
    public function toggleStatus(Request $request, $tenantId = null, $id = null)
    {
        if ($id === null) {
            $id = $tenantId;
            $tenantId = null;
        }
        $this->initializeTenantIfNeeded($tenantId);

        $account = Account::findOrFail($id);
        $account->status = ! $account->status;
        $account->save();
        $this->clearCache($tenantId);

        return $this->successResponse('Account status toggled successfully', $account);
    }

    protected function clearCache($tenantId = null)
    {
        AccountingCache::flush($this->getCacheTags($tenantId));
        AccountingCache::flush(array_merge(['acc_account_categories'], $this->tenantTag($tenantId) ? ['acc_account_categories_tenant_'.$this->tenantTag($tenantId)] : []));
    }

    protected function normalizeWithParameter(mixed $with): array
    {
        if (is_array($with)) {
            $values = [];

            foreach ($with as $value) {
                if (is_array($value)) {
                    foreach ($value as $nested) {
                        $values[] = trim((string) $nested);
                    }

                    continue;
                }

                foreach (explode(',', (string) $value) as $part) {
                    $values[] = trim($part);
                }
            }

            $with = $values;
        } elseif (is_string($with)) {
            $with = array_map('trim', explode(',', $with));
        } else {
            return [];
        }

        $with = array_values(array_filter($with, fn ($item) => $item !== ''));
        $with = array_values(array_intersect($with, ['category', 'tree_category', 'balance']));
        sort($with);

        return $with;
    }

    protected function attachTreeCategories($accounts)
    {
        $categoryRepository = app(AccountCategoryRepository::class);
        $categoriesById = $categoryRepository->allOrdered()->keyBy('id');

        return $accounts->map(function (Account $account) use ($categoriesById, $categoryRepository) {
            $category = $categoriesById->get($account->category_id);

            if (! $category) {
                return $account;
            }

            $category->setRelation('tree_category', $categoryRepository->buildLineage($category));
            $account->setRelation('tree_category', $category->getRelation('tree_category'));

            return $account;
        });
    }

    protected function attachBalances($accounts, int $year, int $month)
    {
        $balanceMap = app(AccountBalanceService::class)->getBalances(
            $accounts->pluck('id')->all(),
            $year,
            $month
        );

        return $accounts->map(function (Account $account) use ($balanceMap) {
            $balance = $balanceMap->get($account->id);

            if ($balance) {
                $account->setRelation('balance', collect($balance));
            }

            return $account;
        });
    }
}
