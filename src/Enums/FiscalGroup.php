<?php

namespace ESolution\LaravelAccounting\Enums;

use ESolution\LaravelAccounting\Support\Trans;

/**
 * Fiscal depreciation / amortisation group (UU PPh Ps. 11 and 11A as amended by UU HPP; PMK 72/2023 Ps. 2(3),
 * 6, 9(3)). Straight-line rate = 12 / useful life months; declining-balance rate = twice that (25%/50%, 12,5%/25%,
 * 6,25%/12,5%, 5%/10%). Buildings: straight-line only. Land: not depreciated.
 */
enum FiscalGroup: string
{
    case BUKAN_BANGUNAN_1 = 'bukan_bangunan_1';
    case BUKAN_BANGUNAN_2 = 'bukan_bangunan_2';
    case BUKAN_BANGUNAN_3 = 'bukan_bangunan_3';
    case BUKAN_BANGUNAN_4 = 'bukan_bangunan_4';
    case BANGUNAN_PERMANEN = 'bangunan_permanen';
    case BANGUNAN_TIDAK_PERMANEN = 'bangunan_tidak_permanen';
    case TANAH = 'tanah';
    case TAKBERWUJUD_1 = 'takberwujud_1';
    case TAKBERWUJUD_2 = 'takberwujud_2';
    case TAKBERWUJUD_3 = 'takberwujud_3';
    case TAKBERWUJUD_4 = 'takberwujud_4';

    /** Fiscal useful life in months (0 = not depreciated). */
    public function usefulLifeMonths(): int
    {
        return match ($this) {
            self::BUKAN_BANGUNAN_1, self::TAKBERWUJUD_1 => 48,
            self::BUKAN_BANGUNAN_2, self::TAKBERWUJUD_2 => 96,
            self::BUKAN_BANGUNAN_3, self::TAKBERWUJUD_3 => 192,
            self::BUKAN_BANGUNAN_4, self::TAKBERWUJUD_4, self::BANGUNAN_PERMANEN => 240,
            self::BANGUNAN_TIDAK_PERMANEN => 120,
            self::TANAH => 0,
        };
    }

    public function depreciable(): bool
    {
        return $this !== self::TANAH;
    }

    /** Amortised (Aset Takberwujud) rather than depreciated. */
    public function intangible(): bool
    {
        return str_starts_with($this->value, 'takberwujud_');
    }

    public function decliningAllowed(): bool
    {
        return $this->depreciable() && ! in_array($this, [self::BANGUNAN_PERMANEN, self::BANGUNAN_TIDAK_PERMANEN], true);
    }

    /** Groups that may use a longer actual useful life per the books (PMK 72/2023 Ps. 6(2) buildings, Ps. 9(4) intangibles > 20 years). */
    public function allowsLongerLife(): bool
    {
        return in_array($this, [self::BANGUNAN_PERMANEN, self::TAKBERWUJUD_4], true);
    }

    public function label(): string
    {
        return Trans::get('fixed_assets.fiscal_groups.'.$this->value);
    }
}
