<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Database\Seeders\AccountingSeeder;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\AccountCategory;
use ESolution\LaravelAccounting\Models\ReportMapping;
use ESolution\LaravelAccounting\Models\Service;
use ESolution\LaravelAccounting\Models\ServiceAccount;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ESolution\LaravelAccounting\Tests\TestCase;

class LocalizedAccountingSeederTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->configureSqliteConnection('testbench');
    }

    public function test_default_language_uses_indonesian_master_data(): void
    {
        Config::set('accounting.default_language', 'id');

        $this->migrateAccounting('testbench');
        $seeder = app(AccountingSeeder::class);
        $seeder->setContainer(app());
        $seeder->run();

        $this->assertSame('Aset', AccountCategory::where('category_code', 'ASSET')->value('category_name'));
        $this->assertSame('Kas', Account::where('code', '1000')->value('name'));
        $this->assertSame('Penjualan Tunai', Service::where('service_code', 'SALES_CASH')->value('service_name'));
        $this->assertSame('Penjualan Tunai - Kas/Bank', ServiceAccount::where('mapping_key', 'sales_cash_cash_d')->value('mapping_name'));
        $this->assertSame('Penjualan Tunai PPN 11%', Service::where('service_code', 'SALES_CASH_VAT')->value('service_name'));
        $this->assertSame('Penjualan Kredit PPN 11%', Service::where('service_code', 'SALES_CREDIT_VAT')->value('service_name'));
        $this->assertSame('Pembayaran PPN', Service::where('service_code', 'VAT_PAYMENT')->value('service_name'));
        $this->assertSame('Penjualan Tunai PPN 11% - Harga Pokok Penjualan', ServiceAccount::where('mapping_key', 'sales_cash_vat_cogs_d')->value('mapping_name'));
        $this->assertSame('Penjualan Kredit PPN 11% - Harga Pokok Penjualan', ServiceAccount::where('mapping_key', 'sales_credit_vat_cogs_d')->value('mapping_name'));
        $cashAccountId = Account::where('code', '1000')->value('id');
        $this->assertSame('Aset', ReportMapping::where('account_id', $cashAccountId)->value('report_group'));
    }

    public function test_configured_language_uses_english_master_data(): void
    {
        Config::set('accounting.default_language', 'en');

        $this->migrateAccounting('testbench');
        $seeder = app(AccountingSeeder::class);
        $seeder->setContainer(app());
        $seeder->run();

        $this->assertSame('Asset', AccountCategory::where('category_code', 'ASSET')->value('category_name'));
        $this->assertSame('Cash', Account::where('code', '1000')->value('name'));
        $this->assertSame('Cash Sales', Service::where('service_code', 'SALES_CASH')->value('service_name'));
        $this->assertSame('Cash Sales - Cash/Bank', ServiceAccount::where('mapping_key', 'sales_cash_cash_d')->value('mapping_name'));
        $this->assertSame('Cash Sales with VAT 11%', Service::where('service_code', 'SALES_CASH_VAT')->value('service_name'));
        $this->assertSame('Credit Sales with VAT 11%', Service::where('service_code', 'SALES_CREDIT_VAT')->value('service_name'));
        $this->assertSame('VAT Payment', Service::where('service_code', 'VAT_PAYMENT')->value('service_name'));
        $this->assertSame('Cash Sales with VAT 11% - Cost Of Goods Sold', ServiceAccount::where('mapping_key', 'sales_cash_vat_cogs_d')->value('mapping_name'));
        $this->assertSame('Credit Sales with VAT 11% - Cost Of Goods Sold', ServiceAccount::where('mapping_key', 'sales_credit_vat_cogs_d')->value('mapping_name'));
        $cashAccountId = Account::where('code', '1000')->value('id');
        $this->assertSame('Asset', ReportMapping::where('account_id', $cashAccountId)->value('report_group'));
    }

    private function configureSqliteConnection(string $name): void
    {
        Config::set("database.connections.{$name}", [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]);

        DB::purge($name);
        DB::reconnect($name);
    }

}
