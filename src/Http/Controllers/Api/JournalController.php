<?php

namespace ESolution\LaravelAccounting\Http\Controllers\Api;

use Dedoc\Scramble\Attributes\QueryParameter;
use Dedoc\Scramble\Attributes\Response;
use ElgiborSolution\Support\Http\ApiResponse;
use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Http\Controllers\BaseController;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Repositories\JournalRepository;
use ESolution\LaravelAccounting\Services\JournalService;
use ESolution\LaravelAccounting\Support\AccountingCache;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class JournalController extends BaseController
{
    protected $cacheKey = 'acc_journals';

    /**
     * Create a balanced manual journal: posted immediately unless `post` is false (draft).
     *
     * Idempotent with an `idempotency_key` (body) or `Idempotency-Key` header: a repeat returns the first
     * journal with status 200 instead of 201 and writes nothing.
     */
    public function store(Request $request, $tenantId = null)
    {
        $this->initializeTenantIfNeeded($tenantId);

        $validated = $request->validate($this->manualRules() + [
            'post' => 'nullable|boolean',
            'idempotency_key' => 'nullable|string|max:191',
        ]);

        $journal = app(JournalService::class)->journalManual($validated + ['idempotency_key' => $this->idempotencyKey($request)]);

        return $this->journalCreated($journal, 'Manual journal created successfully');
    }

    /**
     * Create a journal from an accounting service's account mappings (same as JournalService::journalByMapping()).
     *
     * Idempotent with an `idempotency_key` (body) or `Idempotency-Key` header (200 on a repeat).
     */
    public function storeMapped(Request $request, $tenantId = null)
    {
        $this->initializeTenantIfNeeded($tenantId);

        $validated = $request->validate([
            'service_code' => 'required|string|max:100',
            'trx_date' => 'nullable|date',
            'source_type' => ['nullable', 'string', 'max:100', function ($attribute, $value, $fail) {
                if (JournalService::isReservedSourceType($value)) {
                    $fail(Trans::get('messages.source_type_reserved', ['type' => strtoupper(trim((string) $value))]));
                }
            }],
            'source_id' => 'nullable|string|max:64',
            'reference_no' => 'nullable|string|max:100',
            'description' => 'nullable|string',
            'post' => 'nullable|boolean',
            'idempotency_key' => 'nullable|string|max:191',
            'entity_id' => 'nullable|string|max:64',
            'branch_id' => 'nullable|string|max:64',
            'items' => 'required|array|min:1',
            'items.*.mapping_key' => 'required|string|max:150',
            'items.*.amount' => 'nullable|required_without:items.*.amount_foreign|numeric|min:0',
            'items.*.account_id' => ['nullable', Account::existsRule()],
            'items.*.description' => 'nullable|string',
            // Tax lines (faktur / bupot data): fields validated by TaxLineData inside journalByMapping().
            'items.*.tax_lines' => 'nullable|array|max:20',
            'items.*.tax_lines.*' => 'array',
        ] + $this->lineDimensionRules('items'));

        $journal = app(JournalService::class)->journalByMapping($validated + ['idempotency_key' => $this->idempotencyKey($request)]);

        return $this->journalCreated($journal, Trans::get('messages.journal_saved'));
    }

    /**
     * List journal entries (paginated, newest first).
     */
    #[QueryParameter('per_page', 'Rows per page (1 to `accounting.max_per_page`).', type: 'int', default: 15)]
    #[QueryParameter('status', 'draft, posted or reversed.', type: 'string')]
    #[QueryParameter('entity_id', 'Only journals of this entity.', type: 'string')]
    #[QueryParameter('branch_id', 'Only journals of this branch.', type: 'string')]
    #[Response(200, 'Laravel paginator (not wrapped in status/message/data).', type: 'LengthAwarePaginator<int, JournalEntry>')]
    public function index(Request $request, $tenantId = null)
    {
        $this->initializeTenantIfNeeded($tenantId);

        $request->validate([
            'status' => ['nullable', Rule::in(array_column(JournalStatus::cases(), 'value'))],
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'entity_id' => 'nullable|string|max:64',
            'branch_id' => 'nullable|string|max:64',
        ]);

        $page = $request->query('page', 1);
        $perPage = min(max((int) $request->query('per_page', 15), 1), max((int) config('accounting.max_per_page', 100), 1));
        $search = $request->query('search');
        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');
        $status = $request->query('status');
        $dimensions = array_filter($request->only(['entity_id', 'branch_id']), fn ($value) => is_string($value) && $value !== '');

        $cacheParams = md5(json_encode([$page, $perPage, $search, $startDate, $endDate, $status, $dimensions]));
        $cacheKey = "index_{$cacheParams}";

        $journals = AccountingCache::remember($this->getCacheTags($tenantId), $cacheKey, function () use ($search, $startDate, $endDate, $status, $perPage, $dimensions) {
            $data = JournalEntry::query()
                // Grouped: the other filters must apply to every search branch.
                ->when(is_string($search) && $search !== '', function ($query) use ($search) {
                    $query->where(fn ($q) => $q->where('journal_no', 'like', "%{$search}%")
                        ->orWhere('reference_no', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%"));
                })
                // Plain comparisons keep the trx_date index usable.
                ->when($startDate, fn ($query, $startDate) => $query->where('trx_date', '>=', \Illuminate\Support\Carbon::parse($startDate)->toDateString()))
                ->when($endDate, fn ($query, $endDate) => $query->where('trx_date', '<', \Illuminate\Support\Carbon::parse($endDate)->addDay()->toDateString()))
                ->when($status, fn ($query, $status) => $query->where('status', $status))
                ->when($dimensions !== [], fn ($query) => $query->where($dimensions))
                ->orderBy('trx_date', 'desc')
                ->orderBy('journal_no', 'desc')
                ->paginate($perPage);

            $data->setCollection(
                $data->getCollection()->map(fn (JournalEntry $journal) => app(JournalRepository::class)->loadService($journal))
            );

            return $data;
        }, now()->addHours(24));

        return ApiResponse::enabled() ? ApiResponse::paginated($journals) : $journals;
    }

    /**
     * Show a journal entry with its lines.
     */
    #[Response(200, type: 'array{status: int, message: string, data: JournalEntry}')]
    public function show(Request $request, $tenantId = null, $id = null)
    {
        [$tenantId, $id] = $this->routeIds($tenantId, $id);
        $this->initializeTenantIfNeeded($tenantId);

        $journal = AccountingCache::remember($this->getCacheTags($tenantId), "show_{$id}", function () use ($id) {
            $entry = JournalEntry::findOrFail($id);

            return app(JournalRepository::class)->attachViewRelations($entry);
        });

        return $this->successResponse('Journal retrieved successfully', $journal);
    }

    /**
     * Replace a draft journal's header and lines (posted journals are immutable: 409).
     */
    #[Response(200, type: 'array{status: int, message: string, data: JournalEntry}')]
    public function update(Request $request, $tenantId = null, $id = null)
    {
        [$tenantId, $id] = $this->routeIds($tenantId, $id);
        $this->initializeTenantIfNeeded($tenantId);

        $validated = $request->validate($this->manualRules());
        $journal = app(JournalService::class)->updateDraft($id, $validated);

        return $this->successResponse(Trans::get('messages.journal_updated'), $journal);
    }

    /**
     * Delete a draft journal (posted journals are immutable: 409).
     */
    public function destroy(Request $request, $tenantId = null, $id = null)
    {
        [$tenantId, $id] = $this->routeIds($tenantId, $id);
        $this->initializeTenantIfNeeded($tenantId);

        app(JournalService::class)->deleteDraft($id);

        return $this->successResponse(Trans::get('messages.journal_deleted'));
    }

    /**
     * Post a draft journal. Posting an already posted journal returns it unchanged.
     */
    public function post(Request $request, $tenantId = null, $id = null)
    {
        [$tenantId, $id] = $this->routeIds($tenantId, $id);
        $this->initializeTenantIfNeeded($tenantId);

        $journal = app(JournalService::class)->post($id);

        return $this->successResponse(Trans::get('messages.journal_posted'), $this->summary($journal));
    }

    /**
     * Reverse a posted journal with an opposite entry; the original becomes status `reversed`.
     *
     * `date`: original | today | next_open_period | a date (YYYY-MM-DD). Default today; a journal with tax lines
     * defaults to original while its period is open, else next_open_period.
     */
    public function reverse(Request $request, $tenantId = null, $id = null)
    {
        [$tenantId, $id] = $this->routeIds($tenantId, $id);
        $this->initializeTenantIfNeeded($tenantId);

        $validated = $request->validate([
            'reason' => 'required|string|max:1000',
            'date' => ['nullable', 'string', function ($attribute, $value, $fail) {
                if (! in_array($value, ['original', 'today', 'next_open_period'], true)
                    && ! (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $value) && strtotime((string) $value))) {
                    $fail(Trans::get('messages.reversal_date_invalid'));
                }
            }],
            'tax_document' => 'nullable|array',
            'tax_document.type' => 'nullable|in:pembatalan,nota_retur',
            'tax_document.number' => 'nullable|string|max:40',
            'tax_document.date' => 'nullable|date',
        ]);

        $reversal = app(JournalService::class)->reverse($id, $validated['reason'], $validated['date'] ?? null, array_intersect_key($validated, ['tax_document' => true]));

        return $this->successResponse('Journal reversed successfully', [
            'original_journal_id' => $id,
            'reversal_journal_id' => $reversal->id,
        ], 201);
    }

    /** Validation of manual journal input (store and draft update). */
    protected function manualRules(): array
    {
        return [
            'trx_date' => 'required|date',
            'reference_no' => 'nullable|string|max:100',
            'description' => 'nullable|string',
            'entity_id' => 'nullable|string|max:64',
            'branch_id' => 'nullable|string|max:64',
            'details' => 'required|array|min:2',
            'details.*.account_id' => ['required', Account::existsRule()],
            'details.*.type' => 'required|in:D,K',
            'details.*.amount' => 'nullable|required_without:details.*.amount_foreign|numeric|gt:0',
            'details.*.description' => 'nullable|string',
            // Draft update: tax lines of each line (validated by TaxLineData; required when the draft has some).
            'details.*.tax_lines' => 'sometimes|array',
        ] + $this->lineDimensionRules('details');
    }

    protected function lineDimensionRules(string $lines): array
    {
        return [
            "{$lines}.*.project_id" => 'nullable|string|max:64',
            "{$lines}.*.cost_center_id" => 'nullable|string|max:64',
            "{$lines}.*.counterparty_type" => "nullable|required_with:{$lines}.*.counterparty_id|string|max:50",
            "{$lines}.*.counterparty_id" => 'nullable|string|max:64',
            "{$lines}.*.currency_code" => 'nullable|string|size:3|alpha',
            "{$lines}.*.exchange_rate" => 'nullable|numeric|gt:0',
            "{$lines}.*.amount_foreign" => $lines === 'details' ? 'nullable|numeric|gte:0' : 'nullable|numeric|gt:0',
        ];
    }

    protected function idempotencyKey(Request $request): ?string
    {
        $key = $request->input('idempotency_key') ?? $request->header('Idempotency-Key');

        return is_string($key) && $key !== '' ? $key : null;
    }

    /** 201 for a new journal, 200 when the idempotency key returned an existing one. */
    protected function journalCreated(JournalEntry $journal, string $message)
    {
        return $journal->wasRecentlyCreated
            ? $this->successResponse($message, $this->summary($journal), 201)
            : $this->successResponse(Trans::get('messages.journal_replayed'), $this->summary($journal), 200);
    }

    protected function summary(JournalEntry $journal): array
    {
        return [
            'id' => $journal->id,
            'journal_no' => $journal->journal_no,
            'trx_date' => $journal->trx_date->toDateString(),
            'reference_no' => $journal->reference_no,
            'status' => $journal->status->value,
        ];
    }

    /** Tenant routes pass {tenantId} first. */
    protected function routeIds($tenantId, $id): array
    {
        [$tenantId, $id] = $id === null ? [null, $tenantId] : [$tenantId, $id];

        // Journal ids are UUIDs: anything else is not found (PostgreSQL would reject the uuid comparison with a 500).
        abort_unless(\Illuminate\Support\Str::isUuid((string) $id), 404);

        return [$tenantId, $id];
    }
}
