<?php

namespace ESolution\LaravelAccounting\Support\Tax;

/**
 * Indonesian tax identity and document-number formats (compliance reference §4.2-§4.5). Normalisers strip
 * separators ("01.234.567.8-901.000" -> digits); validators return null when valid, else a translated message.
 */
final class TaxIdentity
{
    public const DOCUMENT_TYPES = ['faktur', 'nota_retur', 'bupot_bppu', 'bupot_bpmp', 'bupot_bp21', 'bupot_bpa1', 'bupot_bpnr', 'bupot_bpsp', 'billing', 'ssp'];

    public const ID_TYPES = ['TIN', 'National ID', 'Passport', 'Other ID'];

    /** Digits only; a legacy 15-digit NPWP gets the leading 0 (PMK 112/2022 jo. PMK 136/2023, §4.2). */
    public static function normalizeNpwp(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        $digits = preg_replace('/[\s.\-]/', '', $value);

        return strlen((string) $digits) === 15 && ctype_digit($digits) ? '0'.$digits : $digits;
    }

    public static function digits(?string $value): ?string
    {
        return $value === null || trim($value) === '' ? null : preg_replace('/[\s.\-]/', '', $value);
    }

    public static function npwpError(?string $normalized): ?string
    {
        return self::fixedDigits($normalized, 16, 'npwp');
    }

    public static function nikError(?string $normalized): ?string
    {
        return self::fixedDigits($normalized, 16, 'nik');
    }

    /** NITKU = NPWP16 + 6-digit place-of-business sequence ("000000" = head office). */
    public static function nitkuError(?string $normalized, ?string $npwp = null): ?string
    {
        if ($error = self::fixedDigits($normalized, 22, 'nitku')) {
            return $error;
        }

        return $normalized !== null && $npwp !== null && ! str_starts_with($normalized, $npwp)
            ? __('accounting::tax.validation.nitku_npwp_mismatch') : null;
    }

    /** Faktur: 17 digits = kode transaksi (2) + status (2) + NSFP (13); kode must match when given (PER-11/PJ/2025 Ps. 37). */
    public static function fakturError(?string $normalized, ?string $kodeTransaksi = null): ?string
    {
        if ($error = self::fixedDigits($normalized, 17, 'faktur')) {
            return $error;
        }
        if ($normalized === null) {
            return null;
        }
        $kode = substr($normalized, 0, 2);
        if ((int) $kode < 1 || (int) $kode > 10) {
            return __('accounting::tax.validation.faktur_kode');
        }

        return $kodeTransaksi !== null && $kode !== $kodeTransaksi
            ? __('accounting::tax.validation.faktur_kode_mismatch', ['kode' => $kodeTransaksi]) : null;
    }

    public static function masaError(?string $masa): ?string
    {
        return $masa === null || preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $masa) ? null : __('accounting::tax.validation.masa');
    }

    /** Months from masa $from to $to (both YYYY-MM). */
    public static function masaDiff(string $from, string $to): int
    {
        [$fy, $fm] = array_map('intval', explode('-', $from));
        [$ty, $tm] = array_map('intval', explode('-', $to));

        return ($ty - $fy) * 12 + ($tm - $fm);
    }

    /**
     * Document number per type: faktur 17 digits, kode billing 15 digits, NTPN (ssp) 16 alphanumerics, others
     * (nota retur, bupot numbers returned by Coretax) 1-40 letters/digits/"-"/"/"/".".
     */
    public static function documentNumberError(?string $type, ?string $number, ?string $kodeTransaksi = null): ?string
    {
        if ($number === null) {
            return null;
        }

        return match ($type) {
            'faktur' => self::fakturError(self::digits($number), $kodeTransaksi),
            'billing' => self::fixedDigits(self::digits($number), 15, 'billing'),
            'ssp' => preg_match('/^[A-Z0-9]{16}$/', $number) ? null : __('accounting::tax.validation.ntpn'),
            default => preg_match('#^[A-Za-z0-9][A-Za-z0-9./\-]{0,39}$#', $number) ? null : __('accounting::tax.validation.document_number'),
        };
    }

    private static function fixedDigits(?string $value, int $length, string $field): ?string
    {
        return $value === null || (strlen($value) === $length && ctype_digit($value))
            ? null : __('accounting::tax.validation.'.$field, ['digits' => $length]);
    }
}
