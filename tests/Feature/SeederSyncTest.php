<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\JournalEntryDetail;
use ESolution\LaravelAccounting\Models\ServiceAccount;
use ESolution\LaravelAccounting\Services\JournalService;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

/** X7: the 4.x flat seeders keep app changes unless accounting.seeding.sync. X8: STOCK_TRANSFER has mappings and posts. */
class SeederSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed4x();
    }

    private function seed4x(bool $sync = false): void
    {
        config(['accounting.seeding.sync' => $sync]);
        foreach (['AccountCategorySeeder', 'AccountSeeder', 'ServiceSeeder', 'ServiceAccountSeeder'] as $seeder) {
            $this->artisan('db:seed', ['--class' => 'ESolution\\LaravelAccounting\\Database\\Seeders\\'.$seeder])->assertSuccessful();
        }
    }

    public function test_reseeding_keeps_customised_rows_and_sync_resets_them(): void
    {
        Account::where('code', '1000')->first()->update(['name' => 'Kas Toko']);
        $mapping = ServiceAccount::where('mapping_key', 'sales_cash_cash_d')->first();
        $mapping->update(['mapping_name' => 'Custom']);
        $accounts = Account::count();

        $this->seed4x();
        $this->assertSame('Kas Toko', Account::where('code', '1000')->value('name'));
        $this->assertSame('Custom', $mapping->fresh()->mapping_name);
        $this->assertSame($accounts, Account::count());

        $this->seed4x(sync: true);
        $this->assertSame('Kas', Account::where('code', '1000')->value('name'));
        $this->assertSame('Penjualan Tunai - Kas/Bank', $mapping->fresh()->mapping_name);
    }

    public function test_stock_transfer_service_posts_from_its_mappings(): void
    {
        $this->assertSame(2, ServiceAccount::whereHas('service', fn ($q) => $q->where('service_code', 'STOCK_TRANSFER'))->count());

        $journal = app(JournalService::class)->journalByMapping([
            'service_code' => 'STOCK_TRANSFER',
            'trx_date' => '2026-07-10',
            'items' => [
                ['mapping_key' => 'stock_transfer_destination_d', 'amount' => '250.00'],
                ['mapping_key' => 'stock_transfer_source_k', 'amount' => '250.00'],
            ],
        ]);

        $this->assertSame(2, JournalEntryDetail::where('journal_entry_id', $journal->id)->count());
    }
}
