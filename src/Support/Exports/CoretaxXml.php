<?php

namespace ESolution\LaravelAccounting\Support\Exports;

use InvalidArgumentException;
use XMLWriter;

/**
 * Coretax import XML (5.1 G5d): element names, order, root attributes and empty-element style per DJP's published
 * templates (docs/coretax.md cites the files and retrieval date). Every element of a record is always written, in
 * schema order; an empty optional value is `<Tag/>` (e-Faktur, as in DJP's sample) or `<Tag xsi:nil="true"/>`
 * (e-Bupot, nillable elements of the converters' embedded XSD). Values arrive formatted (CoretaxExportService);
 * this class only writes them, so the same rows always give byte-identical XML.
 */
final class CoretaxXml
{
    public const XSI = 'http://www.w3.org/2001/XMLSchema-instance';

    /**
     * root, list and record element names, root attributes (after xmlns:xsi), empty style, record fields in order.
     * e-Faktur records nest ListOfGoodService/GoodService (GOOD_SERVICE).
     */
    public const FORMS = [
        // Sample Faktur PK Template v.1.4.xml (DJP, zip "sample-faktur-pk-template-v-1-4-xml").
        'efaktur' => [
            'root' => 'TaxInvoiceBulk', 'list' => 'ListOfTaxInvoice', 'record' => 'TaxInvoice',
            'attributes' => ['xsi:noNamespaceSchemaLocation' => 'TaxInvoice.xsd'], 'empty' => 'empty',
            'fields' => ['TaxInvoiceDate', 'TaxInvoiceOpt', 'TrxCode', 'AddInfo', 'CustomDoc', 'CustomDocMonthYear', 'RefDesc',
                'FacilityStamp', 'SellerIDTKU', 'BuyerTin', 'BuyerDocument', 'BuyerCountry', 'BuyerDocumentNumber', 'BuyerName',
                'BuyerAdress', 'BuyerEmail', 'BuyerIDTKU'],
        ],
        // BPPU Excel to XML v.3 (embedded XSD "BPU", BpuType) + DJP's official BPPU sample.
        'bppu' => [
            'root' => 'BpuBulk', 'list' => 'ListOfBpu', 'record' => 'Bpu', 'attributes' => [], 'empty' => 'nil',
            'fields' => ['TaxPeriodMonth', 'TaxPeriodYear', 'CounterpartTin', 'IDPlaceOfBusinessActivityOfIncomeRecipient',
                'TaxCertificate', 'TaxObjectCode', 'TaxBase', 'Rate', 'Document', 'DocumentNumber', 'DocumentDate',
                'IDPlaceOfBusinessActivity', 'GovTreasurerOpt', 'SP2DNumber', 'WithholdingDate'],
        ],
        // BP21 Excel to XML v.4 (embedded XSD "BP21", Bp21Type).
        'bp21' => [
            'root' => 'Bp21Bulk', 'list' => 'ListOfBp21', 'record' => 'Bp21', 'attributes' => [], 'empty' => 'nil',
            'fields' => ['TaxPeriodMonth', 'TaxPeriodYear', 'CounterpartTin', 'IDPlaceOfBusinessActivityOfIncomeRecipient',
                'StatusTaxExemption', 'TaxCertificate', 'TaxObjectCode', 'Gross', 'Deemed', 'Rate', 'Document', 'DocumentNumber',
                'DocumentDate', 'IDPlaceOfBusinessActivity', 'WithholdingDate'],
        ],
        // BPMP Excel to XML v.3 (embedded XSD, MmPayrollType).
        'bpmp' => [
            'root' => 'MmPayrollBulk', 'list' => 'ListOfMmPayroll', 'record' => 'MmPayroll', 'attributes' => [], 'empty' => 'nil',
            'fields' => ['TaxPeriodMonth', 'TaxPeriodYear', 'CounterpartOpt', 'CounterpartPassport', 'CounterpartTin',
                'StatusTaxExemption', 'Position', 'TaxCertificate', 'TaxObjectCode', 'Gross', 'Rate', 'IDPlaceOfBusinessActivity',
                'WithholdingDate'],
        ],
    ];

    public const GOOD_SERVICE = ['Opt', 'Code', 'Name', 'Unit', 'Price', 'Qty', 'TotalDiscount', 'TaxBase', 'OtherTaxBase',
        'VATRate', 'VAT', 'STLGRate', 'STLG'];

    /**
     * @param  list<array<string, string|null|list<array<string, string|null>>>>  $records  field => formatted value
     *                                                                                      (efaktur: + `goods` list)
     */
    public static function build(string $form, string $tin, array $records): string
    {
        $spec = self::FORMS[$form] ?? throw new InvalidArgumentException("Unknown Coretax form [{$form}].");
        $w = new XMLWriter;
        $w->openMemory();
        $w->setIndent(true);
        $w->setIndentString("\t");
        $w->startDocument('1.0', 'UTF-8');
        $w->startElement($spec['root']);
        $w->writeAttribute('xmlns:xsi', self::XSI);
        foreach ($spec['attributes'] as $name => $value) {
            $w->writeAttribute($name, $value);
        }
        $w->writeElement('TIN', $tin);
        $w->startElement($spec['list']);
        foreach ($records as $record) {
            $w->startElement($spec['record']);
            self::fields($w, $spec['fields'], $record, $spec['empty']);
            if ($form === 'efaktur') {
                $w->startElement('ListOfGoodService');
                foreach ($record['goods'] as $good) {
                    $w->startElement('GoodService');
                    self::fields($w, self::GOOD_SERVICE, $good, $spec['empty']);
                    $w->endElement();
                }
                $w->endElement();
            }
            $w->endElement();
        }
        $w->endElement();
        $w->endElement();
        $w->endDocument();

        return $w->outputMemory();
    }

    /** @param  list<string>  $fields */
    private static function fields(XMLWriter $w, array $fields, array $values, string $empty): void
    {
        foreach ($fields as $field) {
            $value = $values[$field] ?? null;
            if ($value === null || $value === '') {
                $w->startElement($field);
                if ($empty === 'nil') {
                    $w->writeAttribute('xsi:nil', 'true');
                }
                $w->endElement();

                continue;
            }
            $w->writeElement($field, (string) $value); // XMLWriter escapes &, <, > and quotes
        }
    }
}
