<?php

namespace ESolution\LaravelAccounting\Tests\Support;

use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\AccountCategory;
use ESolution\LaravelAccounting\Models\Service;
use ESolution\LaravelAccounting\Models\ServiceAccount;
use ESolution\LaravelAccounting\Services\JournalService;

trait SeedsLedger
{
    /** @var array<string, Account> */
    protected array $acc = [];

    protected function seedLedgerAccounts(): void
    {
        $this->artisan('db:seed', ['--class' => 'ESolution\\LaravelAccounting\\Database\\Seeders\\AccountCategorySeeder']);

        foreach ([
            'cash' => ['CASH_CASH_EQUIVALENT', '1001', 'Cash'],
            'capital' => ['EQUITY', '3001', 'Capital'],
            'revenue' => ['SALES_REVENUE', '4001', 'Sales'],
            'expense' => ['OPERATING_EXPENSE', '6001', 'Rent'],
            'receivable' => ['ACCOUNT_RECEIVABLE', '1101', 'Accounts Receivable'],
            'equipment' => ['FIXED_ASSET', '1230', 'Office Equipment'],
            'depreciation' => ['FIXED_ASSET', '1251', 'Accumulated Depreciation'],
            'payable' => ['CURRENT_LIABILITY', '2001', 'Accounts Payable'],
            'loan' => ['LONG_TERM_LIABILITY', '2200', 'Bank Loan'],
            'retained' => ['EQUITY', '3101', 'Retained Earnings'],
        ] as $key => [$categoryCode, $code, $name]) {
            $this->acc[$key] = Account::create([
                'category_id' => AccountCategory::where('category_code', $categoryCode)->value('id'),
                'code' => $code,
                'name' => $name,
                'is_postable' => true,
                'status' => true,
            ] + ($key === 'depreciation' ? ['is_contra' => true, 'cash_flow_tag' => 'depreciation', 'cash_flow_activity' => 'operating'] : []));
        }
    }

    /** Post a balanced two-line manual journal: debit $debit, credit $credit. */
    protected function postJournal(string $date, string $debit, string $credit, string|int|float $amount)
    {
        return app(JournalService::class)->journalManual([
            'trx_date' => $date,
            'details' => [
                ['account_id' => $this->acc[$debit]->id, 'type' => 'D', 'amount' => $amount],
                ['account_id' => $this->acc[$credit]->id, 'type' => 'K', 'amount' => $amount],
            ],
        ]);
    }

    /** Service "TEST_SALE" with cash (D) and revenue (K) mappings for journalByMapping. */
    protected function seedSaleService(): Service
    {
        $service = Service::create([
            'service_code' => 'TEST_SALE',
            'service_name' => 'Test sale',
            'module_name' => 'TEST',
            'description' => null,
            'is_active' => true,
        ]);

        foreach ([['sale_cash_d', 'D', 'cash', 1], ['sale_revenue_k', 'K', 'revenue', 2]] as [$key, $position, $account, $seq]) {
            ServiceAccount::create([
                'service_id' => $service->id,
                'mapping_key' => $key,
                'mapping_name' => $key,
                'position' => $position,
                'account_id' => $this->acc[$account]->id,
                'sequence_no' => $seq,
                'is_dynamic' => false,
                'is_required' => true,
                'status' => true,
            ]);
        }

        return $service;
    }
}
