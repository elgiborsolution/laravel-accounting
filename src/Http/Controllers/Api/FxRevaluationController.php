<?php

namespace ESolution\LaravelAccounting\Http\Controllers\Api;

use Dedoc\Scramble\Attributes\Response;
use ESolution\LaravelAccounting\Enums\ExchangeRateSource;
use ESolution\LaravelAccounting\Http\Controllers\BaseController;
use ESolution\LaravelAccounting\Services\FxRevaluationService;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class FxRevaluationController extends BaseController
{
    /**
     * Unrealised FX revaluation of a month (PSAK 221): monetary accounts' foreign balances restated at the closing
     * rate, one FX_REVALUATION journal per entity (x branch when the branch dimension is on) through the role
     * laba_rugi_selisih_kurs_belum_direalisasi, reversed on the first day of the next month (409 when that month is
     * closed). Idempotent per month x entity x branch (same figures = `unchanged`); other figures =
     * 409 FX_REVALUATION_OUTDATED unless `redo`. Closed month = 409. `dry_run` computes without posting.
     * entity_id / branch_id absent = every one with foreign balances. `residuals`: base amounts left on zero foreign
     * balances (realised, settled without settlementLines), reported only.
     */
    #[Response(200, type: 'array{status: int, message: string, data: list<array{status: string, period: string, entity_id: string|null, branch_id: string|null, source: string, rate_date: string, net: string, lines: list<array<string, string>>, residuals: list<array<string, string>>, journal: array{id: string, journal_no: string}|null, reversal: array{id: string, journal_no: string}|null}>}')]
    public function store(Request $request, FxRevaluationService $fx)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));
        $data = $request->validate([
            'period' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'entity_id' => 'nullable|string|max:64',
            'branch_id' => 'nullable|string|max:64',
            'source' => ['nullable', Rule::in(array_column(ExchangeRateSource::cases(), 'value'))],
            'dry_run' => 'nullable|boolean',
            'redo' => 'nullable|boolean',
        ]);
        $options = ['dry_run' => (bool) ($data['dry_run'] ?? false), 'redo' => (bool) ($data['redo'] ?? false)]
            + (isset($data['source']) ? ['source' => $data['source']] : [])
            + ($request->has('entity_id') ? ['entity_id' => $data['entity_id'] ?? null] : [])
            + ($request->has('branch_id') ? ['branch_id' => $data['branch_id'] ?? null] : []);

        $results = array_map(fn (array $r) => array_merge($r, [
            'journal' => $r['journal'] ? ['id' => (string) $r['journal']->id, 'journal_no' => (string) $r['journal']->journal_no] : null,
            'reversal' => $r['reversal'] ? ['id' => (string) $r['reversal']->id, 'journal_no' => (string) $r['reversal']->journal_no] : null,
        ]), $fx->revalue($data['period'], $options));
        $posted = in_array('posted', array_column($results, 'status'), true);

        return $this->successResponse(Trans::get('fx.responses.revalued'), $results, $posted ? 201 : 200);
    }
}
