<?php

namespace ESolution\LaravelAccounting\Support\Tax;

use ESolution\LaravelAccounting\Models\JournalTaxLine;
use ESolution\LaravelAccounting\Models\TaxCode;
use ESolution\LaravelAccounting\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Validates and normalises one `tax_lines[]` payload of a journalByMapping item into acc_journal_tax_lines
 * attributes. Errors are a ValidationException keyed "<path>.<field>" with lang/{id,en}/tax.php messages.
 */
final class TaxLineData
{
    /** Maximum masa between the faktur masa and the masa it is credited in (UU PPN Ps. 9(9) jo. UU HPP). */
    public const CREDIT_WINDOW = 3;

    /** Kode transaksi reported on a faktur without any PPN being paid (tidak dipungut / DTP, dibebaskan). */
    public const NOT_COLLECTED_KODE = ['07', '08'];

    public static function normalize(array $line, Carbon $trxDate, string $path = 'tax_lines.0'): array
    {
        $validator = Validator::make($line, [
            'tax_code' => 'required|string|max:40',
            'direction' => ['required', Rule::in(JournalTaxLine::DIRECTIONS)],
            'dpp' => 'required|numeric|min:0',
            'dpp_nilai_lain' => 'nullable|numeric|min:0',
            'rate' => 'nullable|numeric|min:0|max:100',
            'amount' => 'required|numeric',
            'ppn_creditable' => 'nullable|boolean',
            'counterparty_name' => 'nullable|string|max:255',
            'counterparty_id_type' => ['nullable', Rule::in(TaxIdentity::ID_TYPES)],
            'counterparty_npwp' => 'nullable|string|max:25',
            'counterparty_nik' => 'nullable|string|max:25',
            'counterparty_nitku' => 'nullable|string|max:30',
            'counterparty_country' => 'nullable|string|size:3|regex:/^[A-Z]{3}$/',
            'document_type' => ['nullable', Rule::in(TaxIdentity::DOCUMENT_TYPES)],
            'document_number' => 'nullable|string|max:40',
            'document_date' => 'nullable|date',
            'reference_document_number' => 'nullable|string|max:40',
            'masa' => 'nullable|string',
            'credit_masa' => 'nullable|string',
            'facility_code' => 'nullable|string|max:20|regex:/^[A-Za-z0-9.\-]+$/',
            'kode_transaksi' => 'nullable|string|in:01,02,03,04,05,06,07,08,09,10',
            'coretax_object_code' => 'nullable|string|regex:/^\d{2}-\d{3}-\d{2}$/',
        ]);
        if ($validator->fails()) {
            throw ValidationException::withMessages(collect($validator->errors()->messages())->mapWithKeys(fn ($m, $field) => ["{$path}.{$field}" => $m])->all());
        }
        $data = $validator->validated();

        $code = TaxCode::effective($data['tax_code'], $trxDate);
        $errors = [];

        $npwp = TaxIdentity::normalizeNpwp($data['counterparty_npwp'] ?? null);
        $nik = TaxIdentity::digits($data['counterparty_nik'] ?? null);
        $nitku = TaxIdentity::digits($data['counterparty_nitku'] ?? null);
        $kode = $data['kode_transaksi'] ?? ($code->tax_type === 'ppn' ? self::defaultKode($code) : null);
        $docType = $data['document_type'] ?? $code->document_type;
        $docNumber = isset($data['document_number']) ? trim($data['document_number']) : null;
        $reference = isset($data['reference_document_number']) ? TaxIdentity::digits($data['reference_document_number']) : null;
        $trxMasa = $trxDate->format('Y-m');
        $masa = $data['masa'] ?? $trxMasa;
        $isPpnInput = $code->tax_type === 'ppn' && $data['direction'] === 'input';
        $creditable = array_key_exists('ppn_creditable', $data) && $data['ppn_creditable'] !== null
            ? (bool) $data['ppn_creditable'] : ($code->tax_type === 'ppn' ? $code->ppn_creditable : null);
        // Kode 07/08 purchases carry no PPN paid by us: nothing to credit ("creditable" there is the seller's side).
        $creditsPpn = $isPpnInput && $creditable && ! in_array($kode, self::NOT_COLLECTED_KODE, true);
        $creditMasa = $data['credit_masa'] ?? ($creditsPpn ? $masa : null);

        if (Money::cmp(Money::of($data['amount']), '0') < 0 && $code->tax_type !== 'pph21') {
            $errors["{$path}.amount"][] = __('accounting::tax.validation.amount_negative');
        }

        $checks = [
            'counterparty_npwp' => TaxIdentity::npwpError($npwp),
            'counterparty_nik' => TaxIdentity::nikError($nik),
            'counterparty_nitku' => TaxIdentity::nitkuError($nitku, $npwp),
            'document_number' => TaxIdentity::documentNumberError($docType, $docNumber, $docType === 'faktur' ? $kode : null),
            'reference_document_number' => $docType === 'nota_retur' ? TaxIdentity::fakturError($reference) : null,
            'masa' => TaxIdentity::masaError($masa),
            'credit_masa' => TaxIdentity::masaError($creditMasa),
            // Codes seeded without an object code (e.g. PPH23_JASA_LAIN) need the caller's: the bupot cannot be filed without it.
            // Payments evidenced by SSP/billing (e.g. import PPh 22 collected by customs) have no bupot and no object code.
            'coretax_object_code' => ! in_array($code->tax_type, ['ppn', 'ppnbm', 'pph25', 'pph_badan'], true) && ! in_array($docType, ['ssp', 'billing'], true) && $code->coretax_object_code === null
                && empty($data['coretax_object_code']) ? __('accounting::tax.validation.object_code_required', ['code' => $code->code]) : null,
        ];
        foreach ($checks as $field => $message) {
            if ($message !== null) {
                $errors["{$path}.{$field}"][] = $message;
            }
        }

        if (! isset($errors["{$path}.masa"])) {
            // Output: never into a masa before the transaction's (already filed); input: within the credit window.
            $shift = TaxIdentity::masaDiff($trxMasa, $masa);
            if ($data['direction'] === 'output' && $shift < 0) {
                $errors["{$path}.masa"][] = __('accounting::tax.validation.masa_before_trx', ['masa' => $trxMasa]);
            } elseif ($data['direction'] === 'input' && abs($shift) > self::CREDIT_WINDOW) {
                $errors["{$path}.masa"][] = __('accounting::tax.validation.masa_window', ['masa' => $trxMasa, 'window' => self::CREDIT_WINDOW]);
            }
        }

        if ($creditMasa !== null && ! isset($errors["{$path}.credit_masa"]) && ! isset($errors["{$path}.masa"])) {
            if (! $creditsPpn) {
                $errors["{$path}.credit_masa"][] = __('accounting::tax.validation.credit_masa_not_applicable');
            } elseif ($message = self::creditWindowError(isset($data['document_date']) ? Carbon::parse($data['document_date'])->format('Y-m') : $masa, $creditMasa)) {
                $errors["{$path}.credit_masa"][] = $message;
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'tax_code_id' => $code->id,
            'tax_code' => $code->code,
            'tax_type' => $code->tax_type,
            'direction' => $data['direction'],
            'dpp' => Money::of($data['dpp']),
            'dpp_nilai_lain' => isset($data['dpp_nilai_lain']) ? Money::of($data['dpp_nilai_lain']) : null,
            'rate' => $data['rate'] ?? $code->rate,
            'amount' => Money::of($data['amount']),
            'ppn_creditable' => $creditable,
            'counterparty_name' => $data['counterparty_name'] ?? null,
            'counterparty_id_type' => $data['counterparty_id_type'] ?? ($npwp ? 'TIN' : null),
            'counterparty_npwp' => $npwp,
            'counterparty_nik' => $nik,
            'counterparty_nitku' => $nitku,
            'counterparty_country' => $data['counterparty_country'] ?? null,
            'document_type' => $docType,
            'document_number' => $docType === 'faktur' ? TaxIdentity::digits($docNumber) : $docNumber,
            'document_date' => $data['document_date'] ?? null,
            'reference_document_number' => $reference,
            'masa' => $masa,
            'credit_masa' => $creditMasa,
            'facility_code' => $data['facility_code'] ?? null,
            'kode_transaksi' => $kode,
            'coretax_object_code' => $data['coretax_object_code'] ?? $code->coretax_object_code,
        ];
    }

    /** Credit masa must be the faktur masa (document date, else the line masa) up to CREDIT_WINDOW masa later. */
    public static function creditWindowError(string $fakturMasa, string $creditMasa): ?string
    {
        $diff = TaxIdentity::masaDiff($fakturMasa, $creditMasa);

        return $diff < 0 || $diff > self::CREDIT_WINDOW
            ? __('accounting::tax.validation.credit_window', ['masa' => $fakturMasa, 'window' => self::CREDIT_WINDOW]) : null;
    }

    /** Kode transaksi of a PPN code; PPN_UMUM's 01-vs-04 choice is configurable (compliance §4.3, §9 item 6). */
    public static function defaultKode(TaxCode $code): ?string
    {
        if ($code->code === 'PPN_UMUM' && $code->dpp_denominator && ($configured = config('accounting.tax.ppn_umum_kode_transaksi'))) {
            return (string) $configured;
        }

        return $code->kode_transaksi;
    }
}
