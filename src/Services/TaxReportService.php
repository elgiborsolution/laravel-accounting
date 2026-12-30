<?php

namespace ESolution\LaravelAccounting\Services;

use ESolution\LaravelAccounting\Enums\AccountType;
use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Support\AccountingConnectionResolver;
use ESolution\LaravelAccounting\Support\AccountingTenancy;
use ESolution\LaravelAccounting\Support\Money;
use ESolution\LaravelAccounting\Support\Tax\TaxIdentity;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use ESolution\LaravelAccounting\Support\Tax\TaxLineData;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Tax reports (5.0 G3, gap T8), facade Accounting::taxReports(). Read from posted journals' acc_journal_tax_lines,
 * reversals included: a reversal mirrors the tax lines in its own masa (JournalService::reverse()), so a filed masa
 * is never restated; drafts never count. Every report returns ['report', 'title', 'rows', 'totals'?]; row keys are
 * column keys captioned by lang tax.columns.* for CSV. Labels use accounting.default_language, like the CSV headers.
 * $filters: entity_id / branch_id on the journal header.
 */
class TaxReportService
{
    /**
     * Rekap PPN Masa: keluaran per kode transaksi, retur keluaran, masukan credited in the masa, retur masukan,
     * masukan not creditable, and the netting summary (kurang bayar > 0, lebih bayar < 0, before carry-forward).
     */
    public function ppnMasa(string $masa, array $filters = []): array
    {
        $this->assertMasa($masa);
        $sections = [
            'keluaran' => fn (Builder $q) => $q->where('t.direction', 'output')->where($this->notRetur(...))->where('t.masa', $masa),
            'retur_keluaran' => fn (Builder $q) => $q->where('t.direction', 'output')->where('t.document_type', 'nota_retur')->where('t.masa', $masa),
            'masukan' => fn (Builder $q) => $q->where('t.direction', 'input')->where($this->notRetur(...))->where($this->credited(...))->where('t.credit_masa', $masa),
            'retur_masukan' => fn (Builder $q) => $q->where('t.direction', 'input')->where('t.document_type', 'nota_retur')->where($this->credited(...))->where('t.masa', $masa),
            'masukan_tidak_dikreditkan' => fn (Builder $q) => $q->where('t.direction', 'input')->whereNot($this->credited(...))->where('t.masa', $masa),
        ];
        $rows = [];
        foreach ($sections as $section => $scope) {
            $lines = $scope($this->lines($filters)->whereIn('t.tax_type', ['ppn', 'ppnbm']))->get();
            foreach ($lines->groupBy(fn ($l) => (string) $l->kode_transaksi)->sortKeys() as $kode => $group) {
                $ppn = $group->where('tax_type', 'ppn');
                $rows[] = [
                    'section' => $this->t('sections.'.$section),
                    'section_key' => $section,
                    'kode_transaksi' => $kode,
                    'document_count' => $group->pluck('document_number')->filter()->unique()->count(),
                    'line_count' => $ppn->count(),
                    'dpp' => Money::sum($ppn->pluck('dpp')),
                    'dpp_nilai_lain' => Money::sum($ppn->pluck('dpp_nilai_lain')),
                    'ppn' => Money::sum($ppn->pluck('amount')),
                    'ppnbm' => Money::sum($group->where('tax_type', 'ppnbm')->pluck('amount')),
                ];
            }
        }

        return ['report' => 'ppn_masa', 'title' => $this->t('reports.ppn_masa'), 'masa' => $masa, 'rows' => $rows, 'totals' => $this->ppnSummary($masa, $filters)];
    }

    /**
     * Netting figures of a masa (PPN only; PPnBM is settled separately). Kode 07/08 lines are reported but never
     * posted, so they are excluded on both sides (no PPN paid, nothing to credit); kode 02/03 PPN was collected by
     * the buyer. Reversals in this masa count with negative amounts.
     *
     * @return array<string, string>
     */
    public function ppnSummary(string $masa, array $filters = []): array
    {
        $this->assertMasa($masa);
        $sum = function (callable $scope) use ($filters): string {
            return Money::of($scope($this->lines($filters)->where('t.tax_type', 'ppn'))->sum('t.amount') ?? 0);
        };
        $posted = fn (Builder $q) => $q->where(fn ($w) => $w->whereNull('t.kode_transaksi')->orWhereNotIn('t.kode_transaksi', ['07', '08']));
        $collector = fn (Builder $q) => $q->whereIn('t.kode_transaksi', ['02', '03']);
        $out = fn (Builder $q, bool $retur) => $q->where('t.direction', 'output')->where('t.masa', $masa)->where($retur ? fn ($w) => $w->where('t.document_type', 'nota_retur') : $this->notRetur(...));

        $keluaran = $sum(fn ($q) => $posted($out($q, false)));
        $returK = $sum(fn ($q) => $posted($out($q, true)));
        $dipungut = $sum(fn ($q) => $collector($out($q, false)));
        $returDipungut = $sum(fn ($q) => $collector($out($q, true)));
        $masukan = $sum(fn ($q) => $q->where('t.direction', 'input')->where($this->credited(...))->where('t.credit_masa', $masa)->where($this->notRetur(...)));
        $returM = $sum(fn ($q) => $q->where('t.direction', 'input')->where($this->credited(...))->where('t.masa', $masa)->where('t.document_type', 'nota_retur'));
        $keluaranNet = Money::sub($keluaran, $returK);
        $dipungutNet = Money::sub($dipungut, $returDipungut);
        $masukanNet = Money::sub($masukan, $returM);

        return [
            'keluaran' => $keluaran,
            'retur_keluaran' => $returK,
            'keluaran_net' => $keluaranNet,
            'dipungut_pemungut_net' => $dipungutNet,
            'tidak_dipungut_dibebaskan' => $sum(fn ($q) => $out($q, false)->whereIn('t.kode_transaksi', ['07', '08'])),
            'masukan' => $masukan,
            'retur_masukan' => $returM,
            'masukan_net' => $masukanNet,
            'kurang_lebih_bayar' => Money::sub(Money::sub($keluaranNet, $dipungutNet), $masukanNet),
        ];
    }

    /** Rekap PPh potput per masa and object: direction output = withheld/collected by us (SPT Masa), input = withheld from us. */
    public function pphMasa(string $masa, string $direction = 'output', array $filters = []): array
    {
        $this->assertMasa($masa);
        $lines = $this->lines($filters)->where('t.masa', $masa)->where('t.direction', $direction)->whereNotIn('t.tax_type', ['ppn', 'ppnbm'])->get();
        $rows = [];
        foreach ($lines->groupBy(fn ($l) => $l->tax_type.'|'.$l->coretax_object_code.'|'.$l->tax_code)->sortKeys() as $group) {
            $first = $group->first();
            $rows[] = [
                'tax_type' => $this->t('types.'.$first->tax_type),
                'tax_type_key' => $first->tax_type,
                'coretax_object_code' => $first->coretax_object_code,
                'tax_code' => $first->tax_code,
                'line_count' => $group->count(),
                'dpp' => Money::sum($group->pluck('dpp')),
                'amount' => Money::sum($group->pluck('amount')),
            ];
        }

        return ['report' => 'pph_masa', 'title' => $this->t('reports.pph_masa'), 'masa' => $masa, 'direction' => $direction, 'rows' => $rows, 'totals' => [
            'dpp' => Money::sum(array_column($rows, 'dpp')),
            'amount' => Money::sum(array_column($rows, 'amount')),
        ]];
    }

    /** Bukti potong register: every PPh line of a masa (both directions) with its slip and counterparty data. */
    public function bupotRegister(string $masa, ?string $taxType = null, array $filters = []): array
    {
        $this->assertMasa($masa);
        $query = $this->lines($filters)->where('t.masa', $masa)->whereNotIn('t.tax_type', ['ppn', 'ppnbm']);
        if ($taxType !== null) {
            $query->where('t.tax_type', $taxType);
        }
        $rows = $query->orderBy('t.document_date')->orderBy('t.document_number')->orderBy('t.id')->get()->map(fn ($l) => [
            'masa' => $l->masa,
            'direction' => $this->t('directions.'.$l->direction),
            'direction_key' => $l->direction,
            'tax_type' => $this->t('types.'.$l->tax_type),
            'tax_code' => $l->tax_code,
            'coretax_object_code' => $l->coretax_object_code,
            'document_type' => $l->document_type,
            'document_number' => $l->document_number,
            'document_date' => $l->document_date === null ? null : substr((string) $l->document_date, 0, 10),
            'counterparty_name' => $l->counterparty_name,
            'counterparty_npwp' => $l->counterparty_npwp,
            'counterparty_nik' => $l->counterparty_nik,
            'counterparty_nitku' => $l->counterparty_nitku,
            'counterparty_country' => $l->counterparty_country,
            'facility_code' => $l->facility_code,
            'dpp' => Money::of($l->dpp),
            'rate' => $l->rate === null ? null : rtrim(rtrim((string) $l->rate, '0'), '.'),
            'amount' => Money::of($l->amount),
            'journal_no' => $l->journal_no,
        ])->all();

        return ['report' => 'bupot_register', 'title' => $this->t('reports.bupot_register'), 'masa' => $masa, 'rows' => $rows, 'totals' => [
            'dpp' => Money::sum(array_column($rows, 'dpp')),
            'amount' => Money::sum(array_column($rows, 'amount')),
        ]];
    }

    /**
     * Rekonsiliasi fiskal worksheet for a fiscal year from each P&L account's fiscal_treatment (compliance §3.6):
     * non_deductible -> koreksi positif; final_income / non_taxable_income -> koreksi negatif; timing / partial ->
     * listed for review (amount needs a manual computation). Year-end closing journals are excluded. With fixed assets
     * (5.1) the key beda_waktu_aset_tetap carries FixedAssetService::annualDifferences() (koreksi per asset).
     */
    public function fiscalReconciliation(int $year, array $filters = []): array
    {
        [$start, $end] = app(ClosingService::class)->fiscalYearRange($year);
        $totals = app(StatementService::class)->totals(Carbon::parse($start), Carbon::parse($end), $filters, true);
        $rows = [];
        $profit = $positive = $negative = $review = '0.00';

        foreach (Account::query()->whereIn('id', array_keys($totals))->orderBy('code')->get() as $account) {
            $type = AccountType::tryFrom((string) $account->account_type);
            if (! $type?->isProfitOrLoss()) {
                continue;
            }
            $contribution = Money::sub('0', Money::of($totals[(string) $account->id]));   // credit - debit
            $treatment = (string) ($account->fiscal_treatment ?? ($type->element() === 'revenue' ? 'taxable' : 'deductible'));
            [$plus, $minus, $flag] = match ($treatment) {
                'non_deductible' => [Money::sub('0', $contribution), '0.00', false],
                'final_income', 'non_taxable_income' => ['0.00', $contribution, false],
                'timing', 'partial' => ['0.00', '0.00', true],
                default => ['0.00', '0.00', false],
            };
            $profit = Money::add($profit, $contribution);
            $positive = Money::add($positive, $plus);
            $negative = Money::add($negative, $minus);
            $review = $flag ? Money::add($review, $contribution) : $review;
            $rows[] = [
                'code' => $account->code,
                'name' => $account->name,
                'account_type' => $type->value,
                'fiscal_treatment' => $this->t('fiscal_treatments.'.$treatment),
                'fiscal_line' => $account->fiscal_line,
                'commercial_amount' => $contribution,
                'koreksi_positif' => $plus,
                'koreksi_negatif' => $minus,
                'needs_review' => $flag,
            ];
        }
        $fiscal = Money::sub(Money::add($profit, $positive), $negative);
        // 5.1 fixed assets: per-asset depreciation timing difference (beda waktu), shown beside the timing rows; totals unchanged.
        $timing = app(FixedAssetService::class)->fiscalReconciliationFeed($year, $filters);

        return ['report' => 'fiscal_reconciliation', 'title' => $this->t('reports.fiscal_reconciliation'), 'year' => $year, 'rows' => $rows] + ($timing === null ? [] : ['beda_waktu_aset_tetap' => $timing]) + ['totals' => [
            'laba_komersial' => $profit,
            'koreksi_positif' => $positive,
            'koreksi_negatif' => $negative,
            'penghasilan_neto_fiskal' => $fiscal,
            'perlu_ditinjau' => $review,
            // Before loss carry-forward (kompensasi kerugian) and timing/partial items.
            'pkp' => Money::cmp($fiscal, '0') > 0 ? app(TaxService::class)->floorThousand($fiscal) : '0.00',
        ]];
    }

    /**
     * Tax calendar for the masa of a calendar year plus that tax year's annual returns (compliance §6.2):
     * PPh 21/26 and Unifikasi setor 15th / lapor 20th of next month (setor 10th before 2025, PMK 242/2014), PPh 25
     * setor 15th, PPN setor + lapor end of next month, e-Faktur upload 20th, SPT Tahunan Badan + PPh 29 end of the
     * 4th month after the fiscal year end, BPA1 one month after the last masa. Weekend dates move to Monday;
     * national holidays are NOT applied (no holiday table shipped).
     */
    public function calendar(int $year): array
    {
        $rows = [];
        for ($month = 1; $month <= 12; $month++) {
            $masa = sprintf('%04d-%02d', $year, $month);
            $next = Carbon::create($year, $month, 1)->addMonthNoOverflow();
            $setorDay = $next->year >= 2025 ? 15 : 10;
            foreach ([
                ['pph21_26', 'setor', $next->copy()->day($setorDay), $next->year >= 2025 ? 'PMK 81/2024 Ps. 94(2)' : 'PMK 242/2014'],
                ['pph21_26', 'lapor', $next->copy()->day(20), 'PMK 81/2024 Ps. 94(3)'],
                ['pph_unifikasi', 'setor', $next->copy()->day($setorDay), $next->year >= 2025 ? 'PMK 81/2024 Ps. 94(2)' : 'PMK 242/2014'],
                ['pph_unifikasi', 'lapor', $next->copy()->day(20), 'PMK 81/2024 Ps. 94(3)'],
                ['pph25', 'setor', $next->copy()->day($setorDay), $next->year >= 2025 ? 'PMK 81/2024 Ps. 94(2)' : 'PMK 242/2014'],
                ['ppn', 'setor', $next->copy()->endOfMonth(), 'PMK 81/2024 Ps. 94'],
                ['ppn', 'lapor', $next->copy()->endOfMonth(), 'PMK 81/2024 Ps. 94'],
                ['efaktur', 'upload', $next->copy()->day(20), 'PER-11/PJ/2025 Ps. 44(1)'],
            ] as [$key, $action, $date, $source]) {
                $rows[] = $this->deadline($key, $action, $masa, $date, $source);
            }
        }

        $startMonth = max(1, min(12, (int) config('accounting.fiscal.start_month', 1)));
        $fyEnd = Carbon::create($year, $startMonth, 1)->addYear()->subDay();   // fiscal year starting in $year
        if ($startMonth === 1) {
            $fyEnd = Carbon::create($year, 12, 31);
        }
        $annual = $fyEnd->copy()->startOfMonth()->addMonthsNoOverflow(4)->endOfMonth();
        $rows[] = $this->deadline('pph29', 'setor', (string) $year, $annual, 'UU KUP Ps. 9(2b) (sebelum SPT disampaikan)');
        $rows[] = $this->deadline('spt_tahunan_badan', 'lapor', (string) $year, $annual, 'UU KUP Ps. 3(3)(c)');
        // Individuals (calendar year): end of March (UU KUP Ps. 3(3)(b)); listed for owners/employees filing themselves.
        $rows[] = $this->deadline('spt_tahunan_op', 'lapor', (string) $year, Carbon::create($year + 1, 3, 31), 'UU KUP Ps. 3(3)(b)');
        $rows[] = $this->deadline('bpa1', 'serah', (string) $year, $fyEnd->copy()->startOfMonth()->addMonthNoOverflow()->endOfMonth(), 'PER-11/PJ/2025');

        return ['report' => 'tax_calendar', 'title' => $this->t('reports.calendar'), 'year' => $year, 'holiday_shift_applied' => false, 'rows' => $rows];
    }

    // ------------------------------------------------------------------ helpers

    protected function deadline(string $key, string $action, string $period, Carbon $date, string $source): array
    {
        $due = $date->copy();
        while ($due->isWeekend()) {
            $due->addDay();
        }

        return [
            'obligation' => $this->t('obligations.'.$key),
            'obligation_key' => $key,
            'action' => $this->t('actions.'.$action),
            'action_key' => $action,
            'period' => $period,
            'statutory_date' => $date->toDateString(),
            'due_date' => $due->toDateString(),
            'source' => $source,
        ];
    }

    /** Tax lines of posted journals, reversals included (their mirrored lines sit in the reversal masa). */
    protected function lines(array $filters = []): Builder
    {
        $prefix = config('accounting.table_prefix', 'acc_');
        $query = DB::connection(app(AccountingConnectionResolver::class)->resolveTransactionDataConnection())
            ->table($prefix.'journal_tax_lines as t')
            ->join($prefix.'journal_entries as j', 'j.id', '=', 't.journal_entry_id')
            ->whereIn('j.status', JournalStatus::ledgerValues())
            ->select('t.*', 'j.journal_no');
        AccountingTenancy::scope($query, 't');
        foreach (['entity_id', 'branch_id'] as $dimension) {
            if (($filters[$dimension] ?? null) !== null && $filters[$dimension] !== '') {
                $query->where('j.'.$dimension, (string) $filters[$dimension]);
            }
        }

        return $query;
    }

    /** PPN input that is credited: creditable and not a kode 07/08 faktur (no PPN paid on those). */
    protected function credited(Builder $q): void
    {
        $q->where('t.ppn_creditable', true)->where(fn ($w) => $w->whereNull('t.kode_transaksi')->orWhereNotIn('t.kode_transaksi', TaxLineData::NOT_COLLECTED_KODE));
    }

    /** Label in accounting.default_language (same language as the CSV headers). */
    protected function t(string $key, array $replace = []): string
    {
        return (string) __('accounting::tax.'.$key, $replace, (string) config('accounting.default_language', 'id'));
    }

    protected function notRetur(Builder $q): void
    {
        $q->whereNull('t.document_type')->orWhere('t.document_type', '!=', 'nota_retur');
    }

    protected function assertMasa(string $masa): void
    {
        if ($error = TaxIdentity::masaError($masa)) {
            throw ValidationException::withMessages(['masa' => [$error]]);
        }
    }
}
