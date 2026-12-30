<?php

namespace ESolution\LaravelAccounting\Enums;

use ESolution\LaravelAccounting\Support\Trans;

/**
 * Where an exchange rate comes from. Tax lines use KMK_PAJAK (kurs pajak, weekly Keputusan Menteri Keuangan,
 * UU PPN Ps. 8A / UU PPh Ps. 6); accounting (PSAK 221 revaluation) uses a BI rate by default.
 */
enum ExchangeRateSource: string
{
    /** Bank Indonesia JISDOR (USD/IDR reference rate). */
    case BI_JISDOR = 'bi_jisdor';
    /** Bank Indonesia kurs transaksi (kurs tengah = (jual + beli) / 2). */
    case BI_KURS_TRANSAKSI = 'bi_kurs_transaksi';
    /** Kurs pajak (KMK), valid Wednesday through Tuesday. */
    case KMK_PAJAK = 'kmk_pajak';
    /** A bank's own rate (e.g. the settlement bank). */
    case BANK = 'bank';
    case MANUAL = 'manual';

    public function label(): string
    {
        return Trans::get('fx.sources.'.$this->value);
    }
}
