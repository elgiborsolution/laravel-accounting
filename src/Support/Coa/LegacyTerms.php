<?php

namespace ESolution\LaravelAccounting\Support\Coa;

/**
 * Legacy / non-SAK Indonesian account-name terms (brief decision 3, compliance reference §2.2) with the SAK term to
 * use instead. Used by accounting:coa:import to warn (and, on request, rename); never applied silently.
 */
final class LegacyTerms
{
    /** Pattern (case-insensitive, whole words) => SAK replacement. Longer phrases first. */
    public const TERMS = [
        'Harga Pokok Penjualan' => 'Beban Pokok Penjualan',
        'Harga Pokok Pendapatan' => 'Beban Pokok Pendapatan',
        'Harga Pokok' => 'Beban Pokok',
        'Laba Ditahan' => 'Saldo Laba',
        'Aktiva Tetap' => 'Aset Tetap',
        'Aktiva Lancar' => 'Aset Lancar',
        'Aktiva' => 'Aset',
        'Pasiva' => 'Liabilitas dan Ekuitas',
        'Kewajiban' => 'Liabilitas',
        'Hutang' => 'Utang',
        'Dibayar Dimuka' => 'Dibayar di Muka',
        'Diterima Dimuka' => 'Diterima di Muka',
    ];

    /** SAK name for $name, or null when it carries no legacy term. Keeps an all-caps name all caps. */
    public static function suggest(string $name): ?string
    {
        $result = $name;
        foreach (self::TERMS as $legacy => $sak) {
            $pattern = '/(?<![\pL])'.str_replace(' ', '\s+', preg_quote($legacy, '/')).'(?![\pL])/iu';
            $result = (string) preg_replace_callback($pattern, fn (array $m) => mb_strtoupper($m[0]) === $m[0] && mb_strtolower($m[0]) !== $m[0] ? mb_strtoupper($sak) : $sak, $result);
        }

        return $result === $name ? null : $result;
    }
}
