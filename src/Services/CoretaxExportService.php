<?php

namespace ESolution\LaravelAccounting\Services;

use ESolution\LaravelAccounting\Contracts\TaxExportDataProvider;
use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Models\JournalTaxLine;
use ESolution\LaravelAccounting\Support\Exports\CoretaxXml;
use ESolution\LaravelAccounting\Support\Money;
use ESolution\LaravelAccounting\Support\Tax\TaxIdentity;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Coretax import XML from posted journals' acc_journal_tax_lines (5.1 G5d, docs/coretax.md); resolve it from the
 * container (app(CoretaxExportService::class)). Forms: efaktur (Faktur Pajak Keluaran, TaxInvoiceBulk), bppu (Bupot Unifikasi, BpuBulk:
 * PPh 22/23/4(2)/15), bp21 (PPh 21 selain pegawai tetap, Bp21Bulk), bpmp (PPh 21 bulanan pegawai tetap,
 * MmPayrollBulk). PPh 26 (BPNR) and BPA1 are not exported (docs/coretax.md, "Deferred").
 *
 * Fail closed: every problem of every line is collected and thrown as one ValidationException (422) keyed
 * `lines.<tax line id>`; nothing is written when any line fails. Amounts are whole rupiah (a line with sen is an
 * error, never rounded here). Lines that already carry a document number (NSFP / bupot number issued by Coretax)
 * are skipped unless include_numbered, so a masa can be exported again without uploading the same document twice;
 * reversed (cancelled) lines and the reversal copies are never exported (cancel them in Coretax).
 * The NSFP is never generated: Coretax assigns it on upload (PER-11/PJ/2025 Ps. 37; compliance reference §4.3).
 */
class CoretaxExportService
{
    public const FORMS = ['efaktur', 'bppu', 'bp21', 'bpmp'];

    /** Faktur per e-Faktur import file (compliance reference §4.1, DDTC; secondary source). */
    public const MAX_FAKTUR_PER_FILE = 1000;

    /** Kode transaksi needing Keterangan Tambahan (TD.005xx) and Cap Fasilitas (TD.011xx) (DJP template REF). */
    public const FACILITY_KODE = ['07', '08'];

    public const BUYER_DOCUMENTS = ['TIN', 'National ID', 'Passport', 'Other ID'];

    /** Jenis Dok. Referensi: REF sheet of DJP's BPPU v.3 / BP21 v.4 converters (see docs/coretax.md on the XSD list). */
    public const DOCUMENTS = ['Announcement', 'CommercialInvoice', 'Contract', 'CurrentAccount', 'Decree', 'DeedOfEngagement',
        'DeedOfGeneral', 'Other', 'OtherFacilityDoc', 'PaymentProof', 'StatementLetter', 'TaxInvoice', 'TaxRegulationDoc', 'TradeConfirmation'];

    /** TaxCertificate enumerations of each converter's embedded XSD. */
    public const CERTIFICATES = [
        'bppu' => ['N/A', 'TaxExAr22', 'TaxExAr23', 'TaxExIntDep', 'TaxExIntPhtb', 'DTP', 'PP23', 'ETC'],
        'bp21' => ['N/A', 'TaxExAr21', 'DTP', 'ETC'],
        'bpmp' => ['N/A', 'DTP', 'ETC'],
    ];

    /** StatusTaxExemption: BP21 XSD has no HB/*; BPMP XSD has all twelve. */
    public const PTKP = [
        'bp21' => ['TK/0', 'TK/1', 'TK/2', 'TK/3', 'K/0', 'K/1', 'K/2', 'K/3'],
        'bpmp' => ['TK/0', 'TK/1', 'TK/2', 'TK/3', 'K/0', 'K/1', 'K/2', 'K/3', 'HB/0', 'HB/1', 'HB/2', 'HB/3'],
    ];

    public const BPPU_TAX_TYPES = ['pph22', 'pph23', 'pph4_2', 'pph15'];

    /** @var array<string, list<string>> errors of the current export, keyed lines.<id> */
    private array $errors = [];

    public function __construct(protected TaxExportDataProvider $data, protected TaxService $tax) {}

    /**
     * @param  array{entity_id?: ?string, branch_id?: ?string, include_numbered?: bool, part?: ?int}  $options
     * @return array{xml: string, form: string, masa: string, filename: string, records: int, skipped: int, parts: int}
     */
    public function export(string $form, string $masa, array $options = []): array
    {
        if (! in_array($form, self::FORMS, true)) {
            throw ValidationException::withMessages(['form' => [Trans::get('exports.coretax.unknown_form', ['form' => $form, 'allowed' => implode(', ', self::FORMS)])]]);
        }
        if ($error = TaxIdentity::masaError($masa)) {
            throw ValidationException::withMessages(['masa' => [$error]]);
        }
        $this->errors = [];
        $taxpayer = $this->taxpayer($options['entity_id'] ?? null);

        $all = $this->lines($form, $masa, $options);
        $lines = ($options['include_numbered'] ?? false) ? $all : $all->filter(fn (JournalTaxLine $l) => $l->document_number === null);
        $skipped = $all->count() - $lines->count();

        $records = match ($form) {
            'efaktur' => $this->fakturRecords($lines, $taxpayer),
            default => $lines->map(fn (JournalTaxLine $l) => $this->bupotRecord($form, $l, $masa, $taxpayer))->all(),
        };
        $records = array_values(array_filter($records));
        if ($this->errors !== []) {
            throw ValidationException::withMessages($this->errors);
        }
        if ($records === []) {
            throw ValidationException::withMessages(['masa' => [Trans::get('exports.coretax.empty', ['form' => Trans::get('exports.coretax.forms.'.$form), 'masa' => $masa, 'skipped' => $skipped])]]);
        }

        $parts = intdiv(count($records) + self::MAX_FAKTUR_PER_FILE - 1, self::MAX_FAKTUR_PER_FILE);
        $part = $options['part'] ?? null;
        if ($form === 'efaktur' && $parts > 1 && $part === null) {
            throw ValidationException::withMessages(['part' => [Trans::get('exports.coretax.too_many', ['count' => count($records), 'max' => self::MAX_FAKTUR_PER_FILE, 'parts' => $parts])]]);
        }
        if ($part !== null) {
            if ($part < 1 || $part > max($parts, 1)) {
                throw ValidationException::withMessages(['part' => [Trans::get('exports.coretax.part', ['part' => $part, 'parts' => $parts])]]);
            }
            $records = array_slice($records, ($part - 1) * self::MAX_FAKTUR_PER_FILE, self::MAX_FAKTUR_PER_FILE);
        }

        return [
            'xml' => CoretaxXml::build($form, $taxpayer['npwp'], $records),
            'form' => $form,
            'masa' => $masa,
            'filename' => 'coretax-'.$form.'-'.$masa.($part !== null ? '-'.$part : '').'.xml',
            'records' => count($records),
            'skipped' => $skipped,
            'parts' => $parts,
        ];
    }

    /** Posted (or reversed-original) lines of the masa for $form, in a stable order. */
    protected function lines(string $form, string $masa, array $options): Collection
    {
        $query = JournalTaxLine::query()
            ->with(['journal', 'detail', 'taxCode'])
            ->where('masa', $masa)
            ->where('direction', 'output')
            ->whereNull('cancels_tax_line_id')
            // A cancelled line (its journal was reversed) is not a document to upload.
            ->whereNotIn('id', JournalTaxLine::query()->whereNotNull('cancels_tax_line_id')->select('cancels_tax_line_id'))
            ->whereHas('journal', function ($q) use ($options) {
                $q->whereIn('status', JournalStatus::ledgerValues());
                foreach (['entity_id', 'branch_id'] as $dimension) {
                    if (($options[$dimension] ?? null) !== null && $options[$dimension] !== '') {
                        $q->where($dimension, (string) $options[$dimension]);
                    }
                }
            });

        match ($form) {
            'efaktur' => $query->whereIn('tax_type', ['ppn', 'ppnbm'])->where('document_type', 'faktur'),
            'bppu' => $query->whereIn('tax_type', self::BPPU_TAX_TYPES)->where(fn ($q) => $q->whereNull('document_type')->orWhere('document_type', 'bupot_bppu')),
            'bp21' => $query->where('tax_type', 'pph21')->where('document_type', 'bupot_bp21'),
            default => $query->where('tax_type', 'pph21')->where('document_type', 'bupot_bpmp'), // bpmp
        };

        return $query->get()->sortBy(fn (JournalTaxLine $l) => [
            ($l->document_date ?? $l->journal->trx_date)->format('Y-m-d'), $l->journal->trx_date->format('Y-m-d'), $l->journal->journal_no,
            // Within one journal: content keys (ids are random UUIDs, insertion order is not stored).
            (string) ($l->counterparty_npwp ?? $l->counterparty_nik), (string) $l->coretax_object_code, $l->tax_type,
            str_pad(Money::of($l->dpp), 24, '0', STR_PAD_LEFT), $l->id,
        ])->values();
    }

    /** @return array{name: ?string, npwp: string, nitku: string} */
    protected function taxpayer(?string $entityId): array
    {
        $taxpayer = $this->data->taxpayer($entityId);
        $npwp = TaxIdentity::normalizeNpwp($taxpayer['npwp'] ?? null);
        $nitku = TaxIdentity::digits($taxpayer['nitku'] ?? null) ?? ($npwp !== null ? $npwp.'000000' : null);
        $errors = [];
        if ($npwp === null || TaxIdentity::npwpError($npwp)) {
            $errors['taxpayer.npwp'][] = Trans::get('exports.coretax.taxpayer.npwp');
        }
        if ($nitku === null || TaxIdentity::nitkuError($nitku, $npwp)) {
            $errors['taxpayer.nitku'][] = Trans::get('exports.coretax.taxpayer.nitku');
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return ['name' => $taxpayer['name'] ?? null, 'npwp' => (string) $npwp, 'nitku' => (string) $nitku];
    }

    // ------------------------------------------------------------------------------------------------ e-Faktur

    /** One faktur per journal: its PPN lines are the goods lines, PPnBM joins the PPN line of the same journal line. */
    protected function fakturRecords(Collection $lines, array $taxpayer): array
    {
        $records = [];
        foreach ($lines->groupBy('journal_entry_id') as $group) {
            $ppn = $group->where('tax_type', 'ppn')->values();
            if ($ppn->isEmpty()) {
                continue; // PPnBM without PPN on the journal: not a faktur on its own
            }
            $first = $ppn->first();
            $details = $this->data->lineDetails($first, 'efaktur');
            foreach ($ppn->slice(1) as $line) {
                if ($line->counterparty_npwp !== $first->counterparty_npwp || $line->counterparty_nik !== $first->counterparty_nik
                    || $line->kode_transaksi !== $first->kode_transaksi || $line->document_date?->format('Y-m-d') !== $first->document_date?->format('Y-m-d')) {
                    $this->fail($line, Trans::get('exports.coretax.fields.mixed'));
                }
            }
            $kode = (string) $first->kode_transaksi;
            $facility = in_array($kode, self::FACILITY_KODE, true);
            $idType = $first->counterparty_id_type ?? ($first->counterparty_npwp ? 'TIN' : ($first->counterparty_nik ? 'National ID' : null));
            $isTin = $idType === 'TIN';

            $record = [
                'TaxInvoiceDate' => ($first->document_date ?? $first->journal->trx_date)->format('Y-m-d'),
                'TaxInvoiceOpt' => 'Normal',
                'TrxCode' => $this->enum($first, 'TrxCode', $kode, ['01', '02', '03', '04', '05', '06', '07', '08', '09', '10']),
                'AddInfo' => $this->pattern($first, 'AddInfo', $details['add_info'] ?? null, '/^TD\.005\d{2}$/', $facility),
                'CustomDoc' => $this->text($first, 'CustomDoc', $details['custom_doc'] ?? null),
                'CustomDocMonthYear' => $this->pattern($first, 'CustomDocMonthYear', $details['custom_doc_month_year'] ?? null, '/^(0[1-9]|1[0-2])\d{4}$/'),
                'RefDesc' => $this->text($first, 'RefDesc', $details['ref_desc'] ?? $first->journal->reference_no),
                'FacilityStamp' => $this->pattern($first, 'FacilityStamp', $details['facility_stamp'] ?? ($facility ? $first->facility_code : null), '/^TD\.011\d{2}$/', $facility),
                'SellerIDTKU' => $taxpayer['nitku'],
                'BuyerTin' => $isTin ? $this->digits($first, 'BuyerTin', $first->counterparty_npwp, 16) : '0000000000000000',
                'BuyerDocument' => $this->enum($first, 'BuyerDocument', $idType, self::BUYER_DOCUMENTS),
                'BuyerCountry' => $this->pattern($first, 'BuyerCountry', $first->counterparty_country ?? 'IDN', '/^[A-Z]{3}$/', true),
                // Non-TIN buyers: BuyerTin zeros + document number required (DJP Faktur template v1.6.1, compliance §4.2).
                'BuyerDocumentNumber' => $isTin ? null : $this->text($first, 'BuyerDocumentNumber', $details['buyer_document_number'] ?? ($idType === 'National ID' ? $first->counterparty_nik : null), true),
                'BuyerName' => $this->text($first, 'BuyerName', $details['buyer_name'] ?? $first->counterparty_name, ! $isTin && $idType !== 'Passport'),
                'BuyerAdress' => $this->text($first, 'BuyerAdress', $details['buyer_address'] ?? null, ! $isTin),
                'BuyerEmail' => $this->text($first, 'BuyerEmail', $details['buyer_email'] ?? null),
                'BuyerIDTKU' => $isTin ? $this->digits($first, 'BuyerIDTKU', $first->counterparty_nitku ?? ($first->counterparty_npwp ? $first->counterparty_npwp.'000000' : null), 22) : '000000',
                'goods' => [],
            ];

            $ppnbm = $group->where('tax_type', 'ppnbm');
            foreach ($ppn as $line) {
                $stlg = $ppnbm->where('journal_entry_detail_id', $line->journal_entry_detail_id);
                if ($stlg->count() > 1) {
                    $this->fail($line, Trans::get('exports.coretax.fields.ppnbm'));
                }
                $lineDetails = $line === $first ? $details : $this->data->lineDetails($line, 'efaktur');
                array_push($record['goods'], ...$this->goods($line, $lineDetails, $stlg->first()));
            }
            $records[] = $record;
        }

        return $records;
    }

    /**
     * GoodService rows of one PPN line: the provider's `items` (each {opt, code?, name, unit, price, qty, discount?,
     * tax_base, other_tax_base?, vat_rate?, vat, stlg_rate?, stlg?}; totals must equal the line), else one row built
     * from the line (Price = DPP, Qty = 1) with `opt` / `unit` / `code` / `name` from the provider.
     */
    protected function goods(JournalTaxLine $line, array $details, ?JournalTaxLine $ppnbm): array
    {
        $rate = $this->rate($line->rate);
        $items = $details['items'] ?? [[
            'price' => $line->dpp, 'qty' => '1', 'discount' => '0', 'tax_base' => $line->dpp, 'vat' => $line->amount,
            'stlg' => $ppnbm->amount ?? '0', 'stlg_rate' => $ppnbm->rate ?? '0',
        ]];
        $rows = [];
        $totals = ['tax_base' => '0.00', 'other_tax_base' => '0.00', 'vat' => '0.00', 'stlg' => '0.00'];
        $provided = isset($details['items']);
        // DPP Nilai Lain (e.g. 11/12): every provider item must carry its own OtherTaxBase, never the DPP.
        $nilaiLain = $line->dpp_nilai_lain !== null;
        foreach ((array) $items as $item) {
            $item = (array) $item + $details;
            $row = [
                'Opt' => $this->enum($line, 'Opt', $item['opt'] ?? null, ['A', 'B']),
                'Code' => $this->pattern($line, 'Code', (string) ($item['code'] ?? '000000'), '/^\d{6}$/', true),
                'Name' => $this->text($line, 'Name', $item['name'] ?? $line->detail->description ?? $line->journal->description, true),
                'Unit' => $this->pattern($line, 'Unit', $item['unit'] ?? null, '/^UM\.\d{4}$/', true),
                'Price' => $this->decimal($line, 'Price', $item['price'] ?? null),
                'Qty' => $this->decimal($line, 'Qty', $item['qty'] ?? null),
                'TotalDiscount' => $this->whole($line, 'TotalDiscount', $item['discount'] ?? '0'),
                'TaxBase' => $this->whole($line, 'TaxBase', $item['tax_base'] ?? null),
                'OtherTaxBase' => $this->whole($line, 'OtherTaxBase', ! $provided ? ($line->dpp_nilai_lain ?? $line->dpp)
                    : ($item['other_tax_base'] ?? ($nilaiLain ? null : ($item['tax_base'] ?? null)))),
                'VATRate' => $this->rate($item['vat_rate'] ?? null) ?? $rate ?? $this->missing($line, 'VATRate'),
                'VAT' => $this->whole($line, 'VAT', $item['vat'] ?? null),
                'STLGRate' => $this->rate($item['stlg_rate'] ?? '0'),
                'STLG' => $this->whole($line, 'STLG', $item['stlg'] ?? '0'),
            ];
            // Each provider item's VAT must follow from its own base: OtherTaxBase x VATRate, within 1 rupiah (rounding).
            if ($provided && is_numeric($row['OtherTaxBase']) && is_numeric($row['VAT']) && $row['VATRate'] !== null) {
                $expected = bcdiv(bcmul($row['OtherTaxBase'], $row['VATRate'], 4), '100', 4);
                $diff = bcsub($row['VAT'], $expected, 4);
                if (bccomp(ltrim($diff, '-'), '1', 4) > 0) {
                    $this->fail($line, Trans::get('exports.coretax.fields.item_vat', ['vat' => $row['VAT'], 'base' => $row['OtherTaxBase'], 'rate' => $row['VATRate']]));
                }
            }
            foreach (['tax_base' => 'TaxBase', 'other_tax_base' => 'OtherTaxBase', 'vat' => 'VAT', 'stlg' => 'STLG'] as $key => $field) {
                $totals[$key] = Money::add($totals[$key], is_numeric($row[$field]) ? $row[$field] : '0');
            }
            $rows[] = $row;
        }
        if ($provided) {
            $checks = ['tax_base' => [$line->dpp, 'TaxBase'], 'vat' => [$line->amount, 'VAT'], 'stlg' => [$ppnbm->amount ?? '0', 'STLG']]
                + ($nilaiLain ? ['other_tax_base' => [$line->dpp_nilai_lain, 'OtherTaxBase']] : []);
            foreach ($checks as $key => [$expected, $field]) {
                if (Money::cmp($totals[$key], Money::of($expected)) !== 0) {
                    $this->fail($line, Trans::get('exports.coretax.fields.items_total', ['field' => $field, 'items' => $totals[$key], 'line' => Money::of($expected)]));
                }
            }
        }

        return $rows;
    }

    // ------------------------------------------------------------------------------------------------ e-Bupot

    protected function bupotRecord(string $form, JournalTaxLine $line, string $masa, array $taxpayer): array
    {
        $details = $this->data->lineDetails($line, $form);
        [$year, $month] = explode('-', $masa);
        $tin = $line->counterparty_npwp ?? $line->counterparty_nik;
        $withholding = $this->date($line, 'WithholdingDate', $details['withholding_date'] ?? ($line->document_date ?? $line->journal->trx_date));
        if ($withholding !== null && $withholding < $masa.'-01') {
            $this->fail($line, Trans::get('exports.coretax.fields.withholding_date', ['date' => $withholding, 'masa' => $masa]));
        }
        $common = [
            'TaxPeriodMonth' => (string) (int) $month,
            'TaxPeriodYear' => $year,
            'TaxCertificate' => $this->enum($line, 'TaxCertificate', $details['tax_certificate'] ?? $line->facility_code ?? 'N/A', self::CERTIFICATES[$form]),
            'TaxObjectCode' => $this->pattern($line, 'TaxObjectCode', $line->coretax_object_code, '/^\d{2}-\d{3}-\d{2}$/', true),
            'IDPlaceOfBusinessActivity' => $taxpayer['nitku'],
            'WithholdingDate' => $withholding,
        ];

        if ($form === 'bpmp') {
            $opt = $this->enum($line, 'CounterpartOpt', $details['counterpart_opt'] ?? (in_array($line->counterparty_country, [null, 'IDN'], true) ? 'Resident' : 'Foreign'), ['Resident', 'Foreign']);

            return $common + [
                'CounterpartOpt' => $opt,
                'CounterpartPassport' => $this->text($line, 'CounterpartPassport', $details['passport'] ?? null, $opt === 'Foreign'),
                'CounterpartTin' => $opt === 'Resident' || ($line->counterparty_nik ?? $line->counterparty_npwp) !== null
                    ? $this->digits($line, 'CounterpartTin', $line->counterparty_nik ?? $line->counterparty_npwp, 16) : null,
                'StatusTaxExemption' => $this->enum($line, 'StatusTaxExemption', $details['ptkp_status'] ?? null, self::PTKP['bpmp']),
                'Position' => $this->text($line, 'Position', $details['position'] ?? null, true),
                'Gross' => $this->whole($line, 'Gross', $details['gross'] ?? $line->dpp, true),
                'Rate' => $this->rate($details['rate'] ?? null) ?? $this->pph21Rate($line),
            ];
        }

        $document = [
            'CounterpartTin' => $this->digits($line, 'CounterpartTin', $tin, 16),
            'IDPlaceOfBusinessActivityOfIncomeRecipient' => $this->digits($line, 'IDPlaceOfBusinessActivityOfIncomeRecipient', $line->counterparty_nitku ?? ($tin !== null ? $tin.'000000' : null), 22),
            'Document' => $this->enum($line, 'Document', $details['document'] ?? null, self::DOCUMENTS),
            'DocumentNumber' => $this->text($line, 'DocumentNumber', $details['document_number'] ?? $line->reference_document_number ?? $line->journal->reference_no, true),
            'DocumentDate' => $this->date($line, 'DocumentDate', $details['document_date'] ?? $line->journal->trx_date),
        ];

        // DJP converter note (BPPU v.3 / BP21 v.4 DATA sheet): Document = TaxInvoice needs a valid faktur number and its
        // date. Valid = 17 digits (Coretax: kode + status + NSFP) or 16 digits (pre-2025 e-Faktur, as in DJP's own sample).
        if ($document['Document'] === 'TaxInvoice' && $document['DocumentNumber'] !== null) {
            $number = (string) TaxIdentity::digits($document['DocumentNumber']);
            if (! (strlen($number) === 16 && ctype_digit($number)) && TaxIdentity::fakturError($number) !== null) {
                $this->fail($line, Trans::get('exports.coretax.fields.tax_invoice_number', ['value' => $document['DocumentNumber']]));
            }
        }

        if ($form === 'bppu') {
            $gov = $this->enum($line, 'GovTreasurerOpt', $details['gov_treasurer_opt'] ?? 'N/A', ['N/A', 'Imprest', 'Direct']);

            return $common + $document + [
                'TaxBase' => $this->whole($line, 'TaxBase', $line->dpp, true),
                'Rate' => $this->rate($details['rate'] ?? null) ?? $this->rate($line->rate) ?? $this->missing($line, 'Rate'),
                'GovTreasurerOpt' => $gov,
                'SP2DNumber' => $this->text($line, 'SP2DNumber', $details['sp2d_number'] ?? null, $gov === 'Direct'),
            ];
        }

        // bp21: the ledger keeps the withholding base (gross x deemed %) as DPP and the rate on that base.
        $deemed = (string) ($details['deemed'] ?? $line->taxCode->base_percent ?? '100');

        return $common + $document + [
            'StatusTaxExemption' => $this->enum($line, 'StatusTaxExemption', $details['ptkp_status'] ?? null, self::PTKP['bp21']),
            'Gross' => $this->whole($line, 'Gross', $details['gross'] ?? bcdiv(bcmul(Money::of($line->dpp), '100', 4), $deemed, 2), true),
            'Deemed' => $this->rate($deemed),
            'Rate' => $this->rate($details['rate'] ?? null) ?? $this->pph21Rate($line),
        ];
    }

    /** PPh 21 rate: the line's, else the TER bracket of the line's tax code for the DPP (payroll lines store none). */
    protected function pph21Rate(JournalTaxLine $line): ?string
    {
        $rate = $line->rate ?? (($brackets = $line->taxCode?->params['brackets'] ?? null) && in_array($line->taxCode->scheme, ['ter_bulanan', 'ter_harian'], true)
            ? $this->tax->bracketRate(Money::of($line->dpp), $brackets) : null);

        return $this->rate($rate) ?? $this->missing($line, 'Rate');
    }

    // ------------------------------------------------------------------------------------------------ fields

    protected function fail(JournalTaxLine $line, string $message): void
    {
        $this->errors['lines.'.$line->id][] = Trans::get('exports.coretax.line', ['journal' => $line->journal->journal_no, 'code' => $line->tax_code, 'message' => $message]);
    }

    protected function label(string $field): string
    {
        $key = 'exports.coretax.labels.'.$field;

        return ($label = Trans::get($key)) !== $key ? $label : $field;
    }

    protected function missing(JournalTaxLine $line, string $field): null
    {
        $this->fail($line, Trans::get('exports.coretax.fields.required', ['field' => $this->label($field)]));

        return null;
    }

    protected function text(JournalTaxLine $line, string $field, mixed $value, bool $required = false): ?string
    {
        $value = $value === null ? '' : trim((string) $value);
        if ($value === '') {
            return $required ? $this->missing($line, $field) : null;
        }
        // XML 1.0 cannot carry C0 controls; invalid UTF-8 would corrupt the file.
        if (! mb_check_encoding($value, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $value)) {
            $this->fail($line, Trans::get('exports.coretax.fields.text', ['field' => $this->label($field)]));

            return null;
        }

        return $value;
    }

    protected function pattern(JournalTaxLine $line, string $field, mixed $value, string $pattern, bool $required = false): ?string
    {
        $value = $this->text($line, $field, $value, $required);
        if ($value !== null && ! preg_match($pattern, $value)) {
            $this->fail($line, Trans::get('exports.coretax.fields.format', ['field' => $this->label($field), 'value' => $value]));

            return null;
        }

        return $value;
    }

    protected function digits(JournalTaxLine $line, string $field, ?string $value, int $length): ?string
    {
        return $this->pattern($line, $field, $value, '/^\d{'.$length.'}$/', true);
    }

    protected function enum(JournalTaxLine $line, string $field, mixed $value, array $allowed): ?string
    {
        $value = $this->text($line, $field, $value, true);
        if ($value !== null && ! in_array($value, $allowed, true)) {
            $this->fail($line, Trans::get('exports.coretax.fields.enum', ['field' => $this->label($field), 'value' => $value, 'allowed' => implode(', ', $allowed)]));

            return null;
        }

        return $value;
    }

    protected function date(JournalTaxLine $line, string $field, mixed $value): ?string
    {
        try {
            return $value === null || $value === '' ? $this->missing($line, $field) : Carbon::parse($value)->format('Y-m-d');
        } catch (\Throwable) {
            $this->fail($line, Trans::get('exports.coretax.fields.format', ['field' => $this->label($field), 'value' => (string) $value]));

            return null;
        }
    }

    /** Whole rupiah as digits ("2900000"); sen or a negative amount is an error ($positive: > 0, XSD minExclusive 0). */
    protected function whole(JournalTaxLine $line, string $field, mixed $value, bool $positive = false): ?string
    {
        if ($value === null || $value === '') {
            return $this->missing($line, $field);
        }
        $amount = preg_match('/^-?\d+(\.\d+)?$/', (string) $value) ? Money::of($value) : null;
        if ($amount === null || ! str_ends_with($amount, '.00') || Money::cmp($amount, '0') < 0) {
            $this->fail($line, Trans::get('exports.coretax.fields.whole', ['field' => $this->label($field), 'value' => (string) $value]));

            return null;
        }
        if ($positive && Money::isZero($amount)) {
            $this->fail($line, Trans::get('exports.coretax.fields.positive', ['field' => $this->label($field)]));

            return null;
        }

        return substr($amount, 0, -3);
    }

    /** Non-negative decimal without trailing zeros (price, quantity). */
    protected function decimal(JournalTaxLine $line, string $field, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return $this->missing($line, $field);
        }
        if (! preg_match('/^\d+(\.\d{1,4})?$/', (string) $value)) {
            $this->fail($line, Trans::get('exports.coretax.fields.format', ['field' => $this->label($field), 'value' => (string) $value]));

            return null;
        }

        return $this->trim(bcadd((string) $value, '0', 4));
    }

    /** Percent without trailing zeros ("12.0000" -> "12", "0.5000" -> "0.5"); null stays null. */
    protected function rate(mixed $value): ?string
    {
        return $value === null || ! preg_match('/^\d+(\.\d+)?$/', (string) $value) ? null : $this->trim(bcadd((string) $value, '0', 4));
    }

    protected function trim(string $number): string
    {
        return str_contains($number, '.') ? rtrim(rtrim($number, '0'), '.') : $number;
    }
}
