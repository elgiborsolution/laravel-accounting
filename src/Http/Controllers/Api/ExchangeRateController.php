<?php

namespace ESolution\LaravelAccounting\Http\Controllers\Api;

use Dedoc\Scramble\Attributes\Response;
use ESolution\LaravelAccounting\Enums\ExchangeRateSource;
use ESolution\LaravelAccounting\Http\Controllers\BaseController;
use ESolution\LaravelAccounting\Models\ExchangeRate;
use ESolution\LaravelAccounting\Services\ExchangeRateService;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Exchange rates (acc_exchange_rates, 5.1): base-currency units per 1 unit of a currency per date and source
 * (bi_jisdor, bi_kurs_transaksi, kmk_pajak, bank, manual). Changes are audited.
 */
class ExchangeRateController extends BaseController
{
    /** List rates (filters currency_code, source, from, to; newest first, max 1000). */
    #[Response(200, type: 'array{status: int, message: string, data: list<ExchangeRate>}')]
    public function index(Request $request)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));
        $data = $request->validate([
            'currency_code' => 'nullable|string|size:3',
            'source' => ['nullable', Rule::in(array_column(ExchangeRateSource::cases(), 'value'))],
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d',
        ]);
        $query = ExchangeRate::query()->orderByDesc('rate_date')->orderBy('currency_code')->orderBy('source')->limit(1000);
        if (isset($data['currency_code'])) {
            $query->where('currency_code', strtoupper($data['currency_code']));
        }
        if (isset($data['source'])) {
            $query->where('source', $data['source']);
        }
        if (isset($data['from'])) {
            $query->where('rate_date', '>=', $data['from']);
        }
        if (isset($data['to'])) {
            $query->where('rate_date', '<', Carbon::parse($data['to'])->addDay()->toDateString());
        }

        return $this->successResponse(Trans::get('fx.responses.listed'), $query->get());
    }

    /**
     * The rate used on a date: nearest earlier rate of the source within accounting.fx.max_rate_age_days
     * (422 EXCHANGE_RATE_NOT_FOUND otherwise). Tax lines: source=kmk_pajak.
     */
    #[Response(200, type: 'array{status: int, message: string, data: array{currency_code: string, date: string, source: string, rate: string, rate_date: string|null}}')]
    public function lookup(Request $request, ExchangeRateService $rates)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));
        $data = $request->validate([
            'currency_code' => 'required|string|size:3',
            'date' => 'required|date_format:Y-m-d',
            'source' => ['required', Rule::in(array_column(ExchangeRateSource::cases(), 'value'))],
        ]);
        $rate = $rates->rateFor($data['currency_code'], $data['date'], $data['source']);
        $row = $rates->find($data['currency_code'], $data['date'], $data['source']);

        return $this->successResponse(Trans::get('fx.responses.shown'), [
            'currency_code' => strtoupper($data['currency_code']), 'date' => $data['date'], 'source' => $data['source'],
            'rate' => $rate, 'rate_date' => $row?->rate_date?->toDateString(),
        ]);
    }

    /** Add a rate (one per currency, source and date: 422 when it exists, edit it instead). */
    #[Response(201, type: 'array{status: int, message: string, data: ExchangeRate}')]
    public function store(Request $request)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));
        $request->merge(['currency_code' => strtoupper((string) $request->input('currency_code'))]);
        $data = $request->validate([
            'currency_code' => ['required', 'string', 'regex:/^[A-Z]{3}$/', Rule::notIn([strtoupper((string) config('accounting.currency.base', 'IDR'))])],
            'rate_date' => 'required|date_format:Y-m-d',
            'source' => ['required', Rule::in(array_column(ExchangeRateSource::cases(), 'value'))],
            'rate' => 'required|numeric|gt:0|max:999999999999',
            'reference' => 'nullable|string|max:255',
        ]);
        $exists = ExchangeRate::query()->where('currency_code', $data['currency_code'])->where('source', $data['source'])
            ->where('rate_date', '>=', $data['rate_date'])->where('rate_date', '<', Carbon::parse($data['rate_date'])->addDay()->toDateString())->exists();
        if ($exists) {
            throw ValidationException::withMessages(['rate_date' => [Trans::get('fx.errors.duplicate')]]);
        }

        return $this->successResponse(Trans::get('fx.responses.created'), ExchangeRate::create($data)->fresh(), 201);
    }

    /** Change a rate's value or reference (a revaluation already posted with it is not restated: rerun it with redo). */
    #[Response(200, type: 'array{status: int, message: string, data: ExchangeRate}')]
    public function update(Request $request, string $id)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));
        $rate = ExchangeRate::query()->findOrFail($id);
        $rate->fill($request->validate([
            'rate' => 'sometimes|numeric|gt:0|max:999999999999',
            'reference' => 'nullable|string|max:255',
        ]))->save();

        return $this->successResponse(Trans::get('fx.responses.updated'), $rate->fresh());
    }

    /** Delete a rate. */
    #[Response(200, type: 'array{status: int, message: string, data: null}')]
    public function destroy(Request $request, string $id)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));
        ExchangeRate::query()->findOrFail($id)->delete();

        return $this->successResponse(Trans::get('fx.responses.deleted'));
    }
}
