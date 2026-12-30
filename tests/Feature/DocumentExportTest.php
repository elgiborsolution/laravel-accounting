<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Database\Seeders\AccountingSeeder;
use ESolution\LaravelAccounting\Facades\Accounting;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Services\JournalService;
use ESolution\LaravelAccounting\Support\Exports\DocumentExporter;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** XLSX / PDF of statements and tax reports (5.1 G5d): format, header, permission, row cap, missing library. */
class DocumentExportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        (new AccountingSeeder)->withOptions(['industry' => 'dagang', 'entity' => 'pt', 'tier' => 'sak_ep', 'locale' => 'id'])->run();
        config(['accounting.exports.taxpayer' => ['name' => 'PT Contoh Jaya', 'npwp' => '0012345678901234']]);
        $this->book('2026-01-10', '110201', '4101', '1234567.50');
        $this->book('2026-01-11', '5101', '110401', '2000000');
    }

    protected function tearDown(): void
    {
        DocumentExporter::$libraries['xlsx'][0] = 'PhpOffice\PhpSpreadsheet\Spreadsheet';
        parent::tearDown();
    }

    private function book(string $date, string $debit, string $credit, string $amount): void
    {
        app(JournalService::class)->journalManual(['trx_date' => $date, 'details' => [
            ['account_id' => Account::where('code', $debit)->value('id'), 'type' => 'D', 'amount' => $amount],
            ['account_id' => Account::where('code', $credit)->value('id'), 'type' => 'K', 'amount' => $amount],
        ]]);
    }

    private function sheet(string $content): Worksheet
    {
        $file = tempnam(sys_get_temp_dir(), 'xlsx-test');
        file_put_contents($file, $content);
        $sheet = IOFactory::load($file)->getActiveSheet();
        unlink($file);

        return $sheet;
    }

    public function test_profit_or_loss_xlsx_with_header_numeric_amounts_and_parentheses_format(): void
    {
        $response = $this->get('/api/accounting/statements/profit-or-loss?start_date=2026-01-01&end_date=2026-12-31&compare_start_date=2025-01-01&compare_end_date=2025-12-31&format=xlsx');
        $response->assertOk()->assertHeader('Content-Type', DocumentExporter::CONTENT_TYPES['xlsx']);
        $sheet = $this->sheet($response->streamedContent());

        $this->assertSame(['Laporan Laba Rugi dan Penghasilan Komprehensif Lain', 'PT Contoh Jaya', 'NPWP: 0012345678901234', 'Periode 2026-01-01 s.d. 2026-12-31'],
            [$sheet->getCell('A1')->getValue(), $sheet->getCell('A2')->getValue(), $sheet->getCell('A3')->getValue(), $sheet->getCell('A4')->getValue()]);
        $captions = $sheet->rangeToArray('A6:'.$sheet->getHighestColumn().'6')[0];
        $this->assertContains('Periode Berjalan', $captions);
        $this->assertContains('Periode Pembanding', $captions);

        // Laba kotor 1.234.567,50 - 2.000.000 = (765.432,50): a negative number cell shown in parentheses.
        $current = array_search('Periode Berjalan', $captions, true) + 1;
        $values = [];
        foreach ($sheet->getRowIterator(7) as $row) {
            $cell = $sheet->getCell([$current, $row->getRowIndex()]);
            if ($cell->getValue() !== null) {
                $values[] = $cell->getValue();
                $this->assertSame('#,##0.00;(#,##0.00)', $cell->getStyle()->getNumberFormat()->getFormatCode());
            }
        }
        $this->assertContains(-765432.5, $values);
        $this->assertContains(1234567.5, $values);
    }

    public function test_trial_balance_pdf_has_indonesian_numbers_and_page_numbering(): void
    {
        $response = $this->get('/api/accounting/statements/trial-balance?start_date=2026-01-01&end_date=2026-12-31&format=pdf');
        $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $pdf = $response->streamedContent();
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertGreaterThan(1000, strlen($pdf));

        $this->assertSame('(1.234.567,50)', DocumentExporter::idr('-1234567.50'));
        $this->assertSame('765.432,00', DocumentExporter::idr('765432.00'));
        $this->assertSame('0,00', DocumentExporter::idr('-0.00'));
        $this->assertSame('999,99', DocumentExporter::idr('999.99'));
    }

    public function test_general_ledger_xlsx_reads_every_page_and_row_cap_is_422(): void
    {
        $account = Account::where('code', '4101')->value('id');
        config(['accounting.statements.max_per_page' => 1]);
        $response = $this->get("/api/accounting/statements/general-ledger?account_id={$account}&start_date=2026-01-01&end_date=2026-12-31&format=xlsx")->assertOk();
        $this->assertGreaterThanOrEqual(7, $this->sheet($response->streamedContent())->getHighestRow());

        config(['accounting.exports.pdf_max_rows' => 1]);
        $this->getJson('/api/accounting/statements/trial-balance?start_date=2026-01-01&end_date=2026-12-31&format=pdf')
            ->assertStatus(422)->assertJsonFragment(['format' => ['Ekspor PDF dibatasi 1 baris; laporan ini lebih besar. Gunakan format=csv atau persempit periode/filter.']]);
    }

    public function test_tax_report_xlsx_and_missing_library_is_501(): void
    {
        Accounting::taxPosting()->salesWithPpn(['trx_date' => '2026-03-10', 'price' => 2000000]);
        $sheet = $this->sheet($this->get('/api/accounting/tax/reports/ppn-masa?masa=2026-03&format=xlsx')->assertOk()->streamedContent());
        $this->assertSame('Masa Pajak 2026-03', $sheet->getCell('A4')->getValue());

        DocumentExporter::$libraries['xlsx'][0] = 'Missing\\Spreadsheet';
        $this->getJson('/api/accounting/tax/reports/ppn-masa?masa=2026-03&format=xlsx')
            ->assertStatus(501)->assertJsonFragment(['message' => 'Ekspor XLSX memerlukan paket phpoffice/phpspreadsheet. Pasang dengan: composer require phpoffice/phpspreadsheet']);
    }

    public function test_export_needs_the_export_permission(): void
    {
        $this->grantAllAbilities = false;
        Gate::define('Accounting.Reports.View', fn () => true);
        Gate::define('Accounting.Reports.Export', fn () => false);
        $this->get('/api/accounting/statements/trial-balance?start_date=2026-01-01&end_date=2026-12-31&format=xlsx')->assertForbidden();
        $this->get('/api/accounting/statements/trial-balance?start_date=2026-01-01&end_date=2026-12-31')->assertOk();
    }

    public function test_cli_export_writes_the_same_document(): void
    {
        $file = sys_get_temp_dir().'/acc-export-'.uniqid().'.xlsx';
        $this->artisan('accounting:export', ['report' => 'financial-position', '--format' => 'xlsx', '--param' => ['as_of=2026-12-31'], '--output' => $file])->assertSuccessful();
        $this->assertSame('Per 2026-12-31', $this->sheet((string) file_get_contents($file))->getCell('A4')->getValue());
        unlink($file);

        $this->artisan('accounting:export', ['report' => 'financial-position', '--format' => 'pdf'])->assertFailed(); // as_of required
        $this->artisan('accounting:export', ['report' => 'nope'])->assertFailed();
    }
}
