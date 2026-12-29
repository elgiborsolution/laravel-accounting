<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Models\JournalTaxLine;
use ESolution\LaravelAccounting\Testing\InteractsWithLedger;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

/** POST journals/mapped carries tax lines (5.0 G4): external services can post a sale with PPN over HTTP. */
class MappedJournalHttpTaxTest extends TestCase
{
    use InteractsWithLedger;
    use RefreshDatabase;

    private function sale(array $taxLine): TestResponse
    {
        return $this->postJson('/api/accounting/journals/mapped', [
            'service_code' => 'TAX_SALES_PPN',
            'trx_date' => '2026-03-10',
            'reference_no' => 'INV/2026/03/0001',
            'items' => [
                ['mapping_key' => 'tax_sales_receivable_d', 'amount' => '1110000'],
                ['mapping_key' => 'tax_sales_revenue_k', 'amount' => '1000000', 'tax_lines' => [$taxLine]],
                ['mapping_key' => 'tax_sales_ppn_k', 'amount' => '110000'],
            ],
        ]);
    }

    public function test_tax_lines_are_stored_and_validated(): void
    {
        $this->installLedger();
        $line = ['tax_code' => 'PPN_UMUM', 'direction' => 'output', 'dpp' => '1000000', 'dpp_nilai_lain' => '916667', 'rate' => '12', 'amount' => '110000', 'counterparty_name' => 'PT Pembeli Jaya'];

        $this->sale(['masa' => '2026-13'] + $line)->assertStatus(422)->assertJsonValidationErrors(['items.1.tax_lines.0.masa']);
        $this->assertSame(0, JournalTaxLine::query()->count());

        $this->sale($line)->assertCreated();
        $stored = JournalTaxLine::query()->sole();
        $this->assertSame('PT Pembeli Jaya', $stored->counterparty_name);
        $this->assertSame('2026-03', $stored->masa);
        $this->assertSame(0, bccomp((string) $stored->amount, '110000', 2));
    }
}
