<?php

namespace ESolution\LaravelAccounting\Http\Controllers\Api;

use Dedoc\Scramble\Attributes\Response;
use ESolution\LaravelAccounting\Exceptions\TaxCodeInUseException;
use ESolution\LaravelAccounting\Http\Controllers\BaseController;
use ESolution\LaravelAccounting\Models\JournalTaxLine;
use ESolution\LaravelAccounting\Models\TaxCode;
use ESolution\LaravelAccounting\Services\AccountRoleService;
use ESolution\LaravelAccounting\Support\Tax\TaxIdentity;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Tax codes (acc_tax_codes), date-effective. A code version that has journal tax lines is never edited: POST a new
 * version of the same code with a later effective_from (the open previous version is closed the day before).
 */
class TaxCodeController extends BaseController
{
    /**
     * List tax code versions; filter by tax_type, code, or the versions in force on a date.
     */
    #[Response(200, type: 'array{status: int, message: string, data: list<TaxCode>}')]
    public function index(Request $request)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));
        $data = $request->validate([
            'tax_type' => ['nullable', Rule::in(TaxCode::TYPES)],
            'code' => 'nullable|string|max:40',
            'date' => 'nullable|date',
        ]);

        $query = TaxCode::query()->orderBy('code')->orderBy('effective_from');
        if (isset($data['tax_type'])) {
            $query->where('tax_type', $data['tax_type']);
        }
        if (isset($data['code'])) {
            $query->where('code', $data['code']);
        }
        if (isset($data['date'])) {
            $day = Carbon::parse($data['date'])->toDateString();
            $query->where('is_active', true)->whereDate('effective_from', '<=', $day)
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $day));
        }

        return $this->successResponse('Tax codes retrieved successfully', $query->get());
    }

    /**
     * Show one tax code version, with whether it is already used by journal tax lines.
     */
    #[Response(200, type: 'array{status: int, message: string, data: array{tax_code: TaxCode, is_used: bool}}')]
    public function show(Request $request, string $id)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));
        $code = TaxCode::query()->findOrFail($id);

        return $this->successResponse('Tax code retrieved successfully', ['tax_code' => $code, 'is_used' => $code->isUsed()]);
    }

    /**
     * Create a tax code, or a new version of an existing code (effective_from after the latest version's).
     */
    #[Response(201, type: 'array{status: int, message: string, data: TaxCode}')]
    public function store(Request $request)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));
        $data = $request->validate($this->rules(true));

        $created = DB::connection((new TaxCode)->getConnectionName())->transaction(function () use ($data) {
            $latest = TaxCode::query()->where('code', $data['code'])->orderByDesc('effective_from')->lockForUpdate()->first();
            $from = Carbon::parse($data['effective_from'])->startOfDay();
            if ($latest && $data['tax_type'] !== $latest->tax_type) {
                throw ValidationException::withMessages(['tax_type' => [__('accounting::tax.validation.version_type_locked', ['type' => $latest->tax_type])]]);
            }
            if ($latest && $from->lte($latest->effective_from)) {
                throw ValidationException::withMessages(['effective_from' => [__('accounting::tax.validation.version_after', ['date' => $latest->effective_from->toDateString()])]]);
            }
            // Versions are contiguous: no day without a version once the code exists.
            if ($latest && $latest->effective_to !== null && $latest->effective_to->copy()->addDay()->lt($from)) {
                throw ValidationException::withMessages(['effective_from' => [__('accounting::tax.validation.version_gap', ['date' => $latest->effective_to->copy()->addDay()->toDateString()])]]);
            }
            if ($latest && JournalTaxLine::query()->where('tax_code_id', $latest->id)->whereHas('journal', fn ($q) => $q->whereDate('trx_date', '>=', $from->toDateString()))->exists()) {
                throw ValidationException::withMessages(['effective_from' => [__('accounting::tax.validation.version_overlaps_lines')]]);
            }
            if ($latest && ($latest->effective_to === null || $latest->effective_to->gte($from))) {
                // Closing the previous version only narrows its range; its own fields stay untouched.
                $latest->effective_to = $from->copy()->subDay();
                $latest->save();
            }

            return TaxCode::create($data);
        });

        return $this->successResponse('Tax code created successfully', $created->fresh(), 201);
    }

    /**
     * Edit a tax code version that has no journal tax lines yet (409 TAX_CODE_IN_USE otherwise: add a version).
     */
    #[Response(200, type: 'array{status: int, message: string, data: TaxCode}')]
    public function update(Request $request, string $id)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));
        $code = TaxCode::query()->findOrFail($id);
        $data = $request->validate($this->rules(false));

        if ($code->isUsed()) {
            throw new TaxCodeInUseException($code->code);
        }
        $this->assertVersionChain($code, $data);
        $code->fill($data)->save();

        return $this->successResponse('Tax code updated successfully', $code->fresh());
    }

    /** An edit keeps the version chain intact: same tax type as the other versions, no gap or overlap with the next one. */
    protected function assertVersionChain(TaxCode $code, array $data): void
    {
        $siblings = TaxCode::query()->where('code', $code->code)->whereKeyNot($code->id);
        if (isset($data['tax_type']) && $data['tax_type'] !== $code->tax_type && $siblings->clone()->exists()) {
            throw ValidationException::withMessages(['tax_type' => [__('accounting::tax.validation.version_type_locked', ['type' => $code->tax_type])]]);
        }
        if (! array_key_exists('effective_to', $data)) {
            return;
        }
        $to = $data['effective_to'] === null ? null : Carbon::parse($data['effective_to'])->startOfDay();
        if ($to !== null && $to->lt($code->effective_from)) {
            throw ValidationException::withMessages(['effective_to' => [__('validation.after_or_equal', ['attribute' => 'effective_to', 'date' => $code->effective_from->toDateString()])]]);
        }
        $next = $siblings->clone()->whereDate('effective_from', '>', $code->effective_from->toDateString())->orderBy('effective_from')->first();
        if ($next !== null && ($to === null || ! $to->equalTo($next->effective_from->copy()->subDay()))) {
            throw ValidationException::withMessages(['effective_to' => [__('accounting::tax.validation.version_range_locked', ['date' => $next->effective_from->copy()->subDay()->toDateString()])]]);
        }
    }

    protected function rules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';
        $roles = array_keys(app(AccountRoleService::class)->catalog());

        return [
            'code' => $creating ? ['required', 'string', 'regex:/^[A-Z0-9_]{2,40}$/'] : ['prohibited'],
            'tax_type' => [$required, Rule::in(TaxCode::TYPES)],
            'scheme' => ['nullable', Rule::in(array_merge(TaxCode::PPN_SCHEMES, TaxCode::PPH_SCHEMES))],
            'name' => [$required, 'string', 'max:255'],
            'rate' => 'nullable|numeric|min:0|max:200',
            'dpp_numerator' => 'nullable|integer|min:1|required_with:dpp_denominator',
            'dpp_denominator' => 'nullable|integer|min:1|required_with:dpp_numerator',
            'base_percent' => 'sometimes|numeric|min:0|max:100',
            'no_npwp_multiplier' => 'sometimes|numeric|min:1|max:5',
            'coretax_object_code' => 'nullable|string|regex:/^\d{2}-\d{3}-\d{2}$/',
            'kode_transaksi' => 'nullable|string|in:01,02,03,04,05,06,07,08,09,10',
            'document_type' => ['nullable', Rule::in(TaxIdentity::DOCUMENT_TYPES)],
            'ppn_creditable' => 'nullable|boolean',
            'is_final' => 'sometimes|boolean',
            'gl_role' => ['nullable', Rule::in($roles)],
            'gl_role_input' => ['nullable', Rule::in($roles)],
            'params' => 'nullable|array',
            'effective_from' => $creating ? 'required|date' : 'prohibited',
            'effective_to' => $creating ? 'nullable|date|after_or_equal:effective_from' : 'nullable|date',
            'is_active' => 'sometimes|boolean',
            'source' => 'nullable|string|max:255',
        ];
    }
}
