<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\LaravelAccounting\Database\Seeders\AccountingSeeder;
use ESolution\LaravelAccounting\Exceptions\JournalImmutableException;
use ESolution\LaravelAccounting\Exceptions\TenantRequiredException;
use ESolution\LaravelAccounting\Facades\Accounting;
use ESolution\LaravelAccounting\Models\JournalTaxLine;
use ESolution\LaravelAccounting\Models\TaxCode;
use ESolution\LaravelAccounting\Support\LedgerDatabaseGuards;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/** Tax tables under column tenancy, and the database guards on posted tax lines. */
class TaxTenancyTest extends TestCase
{
    use RefreshDatabase;

    private function as(string $tenant, \Closure $callback): mixed
    {
        return app(TenantResolver::class)->runAs($tenant, $callback);
    }

    public function test_tax_codes_and_tax_lines_are_per_tenant(): void
    {
        config(['accounting.tenancy.mode' => 'column']);
        foreach (['tenant-a', 'tenant-b'] as $tenant) {
            $this->as($tenant, fn () => (new AccountingSeeder)->withOptions(['industry' => 'dagang', 'entity' => 'pt', 'tier' => 'sak_ep', 'locale' => 'id'])->run());
        }

        // Same code versions in both tenants (unique key per tenant).
        $this->assertSame(['tenant-a', 'tenant-b'], DB::table('acc_tax_codes')->where('code', 'PPN_UMUM')->whereDate('effective_from', '2025-01-01')->orderBy('tenant_id')->pluck('tenant_id')->all());

        $this->as('tenant-a', fn () => Accounting::taxPosting()->salesWithPpn(['trx_date' => '2026-03-10', 'price' => 1000000]));
        $this->assertSame('tenant-a', DB::table('acc_journal_tax_lines')->value('tenant_id'));
        $this->assertSame('110000.00', $this->as('tenant-a', fn () => Accounting::taxReports()->ppnSummary('2026-03')['keluaran']));
        $this->assertSame('0.00', $this->as('tenant-b', fn () => Accounting::taxReports()->ppnSummary('2026-03')['keluaran']));
        $this->assertSame(0, $this->as('tenant-b', fn () => JournalTaxLine::query()->count()));

        $this->expectException(TenantRequiredException::class);
        TaxCode::effective('PPN_UMUM', '2026-03-10');
    }

    public function test_posted_tax_lines_are_guarded_by_the_database_except_fill_once(): void
    {
        (new AccountingSeeder)->withOptions(['industry' => 'dagang', 'entity' => 'pt', 'tier' => 'sak_ep', 'locale' => 'id'])->run();
        Accounting::taxPosting()->salesWithPpn(['trx_date' => '2026-03-10', 'price' => 1000000]);
        $id = (string) DB::table('acc_journal_tax_lines')->value('id');

        if (self::databaseDriver() === 'sqlite') {
            $this->expectException(JournalImmutableException::class);
            $line = JournalTaxLine::query()->findOrFail($id);
            $line->amount = '1.00';
            $line->save();

            return;
        }
        $this->assertTrue(app(LedgerDatabaseGuards::class)->installed());

        foreach ([
            fn () => DB::table('acc_journal_tax_lines')->where('id', $id)->update(['amount' => 1]),
            fn () => DB::table('acc_journal_tax_lines')->where('id', $id)->delete(),
        ] as $statement) {
            try {
                DB::transaction($statement);
                $this->fail('The database accepted the statement.');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }

        // Filling the NULL document number once is allowed, changing it afterwards is not.
        DB::table('acc_journal_tax_lines')->where('id', $id)->update(['document_number' => '04002600000000001', 'document_date' => '2026-03-15']);
        $this->assertSame('04002600000000001', DB::table('acc_journal_tax_lines')->where('id', $id)->value('document_number'));
        try {
            DB::transaction(fn () => DB::table('acc_journal_tax_lines')->where('id', $id)->update(['document_number' => '04002600000000002']));
            $this->fail('A filled document number was changed.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }
}
