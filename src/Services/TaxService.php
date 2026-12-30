<?php

namespace ESolution\LaravelAccounting\Services;

use ESolution\LaravelAccounting\Models\TaxCode;
use ESolution\LaravelAccounting\Support\Tax\TaxLineData;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * Indonesian tax calculator (5.0 G3), facade Accounting::tax(). bcmath on decimal strings, never float.
 * Every tax amount (and DPP) is whole rupiah, rounded by config('accounting.tax.rounding') (default half_up,
 * PER-11/PJ/2025 Ps. 129, compliance §5.10); annual PKP is rounded down to the thousand (UU PPh Ps. 17(4)).
 * Results are arrays of decimal strings ("110000.00") ready for TaxPostingService / tax_lines payloads.
 */
class TaxService
{
    protected const SCALE = 10;

    public const PTKP_STATUSES = ['TK/0', 'TK/1', 'TK/2', 'TK/3', 'K/0', 'K/1', 'K/2', 'K/3', 'HB/0', 'HB/1', 'HB/2', 'HB/3'];

    /** The tax code version in force on $date. */
    public function code(string $code, mixed $date = null): TaxCode
    {
        return TaxCode::effective($code, $date);
    }

    /**
     * PPN (+ PPnBM) on a price (harga jual / penggantian, excluding PPN).
     *
     * Options: ppnbm_rate (percent), dpp_ratio ("11/12" or decimal, nilai_lain_khusus), rate (percent,
     * besaran_tertentu), kode_transaksi (override, e.g. 01 instead of 04).
     *
     * @return array{tax_code: string, scheme: string, kode_transaksi: ?string, dpp: string, dpp_nilai_lain: ?string, rate: string, ppn: string, ppnbm_rate: ?string, ppnbm: string, ppn_collected: string, ppn_creditable: bool, collected_by_buyer: bool, total: string}
     */
    public function ppn(mixed $price, string $code = 'PPN_UMUM', mixed $date = null, array $options = []): array
    {
        $tax = $this->code($code, $date);
        if ($tax->tax_type !== 'ppn') {
            throw new InvalidArgumentException(__('accounting::tax.errors.not_type', ['code' => $code, 'type' => 'PPN']));
        }
        $price = $this->number($price, 'price');
        $dpp = $this->round($price);
        $rate = (string) ($options['rate'] ?? $tax->rate ?? throw new InvalidArgumentException(__('accounting::tax.errors.rate_required', ['code' => $code])));
        $dppNilaiLain = null;

        if ($tax->scheme === 'nilai_lain_khusus') {
            $ratio = $options['dpp_ratio'] ?? throw new InvalidArgumentException(__('accounting::tax.errors.dpp_ratio_required', ['code' => $code]));
            $dppNilaiLain = $this->round(bcmul($price, $this->ratio($ratio), self::SCALE));
        } elseif ($tax->scheme !== 'besaran_tertentu' && $tax->dpp_numerator && $tax->dpp_denominator) {
            $dppNilaiLain = $this->round(bcdiv(bcmul($price, (string) $tax->dpp_numerator, self::SCALE), (string) $tax->dpp_denominator, self::SCALE));
        } elseif ($tax->scheme === 'mewah_penuh') {
            $dppNilaiLain = $dpp; // luxury from Feb 2025: OtherTaxBase = TaxBase
        }

        // Besaran tertentu: the percentage applies to the price itself.
        $base = $tax->scheme === 'besaran_tertentu' ? $price : ($dppNilaiLain ?? $dpp);
        $ppn = $this->round($this->percent($base, $rate));

        $ppnbmRate = isset($options['ppnbm_rate']) ? (string) $this->number($options['ppnbm_rate'], 'ppnbm_rate') : null;
        $ppnbm = $ppnbmRate === null ? '0.00' : $this->round($this->percent($dpp, $ppnbmRate)); // PPnBM on the full DPP

        $kode = $options['kode_transaksi'] ?? TaxLineData::defaultKode($tax);
        // Kode 07/08 means no PPN is charged, whatever the code's scheme (e.g. a PPN_MEWAH sale under a facility).
        $notCollected = in_array($tax->scheme, ['dibebaskan', 'tidak_dipungut', 'dtp'], true) || in_array($kode, TaxLineData::NOT_COLLECTED_KODE, true);
        $collected = $notCollected ? '0.00' : $ppn;

        return [
            'tax_code' => $tax->code,
            'scheme' => (string) $tax->scheme,
            'kode_transaksi' => $kode,
            'dpp' => $dpp,
            'dpp_nilai_lain' => $dppNilaiLain,
            'rate' => $this->trim($rate),
            'ppn' => $ppn,
            'ppnbm_rate' => $ppnbmRate === null ? null : $this->trim($ppnbmRate),
            'ppnbm' => $notCollected ? '0.00' : $ppnbm,
            'ppn_collected' => $collected,
            'ppn_creditable' => (bool) $tax->ppn_creditable,
            'collected_by_buyer' => in_array($kode, ['02', '03'], true),
            'total' => $this->add($this->add($dpp, $collected), $notCollected ? '0' : $ppnbm),
        ];
    }

    /**
     * PPh withholding (PPh 21 non-TER objects, 22, 23, 4(2), 15, 26) on a gross amount (excluding PPN).
     * No NPWP: the code's multiplier applies (PPh 23/22 x2, PPh 21 +20%); final PPh has none.
     * Options: rate (percent override, e.g. treaty rate for PPh 26 with an SKD; requires facility_code).
     *
     * @return array{tax_code: string, tax_type: string, coretax_object_code: ?string, document_type: ?string, gross: string, base: string, rate: string, multiplier: string, effective_rate: string, amount: string, is_final: bool, gl_role: ?string, gl_role_input: ?string}
     */
    public function withholding(string $code, mixed $gross, bool $hasNpwp = true, mixed $date = null, array $options = []): array
    {
        $tax = $this->code($code, $date);
        if (in_array($tax->tax_type, ['ppn', 'ppnbm', 'pph_badan'], true) || in_array($tax->scheme, ['ter_bulanan', 'ter_harian', 'pasal17'], true)) {
            throw new InvalidArgumentException(__('accounting::tax.errors.not_withholding', ['code' => $code]));
        }
        if (isset($options['rate']) && empty($options['facility_code'])) {
            throw new InvalidArgumentException(__('accounting::tax.errors.rate_override_facility'));
        }
        $gross = $this->number($gross, 'gross');
        $base = $this->round($this->percent($gross, (string) $tax->base_percent));
        $multiplier = $hasNpwp ? '1' : $this->trim((string) $tax->no_npwp_multiplier);

        if ($tax->scheme === 'bukan_pegawai') {
            $raw = $this->progressive($base, $tax->params['brackets'] ?? []);
            $rate = $this->rateOf($raw, $base);
        } else {
            $rate = (string) ($options['rate'] ?? $tax->rate ?? throw new InvalidArgumentException(__('accounting::tax.errors.rate_required', ['code' => $code])));
            $raw = $this->percent($base, $rate);
        }
        $amount = $this->round(bcmul($raw, $multiplier, self::SCALE));

        return [
            'tax_code' => $tax->code,
            'tax_type' => $tax->tax_type,
            'coretax_object_code' => $tax->coretax_object_code,
            'document_type' => $tax->document_type,
            'gross' => $this->round($gross),
            'base' => $base,
            'rate' => $this->trim($rate),
            'multiplier' => $multiplier,
            'effective_rate' => $this->trim(bcmul($rate, $multiplier, 4)),
            'amount' => $amount,
            'is_final' => $tax->is_final,
            'gl_role' => $tax->gl_role,
            'gl_role_input' => $tax->gl_role_input,
        ];
    }

    /** TER category for a PTKP status (PP 58/2023): A = TK/0, TK/1, K/0; B = TK/2, TK/3, K/1, K/2; C = K/3. HB as TK (assumption). */
    public function terCategory(string $ptkpStatus): string
    {
        $status = $this->ptkpStatus($ptkpStatus);
        [$marital, $dependents] = explode('/', $status);
        $dependents = (int) $dependents + ($marital === 'K' ? 1 : 0);

        return $dependents <= 1 ? 'A' : ($dependents <= 3 ? 'B' : 'C');
    }

    /**
     * PPh 21 for a permanent employee, January-November (or the masa before the last): TER bulanan x gross.
     *
     * @return array{tax_code: string, category: string, gross: string, rate: string, multiplier: string, amount: string, coretax_object_code: ?string}
     */
    public function pph21Monthly(mixed $gross, string $ptkpStatus, bool $hasNpwp = true, mixed $date = null): array
    {
        $category = $this->terCategory($ptkpStatus);
        $tax = $this->code('PPH21_TER_'.$category, $date);
        $gross = $this->round($this->number($gross, 'gross'));
        $rate = $this->bracketRate($gross, $tax->params['brackets'] ?? []);
        $multiplier = $hasNpwp ? '1' : $this->trim((string) $tax->no_npwp_multiplier);

        return [
            'tax_code' => $tax->code,
            'category' => $category,
            'gross' => $gross,
            'rate' => $this->trim($rate),
            'multiplier' => $multiplier,
            'amount' => $this->round(bcmul($this->percent($gross, $rate), $multiplier, self::SCALE)),
            'coretax_object_code' => $tax->coretax_object_code,
        ];
    }

    /**
     * PPh 21 for a daily/weekly/piece-rate worker on one day's gross: TER harian up to Rp2.500.000, above that the
     * Ps. 17 rates on 50% of the daily gross (PMK 168/2023 Ps. 12(2)(b), 16(2)(b)).
     *
     * @return array{tax_code: string, gross: string, rate: string, multiplier: string, amount: string, coretax_object_code: ?string}
     */
    public function pph21Daily(mixed $dailyGross, bool $hasNpwp = true, mixed $date = null): array
    {
        $tax = $this->code('PPH21_TER_HARIAN', $date);
        $gross = $this->round($this->number($dailyGross, 'gross'));
        $brackets = $tax->params['brackets'] ?? [];
        $limit = (string) end($brackets)[0];
        if (bccomp($gross, $limit, 2) > 0) {
            $base = $this->percent($gross, (string) ($tax->params['above_base_percent'] ?? 50));
            $raw = $this->progressive($base, $this->code('PPH21_PASAL17', $date)->params['brackets'] ?? []);
            $rate = $this->rateOf($raw, $gross);
            $object = $tax->params['above_object'] ?? $tax->coretax_object_code;
        } else {
            $rate = $this->bracketRate($gross, $brackets);
            $raw = $this->percent($gross, $rate);
            $object = $tax->coretax_object_code;
        }
        $multiplier = $hasNpwp ? '1' : $this->trim((string) $tax->no_npwp_multiplier);

        return [
            'tax_code' => $tax->code,
            'gross' => $gross,
            'rate' => $this->trim($rate),
            'multiplier' => $multiplier,
            'amount' => $this->round(bcmul($raw, $multiplier, self::SCALE)),
            'coretax_object_code' => $object,
        ];
    }

    /**
     * Annual PPh 21 for the last masa (December or the leaving month, BPA1): Ps. 17 on PKP (rounded down to the
     * thousand) minus the TER withheld in the earlier masa. A negative last_masa_amount is over-withholding
     * refunded to the employee.
     *
     * Input: gross (annual bruto incl. the last masa), ptkp_status, withheld (TER withheld before the last masa),
     * pension_contribution (iuran pensiun / JHT paid by the employee, annual, default 0), months (worked, default 12),
     * has_npwp (default true), date (of the last masa, picks the code version).
     *
     * @return array{gross: string, biaya_jabatan: string, pension_contribution: string, neto: string, ptkp: string, pkp: string, annual_tax: string, withheld: string, last_masa_amount: string}
     */
    public function pph21Annual(array $input): array
    {
        $tax = $this->code('PPH21_PASAL17', $input['date'] ?? null);
        $params = $tax->params ?? [];
        $gross = $this->round($this->number($input['gross'] ?? null, 'gross'));
        $months = max(1, min(12, (int) ($input['months'] ?? 12)));
        $jabatanMax = (string) ((int) ($params['biaya_jabatan']['monthly_max'] ?? 500000) * $months);
        $biayaJabatan = $this->round($this->min($this->percent($gross, (string) ($params['biaya_jabatan']['rate'] ?? '5')), $jabatanMax));
        $pension = $this->round($this->number($input['pension_contribution'] ?? 0, 'pension_contribution'));
        $neto = bcsub(bcsub($gross, $biayaJabatan, 2), $pension, 2);
        $ptkp = $this->ptkp((string) ($input['ptkp_status'] ?? ''), $params['ptkp'] ?? []);
        $pkp = $this->floorThousand($this->max(bcsub($neto, $ptkp, 2), '0'));
        $multiplier = ($input['has_npwp'] ?? true) ? '1' : (string) $tax->no_npwp_multiplier;
        $annual = $this->round(bcmul($this->progressive($pkp, $params['brackets'] ?? []), $multiplier, self::SCALE));
        $withheld = $this->round($this->number($input['withheld'] ?? 0, 'withheld'));

        return [
            'gross' => $gross,
            'biaya_jabatan' => $biayaJabatan,
            'pension_contribution' => $pension,
            'neto' => $this->round($neto),
            'ptkp' => $this->round($ptkp),
            'pkp' => $pkp,
            'annual_tax' => $annual,
            'withheld' => $withheld,
            'last_masa_amount' => $this->round(bcsub($annual, $withheld, 2)),
        ];
    }

    /**
     * Corporate income tax (PPh Badan) on fiscal PKP (rounded down to the thousand) with the Ps. 31E facility:
     * turnover <= Rp50 miliar gets a 50% rate cut on PKP x (Rp4,8 miliar / turnover) (all PKP when turnover
     * <= Rp4,8 miliar). Pass apply31E false for taxpayers excluded from it (e.g. listed companies with their own cut).
     *
     * @return array{pkp: string, rate: string, pkp_facility: string, pkp_non_facility: string, tax_facility: string, tax_non_facility: string, amount: string}
     */
    public function corporateIncomeTax(mixed $pkp, mixed $turnover, mixed $date = null, bool $apply31E = true): array
    {
        $tax = $this->code('PPH_BADAN', $date);
        $rate = (string) $tax->rate;
        $pkp = $this->floorThousand($this->max($this->number($pkp, 'pkp'), '0'));
        $turnover = $this->number($turnover, 'turnover');
        $facility = $tax->params['facility_31e'] ?? [];
        $facilityPkp = '0';

        if ($apply31E && bccomp($turnover, '0', 2) > 0 && bccomp($turnover, (string) ($facility['turnover_limit'] ?? 0), 2) <= 0) {
            $share = (string) ($facility['facility_turnover'] ?? 0);
            $facilityPkp = bccomp($turnover, $share, 2) <= 0 ? $pkp : $this->round(bcdiv(bcmul($pkp, $share, self::SCALE), $turnover, self::SCALE));
        }
        $nonFacilityPkp = bcsub($pkp, $facilityPkp, 2);
        $reducedRate = bcmul($rate, bcdiv(bcsub('100', (string) ($facility['reduction_percent'] ?? 0), self::SCALE), '100', self::SCALE), self::SCALE);
        $taxFacility = $this->percent($facilityPkp, $reducedRate);
        $taxNon = $this->percent($nonFacilityPkp, $rate);

        return [
            'pkp' => $pkp,
            'rate' => $this->trim($rate),
            'pkp_facility' => $this->round($facilityPkp),
            'pkp_non_facility' => $this->round($nonFacilityPkp),
            'tax_facility' => $this->round($taxFacility),
            'tax_non_facility' => $this->round($taxNon),
            'amount' => $this->round(bcadd($taxFacility, $taxNon, self::SCALE)),
        ];
    }

    /** PPh 25 monthly instalment: (prior-year PPh terutang - PPh 22/23/24 credits) / 12, never negative (UU PPh Ps. 25(1)). */
    public function pph25Installment(mixed $priorYearTax, mixed $credits = 0): string
    {
        $net = bcsub($this->number($priorYearTax, 'prior_year_tax'), $this->number($credits, 'credits'), self::SCALE);

        return $this->round($this->max(bcdiv($net, '12', self::SCALE), '0'));
    }

    /** Deferred tax on a temporary difference at the enacted corporate rate (PSAK 212, compliance §3.5); sign kept. */
    public function deferredTax(mixed $temporaryDifference, mixed $date = null): string
    {
        return $this->round($this->percent($this->number($temporaryDifference, 'temporary_difference'), (string) $this->code('PPH_BADAN', $date)->rate));
    }

    /** Progressive tax (e.g. Ps. 17) on an amount: brackets [[upper bound|null, rate %], ...]. Unrounded. */
    public function progressive(string $amount, array $brackets): string
    {
        $tax = '0';
        $lower = '0';
        foreach ($brackets as [$upper, $rate]) {
            if (bccomp($amount, $lower, 2) <= 0) {
                break;
            }
            $slice = $upper === null ? bcsub($amount, $lower, self::SCALE) : bcsub($this->min($amount, (string) $upper), $lower, self::SCALE);
            $tax = bcadd($tax, $this->percent($slice, (string) $rate), self::SCALE);
            $lower = $upper === null ? $amount : (string) $upper;
        }

        return $tax;
    }

    /**
     * Whole-rupiah rounding (config accounting.tax.rounding): half_up (default, >= 0,50 up), half_down
     * (0,50 down: the Kring Pajak reading, compliance §9 item 5), down, up.
     */
    public function round(string $value): string
    {
        $negative = str_starts_with(ltrim($value), '-');
        $abs = ltrim(ltrim($value), '-+');
        $whole = bcadd($abs, '0', 0);
        $fraction = bcsub($abs, $whole, self::SCALE);
        $mode = (string) config('accounting.tax.rounding', 'half_up');
        $cmp = bccomp($fraction, '0.5', self::SCALE);
        $up = match ($mode) {
            'down' => false,
            'up' => bccomp($fraction, '0', self::SCALE) > 0,
            'half_down' => $cmp > 0,
            default => $cmp >= 0,
        };
        $result = $up ? bcadd($whole, '1', 0) : $whole;

        return ($negative && $result !== '0' ? '-' : '').$result.'.00';
    }

    public function floorThousand(string $value): string
    {
        return bcmul(bcdiv($value, '1000', 0), '1000', 0).'.00';
    }

    // ------------------------------------------------------------------ helpers

    protected function ptkp(string $status, array $params): string
    {
        [$marital, $dependents] = explode('/', $this->ptkpStatus($status));
        $dependents = min((int) $dependents, (int) ($params['max_dependents'] ?? 3));

        return (string) ((int) ($params['base'] ?? 54000000)
            + ($marital === 'K' ? (int) ($params['married'] ?? 4500000) : 0)
            + $dependents * (int) ($params['dependent'] ?? 4500000));
    }

    protected function ptkpStatus(string $status): string
    {
        $status = strtoupper(str_replace(' ', '', $status));

        return in_array($status, self::PTKP_STATUSES, true)
            ? $status : throw new InvalidArgumentException(__('accounting::tax.errors.ptkp_status', ['allowed' => implode(', ', self::PTKP_STATUSES)]));
    }

    /** Rate (percent string) of the first bracket [upper bound inclusive|null, rate] containing $amount. */
    public function bracketRate(string $amount, array $brackets): string
    {
        foreach ($brackets as [$upper, $rate]) {
            if ($upper === null || bccomp($amount, (string) $upper, 2) <= 0) {
                return (string) $rate;
            }
        }

        return '0';
    }

    protected function rateOf(string $tax, string $base): string
    {
        return bccomp($base, '0', 2) === 0 ? '0' : bcmul(bcdiv($tax, $base, self::SCALE), '100', 4);
    }

    protected function percent(string $amount, string $rate): string
    {
        return bcdiv(bcmul($amount, $rate, self::SCALE), '100', self::SCALE);
    }

    protected function ratio(mixed $ratio): string
    {
        if (is_string($ratio) && str_contains($ratio, '/')) {
            [$num, $den] = array_map('trim', explode('/', $ratio, 2));

            return bcdiv($this->number($num, 'dpp_ratio'), $this->number($den, 'dpp_ratio'), self::SCALE);
        }

        return $this->number($ratio, 'dpp_ratio');
    }

    protected function number(mixed $value, string $field): string
    {
        $string = is_int($value) ? (string) $value : (is_string($value) ? trim($value) : null);
        if ($string === null || ! preg_match('/^[+-]?(\d+(\.\d*)?|\.\d+)$/', $string)) {
            throw new InvalidArgumentException(__('accounting::tax.errors.numeric', ['field' => $field]));
        }

        return $string;
    }

    protected function add(string $a, string $b): string
    {
        return bcadd($a, $b, 2);
    }

    protected function min(string $a, string $b): string
    {
        return bccomp($a, $b, self::SCALE) <= 0 ? $a : $b;
    }

    protected function max(string $a, string $b): string
    {
        return bccomp($a, $b, self::SCALE) >= 0 ? $a : $b;
    }

    protected function trim(string $number): string
    {
        return str_contains($number, '.') ? rtrim(rtrim($number, '0'), '.') : $number;
    }
}
