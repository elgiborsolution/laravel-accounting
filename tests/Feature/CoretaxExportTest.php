<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use Closure;
use DOMDocument;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\LaravelAccounting\Contracts\TaxExportDataProvider;
use ESolution\LaravelAccounting\Database\Seeders\AccountingSeeder;
use ESolution\LaravelAccounting\Facades\Accounting;
use ESolution\LaravelAccounting\Models\JournalTaxLine;
use ESolution\LaravelAccounting\Services\CoretaxExportService;
use ESolution\LaravelAccounting\Support\Exports\ConfigTaxExportDataProvider;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Coretax XML (5.1 G5d): golden files are DJP's published samples / converter rows (tests/Fixtures/coretax,
 * provenance in docs/coretax.md), compared after C14N; bupot output is also validated against the XSD embedded
 * in DJP's converters.
 */
class CoretaxExportTest extends TestCase
{
    use RefreshDatabase;

    private const FIXTURES = __DIR__.'/../Fixtures/coretax/';

    /** @var Closure(JournalTaxLine, string): array */
    private Closure $details;

    private array $taxpayer = [];

    protected function setUp(): void
    {
        parent::setUp();
        (new AccountingSeeder)->withOptions(['industry' => 'dagang', 'entity' => 'pt', 'tier' => 'sak_ep', 'locale' => 'id'])->run();
        $this->details = fn () => [];
        $test = $this;
        $this->app->instance(TaxExportDataProvider::class, new class($test) implements TaxExportDataProvider
        {
            public function __construct(private CoretaxExportTest $test) {}

            public function taxpayer(?string $entityId): array
            {
                return $this->test->taxpayerFor($entityId);
            }

            public function lineDetails(JournalTaxLine $line, string $form): array
            {
                return $this->test->detailsFor($line, $form);
            }
        });
    }

    public function taxpayerFor(?string $entityId): array
    {
        return $this->taxpayer;
    }

    public function detailsFor(JournalTaxLine $line, string $form): array
    {
        return ($this->details)($line, $form);
    }

    private function export(string $form, string $masa, array $options = []): string
    {
        return app(CoretaxExportService::class)->export($form, $masa, $options)['xml'];
    }

    private function c14n(string $xml): string
    {
        $doc = new DOMDocument;
        $doc->preserveWhiteSpace = false;
        $doc->loadXML($xml, LIBXML_NOBLANKS);

        return $doc->C14N();
    }

    private function assertGolden(string $fixture, string $xml): void
    {
        $this->assertSame($this->c14n((string) file_get_contents(self::FIXTURES.$fixture)), $this->c14n($xml));
    }

    private function assertValidAgainst(string $xsd, string $xml): void
    {
        $doc = new DOMDocument;
        $doc->loadXML($xml);
        libxml_use_internal_errors(true);
        $valid = $doc->schemaValidate(self::FIXTURES.$xsd);
        $errors = array_map(fn ($e) => trim($e->message), libxml_get_errors());
        libxml_clear_errors();
        $this->assertTrue($valid, implode("\n", $errors));
    }

    /** Journal through a seeded service with explicit tax lines on one item. */
    private function journal(string $service, string $date, array $items, ?string $reference = null): void
    {
        Accounting::journal()->journalByMapping(array_filter(['service_code' => $service, 'trx_date' => $date, 'reference_no' => $reference, 'items' => $items]));
    }

    private function withholding(string $date, string $dpp, string $amount, array $taxLine): void
    {
        $this->journal('TAX_VENDOR_PAYMENT_WHT', $date, [
            ['mapping_key' => 'tax_vendor_payment_payable_d', 'amount' => $dpp],
            ['mapping_key' => 'tax_vendor_payment_cash_k', 'amount' => bcsub($dpp, $amount, 2)],
            ['mapping_key' => 'tax_vendor_payment_withholding_k', 'amount' => $amount, 'tax_lines' => [$taxLine + ['direction' => 'output', 'dpp' => $dpp, 'amount' => $amount]]],
        ]);
    }

    private function seedFakturSample(): void
    {
        // DJP Sample Faktur PK Template v.1.4: kode 07 (PPN not collected, so not posted), PPnBM 20%.
        $common = ['counterparty_npwp' => '1091031210912281', 'counterparty_nitku' => '1091031210912281000000', 'counterparty_id_type' => 'TIN',
            'counterparty_country' => 'IND', 'document_type' => 'faktur', 'facility_code' => 'TD.01102', 'kode_transaksi' => '07', 'direction' => 'output'];
        $this->journal('TAX_SALES_PPN', '2025-02-02', [
            ['mapping_key' => 'tax_sales_receivable_d', 'amount' => '2900000'],
            ['mapping_key' => 'tax_sales_revenue_k', 'amount' => '2900000', 'tax_lines' => [
                $common + ['tax_code' => 'PPN_TIDAK_DIPUNGUT', 'dpp' => '2900000', 'dpp_nilai_lain' => '2900000', 'rate' => '11', 'amount' => '319000'],
                $common + ['tax_code' => 'PPNBM', 'dpp' => '2900000', 'rate' => '20', 'amount' => '580000'],
            ]],
        ]);
        $this->taxpayer = ['npwp' => '1091031210912281'];
        $this->details = fn () => [
            'add_info' => 'TD.00502', 'custom_doc' => '00004092893220241216000270', 'custom_doc_month_year' => '122024', 'buyer_email' => 'someemail@gmail.com',
            'items' => [['opt' => 'A', 'code' => '000000', 'name' => 'Barang', 'unit' => 'UM.0001', 'price' => '15000', 'qty' => '200', 'discount' => '100000',
                'tax_base' => '2900000', 'other_tax_base' => '2900000', 'vat_rate' => '11', 'vat' => '319000', 'stlg_rate' => '20', 'stlg' => '580000']],
        ];
    }

    public function test_efaktur_matches_the_djp_sample(): void
    {
        $this->seedFakturSample();

        $this->assertGolden('efaktur-djp-sample-v1.4.xml', $this->export('efaktur', '2025-02'));
    }

    public function test_efaktur_default_goods_line_from_the_tax_line_and_xml_escaping(): void
    {
        Accounting::taxPosting()->salesWithPpn(['trx_date' => '2026-03-10', 'price' => 2000000, 'reference_no' => 'INV/2026/<01>&',
            'counterparty' => ['name' => 'PT Maju & Jaya "Abadi"', 'npwp' => '0987654321098000']]);
        $this->taxpayer = ['npwp' => '012345678901234', 'nitku' => '0012345678901234000001'];
        $this->details = fn () => ['opt' => 'B', 'unit' => 'UM.0030', 'name' => 'Jasa konsultasi <IT>'];

        $xml = $this->export('efaktur', '2026-03');
        $doc = simplexml_load_string($xml);
        $this->assertSame('0012345678901234', (string) $doc->TIN); // 15-digit NPWP -> 0 + 15
        $invoice = $doc->ListOfTaxInvoice->TaxInvoice;
        $this->assertSame(['2026-03-10', 'Normal', '04', 'INV/2026/<01>&', '0012345678901234000001', '0987654321098000', 'TIN', 'IDN', 'PT Maju & Jaya "Abadi"', '0987654321098000000000'],
            [(string) $invoice->TaxInvoiceDate, (string) $invoice->TaxInvoiceOpt, (string) $invoice->TrxCode, (string) $invoice->RefDesc, (string) $invoice->SellerIDTKU,
                (string) $invoice->BuyerTin, (string) $invoice->BuyerDocument, (string) $invoice->BuyerCountry, (string) $invoice->BuyerName, (string) $invoice->BuyerIDTKU]);
        $good = $invoice->ListOfGoodService->GoodService;
        $this->assertSame(['B', '000000', 'Jasa konsultasi <IT>', 'UM.0030', '2000000', '1', '0', '2000000', '1833333', '12', '220000', '0', '0'],
            array_map('strval', array_values((array) $good)));
        $this->assertStringContainsString('<RefDesc>INV/2026/&lt;01&gt;&amp;</RefDesc>', $xml);
        $this->assertStringContainsString('<BuyerDocumentNumber/>', $xml);
        $this->assertSame($xml, $this->export('efaktur', '2026-03'), 'deterministic');
    }

    public function test_efaktur_skips_numbered_and_cancelled_lines(): void
    {
        $post = Accounting::taxPosting();
        $post->salesWithPpn(['trx_date' => '2026-03-10', 'price' => 1000000, 'document_number' => '04002600000000001', 'counterparty' => ['npwp' => '0987654321098000']]);
        $cancelled = $post->salesWithPpn(['trx_date' => '2026-03-11', 'price' => 3000000, 'counterparty' => ['npwp' => '0987654321098000']]);
        Accounting::journal()->reverse($cancelled->id, 'batal', 'original');
        $post->salesWithPpn(['trx_date' => '2026-03-12', 'price' => 5000000, 'counterparty' => ['npwp' => '0987654321098000']]);
        $this->taxpayer = ['npwp' => '0012345678901234'];
        $this->details = fn () => ['opt' => 'A', 'unit' => 'UM.0018'];

        $export = app(CoretaxExportService::class)->export('efaktur', '2026-03');
        $this->assertSame([1, 1], [$export['records'], $export['skipped']]);
        $this->assertSame(['5000000'], array_map('strval', simplexml_load_string($export['xml'])->xpath('//TaxBase')));
        $this->assertSame(2, app(CoretaxExportService::class)->export('efaktur', '2026-03', ['include_numbered' => true])['records']);
    }

    public function test_validation_lists_every_problem_per_line_and_writes_nothing(): void
    {
        Accounting::taxPosting()->salesWithPpn(['trx_date' => '2026-03-10', 'price' => 1000000, 'counterparty' => ['nik' => '3201012345678901', 'id_type' => 'National ID']]);
        $this->withholding('2026-03-15', '1000000', '20000', ['tax_code' => 'PPH23_JASA_TEKNIK']);
        $this->taxpayer = ['npwp' => '0012345678901234'];

        try {
            $this->export('efaktur', '2026-03');
            $this->fail('expected 422');
        } catch (ValidationException $e) {
            $messages = implode("\n", collect($e->errors())->flatten()->all());
            $this->assertCount(1, $e->errors());
            foreach (['Nama pembeli wajib diisi', 'Alamat pembeli wajib diisi', 'Barang/jasa (A/B) wajib diisi', 'Satuan ukur (UM.xxxx) wajib diisi'] as $expected) {
                $this->assertStringContainsString($expected, $messages);
            }
            $this->assertStringContainsString('JV/2026/03/', $messages);
        }

        try {
            $this->export('bppu', '2026-03');
            $this->fail('expected 422');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('NPWP/NIK penerima penghasilan wajib diisi', implode("\n", collect($e->errors())->flatten()->all()));
        }

        $this->taxpayer = [];
        $this->expectException(ValidationException::class);
        $this->export('bppu', '2026-03');
    }

    public function test_amounts_with_sen_are_refused_not_rounded(): void
    {
        $this->withholding('2026-03-15', '1000000.50', '20000', ['tax_code' => 'PPH23_JASA_TEKNIK', 'counterparty_npwp' => '0987654321098000']);
        $this->taxpayer = ['npwp' => '0012345678901234'];

        try {
            $this->export('bppu', '2026-03');
            $this->fail('expected 422');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('DPP harus rupiah penuh', implode("\n", collect($e->errors())->flatten()->all()));
        }
    }

    public function test_bppu_matches_the_djp_official_sample_and_xsd(): void
    {
        $rows = [
            ['1671112505640003', null, '24-101-01', '15', 'PPH23_JASA_TEKNIK', 'CommercialInvoice', 'ABC123', '2024-01-13'],
            ['3573010605830007', 'DTP', '24-104-05', '2', 'PPH23_JASA_TEKNIK', 'CommercialInvoice', 'ABC123', '2024-01-13'],
            ['3301200503970004', 'PP23', '28-423-01', '0.5', 'PPH42_SEWA_TANAH_BANGUNAN', 'TaxInvoice', '0100012292489165', '2022-02-26'],
            ['0811034248502000', 'ETC', '24-101-01', '1', 'PPH23_JASA_TEKNIK', 'CommercialInvoice', 'ABC123', '2024-01-13'],
        ];
        $docs = [];
        foreach ($rows as [$tin, $facility, $object, $rate, $code, $document, $number, $documentDate]) {
            $amount = bcdiv(bcmul('100000000', $rate, 2), '100', 2);
            $this->withholding('2024-01-13', '100000000', $amount, array_filter(['tax_code' => $code, 'counterparty_npwp' => $tin, 'facility_code' => $facility,
                'coretax_object_code' => $object, 'rate' => $rate, 'reference_document_number' => $number, 'document_date' => '2024-01-21']));
            $docs[$tin] = ['document' => $document, 'document_date' => $documentDate];
        }
        $this->taxpayer = ['npwp' => '0029482015507000'];
        $this->details = fn (JournalTaxLine $line) => $docs[$line->counterparty_npwp];

        $xml = $this->export('bppu', '2024-01');
        $this->assertGolden('bppu-djp-sample.xml', $xml);
        $this->assertValidAgainst('bppu-djp-embedded.xsd', $xml);
    }

    public function test_bp21_matches_the_djp_converter_rows_and_xsd(): void
    {
        // DJP BP21 v.4 DATA rows 1-3: TER (deemed 100), tenaga ahli Ps. 17 (deemed 50: the ledger keeps DPP = 50%), harian.
        $rows = [
            ['PPH21_TER_HARIAN', '21-100-35', '14058150', '6', null, 'K/0', 'Announcement', 'ABC123', '2024-01-13'],
            ['PPH21_BUKAN_PEGAWAI', null, '5000000', '5', 'DTP', 'TK/0', 'CommercialInvoice', '0100012292489165', '2022-02-26'],
            ['PPH21_TER_HARIAN', '21-100-24', '2000000', '0.5', 'ETC', 'K/1', 'Contract', 'ABC123', '2024-01-13'],
        ];
        $docs = [];
        foreach ($rows as $i => [$code, $object, $dpp, $rate, $facility, $ptkp, $document, $number, $date]) {
            $this->withholding('2025-01-01', $dpp, bcdiv(bcmul($dpp, $rate, 2), '100', 0), array_filter(['tax_code' => $code, 'document_type' => 'bupot_bp21',
                'coretax_object_code' => $object, 'rate' => $rate, 'facility_code' => $facility, 'counterparty_npwp' => '3172024806201234', 'reference_document_number' => $number]));
            $docs[$dpp] = ['ptkp_status' => $ptkp, 'document' => $document, 'document_date' => $date];
        }
        $this->taxpayer = ['npwp' => '3172022407981234'];
        $this->details = fn (JournalTaxLine $line) => $docs[(string) (int) $line->dpp];

        $this->assertGolden('bp21-djp-converter-v4-rows.xml', $this->export('bp21', '2025-01'));

        // The converter's embedded XSD lists fewer Document values than its REF sheet (docs/coretax.md).
        $this->details = fn (JournalTaxLine $line) => ['document' => 'CommercialInvoice'] + $docs[(string) (int) $line->dpp];
        $this->assertValidAgainst('bp21-djp-embedded.xsd', $this->export('bp21', '2025-01'));
    }

    public function test_bpmp_from_payroll_matches_the_djp_converter_rows_and_xsd(): void
    {
        Accounting::taxPosting()->payroll(['trx_date' => '2025-01-01', 'employees' => [
            ['name' => 'A', 'nik' => '3172024806201234', 'ptkp_status' => 'TK/0', 'gross' => 6300001],
            ['name' => 'B', 'nik' => '3172024806201234', 'ptkp_status' => 'K/2', 'gross' => 14000000, 'dtp' => true],
        ]]);
        $this->taxpayer = ['npwp' => '3172022407981234'];
        $this->details = fn (JournalTaxLine $line) => ['position' => 'IRT', 'ptkp_status' => (int) $line->dpp === 6300001 ? 'TK/0' : 'K/2'];

        $xml = $this->export('bpmp', '2025-01');
        $this->assertGolden('bpmp-djp-converter-v3-rows.xml', $xml); // TER rates 1% (A) and 5% (B) from the brackets
        $this->assertValidAgainst('bpmp-djp-embedded.xsd', $xml);
    }

    public function test_api_streams_xml_with_permission_and_command_writes_file(): void
    {
        $this->seedFakturSample();
        $response = $this->get('/api/accounting/tax/exports/coretax/efaktur?masa=2025-02');
        $response->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8')->assertHeader('X-Coretax-Records', '1');
        $this->assertGolden('efaktur-djp-sample-v1.4.xml', $response->streamedContent());

        $this->getJson('/api/accounting/tax/exports/coretax/efaktur?masa=2025-13')->assertStatus(422);
        $this->getJson('/api/accounting/tax/exports/coretax/bpnr?masa=2025-02')->assertNotFound();

        $file = sys_get_temp_dir().'/coretax-test-'.uniqid().'.xml';
        $this->artisan('accounting:coretax:export', ['form' => 'efaktur', '--masa' => '2025-02', '--output' => $file])->assertSuccessful();
        $this->assertGolden('efaktur-djp-sample-v1.4.xml', (string) file_get_contents($file));
        @unlink($file);
        $this->artisan('accounting:coretax:export', ['form' => 'efaktur', '--masa' => '2025-03'])->assertFailed();

        $this->grantAllAbilities = false;
        Gate::define('Accounting.TaxReports.Export', fn () => false);
        $this->getJson('/api/accounting/tax/exports/coretax/efaktur?masa=2025-02')->assertForbidden();
    }

    public function test_config_provider_never_lends_the_global_npwp_to_a_tenant_or_entity(): void
    {
        $provider = new ConfigTaxExportDataProvider;
        config(['accounting.exports.taxpayer' => ['name' => 'PT Induk', 'npwp' => '0012345678901234'],
            'accounting.exports.tenants' => ['t1' => ['name' => 'PT Satu', 'npwp' => '0111111111111111']]]);
        $this->assertSame('0012345678901234', $provider->taxpayer(null)['npwp']);

        // Multi-tenant: only the tenant's own entry, never the global one.
        config(['accounting.tenancy.mode' => 'column']);
        $resolver = app(TenantResolver::class);
        $this->assertSame('0111111111111111', $resolver->runAs('t1', fn () => $provider->taxpayer(null))['npwp']);
        $this->assertSame([], $resolver->runAs('t2', fn () => $provider->taxpayer(null)));
        config(['accounting.tenancy.mode' => 'connection']);

        // Entities configured: entity_id required, no fallback to the top-level NPWP.
        config(['accounting.exports.taxpayer.entities' => ['PT2' => ['name' => 'PT Dua', 'npwp' => '0222222222222222']]]);
        $this->assertSame([], $provider->taxpayer(null));
        $this->assertSame([], $provider->taxpayer('PT9'));
        $this->assertSame('0222222222222222', $provider->taxpayer('PT2')['npwp']);

        // Through the export: fail closed with the localized hint.
        $this->app->instance(TaxExportDataProvider::class, $provider);
        Accounting::journal()->journalByMapping(['service_code' => 'TAX_VENDOR_PAYMENT_WHT', 'trx_date' => '2026-03-15', 'entity_id' => 'PT2', 'reference_no' => 'INV-1', 'items' => [
            ['mapping_key' => 'tax_vendor_payment_payable_d', 'amount' => '1000000'],
            ['mapping_key' => 'tax_vendor_payment_cash_k', 'amount' => '980000'],
            ['mapping_key' => 'tax_vendor_payment_withholding_k', 'amount' => '20000', 'tax_lines' => [['tax_code' => 'PPH23_JASA_TEKNIK', 'direction' => 'output', 'dpp' => '1000000', 'amount' => '20000', 'counterparty_npwp' => '0987654321098000']]],
        ]]);
        try {
            app(CoretaxExportService::class)->export('bppu', '2026-03');
            $this->fail('expected 422');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Ikat TaxExportDataProvider sendiri', $e->errors()['taxpayer.npwp'][0]);
        }
        $this->assertStringContainsString('<TIN>0222222222222222</TIN>', app(CoretaxExportService::class)->export('bppu', '2026-03', ['entity_id' => 'PT2'])['xml']);
    }

    public function test_items_on_a_dpp_nilai_lain_line_need_their_own_other_tax_base(): void
    {
        // PPN_UMUM 2026: DPP 2.000.000, DPP nilai lain 1.833.333, PPN 12% = 220.000.
        Accounting::taxPosting()->salesWithPpn(['trx_date' => '2026-03-10', 'price' => 2000000, 'counterparty' => ['npwp' => '0987654321098000']]);
        $this->taxpayer = ['npwp' => '0012345678901234'];
        $item = fn (array $over) => $over + ['opt' => 'A', 'name' => 'Barang', 'unit' => 'UM.0018', 'price' => '1000000', 'qty' => '1', 'vat_rate' => '12'];
        $errors = function (array $items): string {
            $this->details = fn () => ['items' => $items];
            try {
                $this->export('efaktur', '2026-03');

                return '';
            } catch (ValidationException $e) {
                return implode("\n", collect($e->errors())->flatten()->all());
            }
        };

        $this->assertStringContainsString('DPP nilai lain wajib diisi', $errors([$item(['tax_base' => '1000000', 'vat' => '110000']), $item(['tax_base' => '1000000', 'vat' => '110000'])]));
        $this->assertStringContainsString('Jumlah OtherTaxBase', $errors([$item(['tax_base' => '1000000', 'other_tax_base' => '1000000', 'vat' => '120000']), $item(['tax_base' => '1000000', 'other_tax_base' => '800000', 'vat' => '96000'])]));
        $this->assertStringContainsString('tidak sesuai DPP nilai lain', $errors([$item(['tax_base' => '1000000', 'other_tax_base' => '916667', 'vat' => '120000']), $item(['tax_base' => '1000000', 'other_tax_base' => '916666', 'vat' => '100000'])]));
        $this->assertSame('', $errors([$item(['tax_base' => '1000000', 'other_tax_base' => '916667', 'vat' => '110000']), $item(['tax_base' => '1000000', 'other_tax_base' => '916666', 'vat' => '110000'])]));
    }

    public function test_tax_invoice_reference_needs_a_valid_faktur_number(): void
    {
        $this->withholding('2026-03-15', '1000000', '20000', ['tax_code' => 'PPH23_JASA_TEKNIK', 'counterparty_npwp' => '0987654321098000', 'reference_document_number' => 'INV-77']);
        $this->taxpayer = ['npwp' => '0012345678901234'];
        $this->details = fn () => ['document' => 'TaxInvoice'];

        try {
            $this->export('bppu', '2026-03');
            $this->fail('expected 422');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('nomor faktur pajak yang valid', implode("\n", collect($e->errors())->flatten()->all()));
        }
        $this->details = fn () => ['document' => 'TaxInvoice', 'document_number' => '04002600000000001'];
        $this->assertStringContainsString('<DocumentNumber>04002600000000001</DocumentNumber>', $this->export('bppu', '2026-03'));
    }
}
