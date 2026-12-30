<?php

namespace ESolution\LaravelAccounting\Http\Controllers\Api;

use Dedoc\Scramble\Attributes\Response;
use ElgiborSolution\Support\Http\ApiResponse;
use ESolution\LaravelAccounting\Http\Concerns\StreamsCsv;
use ESolution\LaravelAccounting\Http\Controllers\BaseController;
use ESolution\LaravelAccounting\Models\Subledger\OpenItem;
use ESolution\LaravelAccounting\Services\Subledger\OpenItemService;
use ESolution\LaravelAccounting\Services\Subledger\SubledgerReportService;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * AR/AP subledger (5.1 G5b): Umur Piutang / Utang, Kartu Piutang / Utang, open items and allocations. Reports accept
 * format=json|csv; csv also needs the reports.export permission.
 */
class SubledgerController extends BaseController
{
    use StreamsCsv;

    public function __construct(protected SubledgerReportService $reports, protected OpenItemService $openItems) {}

    /** Umur Piutang: open receivables as of a date by counterparty and days past due. */
    #[Response(200, type: 'array{status: int, message: string, data: array{report: string, title: string, as_of: string, buckets: list<array{key: string, label: string}>, rows: list<array<string, mixed>>, totals: array<string, string>}}')]
    public function receivableAging(Request $request)
    {
        return $this->aging($request, OpenItem::RECEIVABLE);
    }

    /** Umur Utang: open payables as of a date by counterparty and days past due. */
    #[Response(200, type: 'array{status: int, message: string, data: array{report: string, title: string, as_of: string, buckets: list<array{key: string, label: string}>, rows: list<array<string, mixed>>, totals: array<string, string>}}')]
    public function payableAging(Request $request)
    {
        return $this->aging($request, OpenItem::PAYABLE);
    }

    /** Kartu Piutang: statement of account of one customer. */
    #[Response(200, type: 'array{status: int, message: string, data: array{report: string, title: string, counterparty_id: string, from: string, to: string, opening_balance: string, rows: list<array<string, mixed>>, totals: array<string, string>}}')]
    public function receivableStatement(Request $request)
    {
        return $this->statement($request, OpenItem::RECEIVABLE);
    }

    /** Kartu Utang: statement of account of one supplier. */
    #[Response(200, type: 'array{status: int, message: string, data: array{report: string, title: string, counterparty_id: string, from: string, to: string, opening_balance: string, rows: list<array<string, mixed>>, totals: array<string, string>}}')]
    public function payableStatement(Request $request)
    {
        return $this->statement($request, OpenItem::PAYABLE);
    }

    /** Open receivable items (status=open, default) or all items. */
    public function receivableItems(Request $request)
    {
        return $this->items($request, OpenItem::RECEIVABLE);
    }

    /** Open payable items (status=open, default) or all items. */
    public function payableItems(Request $request)
    {
        return $this->items($request, OpenItem::PAYABLE);
    }

    /** Set the due date and/or document reference of an open item (settles by the new reference). */
    public function updateItem(Request $request)
    {
        $id = $this->routeId($request, 'id');
        $data = $request->validate(['due_date' => 'sometimes|date_format:Y-m-d', 'document_ref' => 'sometimes|nullable|string|max:100']);

        return $this->successResponse(Trans::get('subledger.messages.item_updated'), $this->openItems->update($id, $data));
    }

    /** Allocate (settle) a debit item with a credit item of the same account and counterparty; amount defaults to the smaller open amount. */
    public function allocate(Request $request)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));
        $data = $request->validate([
            'debit_item_id' => 'required|uuid',
            'credit_item_id' => 'required|uuid',
            'amount' => 'nullable|numeric|gt:0',
        ]);

        return $this->successResponse(Trans::get('subledger.messages.allocated'), $this->openItems->allocate($data['debit_item_id'], $data['credit_item_id'], isset($data['amount']) ? (string) $data['amount'] : null), 201);
    }

    /** Release an allocation (both items reopen) from a date (default today). */
    public function release(Request $request)
    {
        $id = $this->routeId($request, 'id');
        $data = $request->validate(['date' => 'nullable|date_format:Y-m-d']);

        return $this->successResponse(Trans::get('subledger.messages.released'), $this->openItems->release($id, $data['date'] ?? null));
    }

    // ------------------------------------------------------------------ internals

    protected function aging(Request $request, string $kind)
    {
        $data = $this->input($request, [
            'as_of' => 'nullable|date_format:Y-m-d',
            'buckets' => 'nullable|string|max:100',
            'detail' => 'nullable|boolean',
        ]);
        $buckets = isset($data['buckets']) ? array_map('trim', explode(',', $data['buckets'])) : null;
        $report = $this->reports->aging($kind, $data['as_of'] ?? now()->toDateString(), $this->filters($data), $buckets, (bool) ($data['detail'] ?? false));

        if (! $this->wantsCsv($request)) {
            return $this->successResponse($report['title'], $report);
        }
        $columns = array_merge(['counterparty_type', 'counterparty_id'], array_column($report['buckets'], 'key'), ['unapplied', 'total']);
        $captions = array_merge([Trans::get('subledger.columns.counterparty_type'), Trans::get('subledger.columns.counterparty_id')], array_column($report['buckets'], 'label'), [Trans::get('subledger.columns.unapplied'), Trans::get('subledger.columns.total')]);
        $rows = $report['rows'];
        $rows[] = ['counterparty_type' => Trans::get('subledger.columns.total')] + $report['totals'];

        return $this->streamCsv($report['report'].'-'.$report['as_of'].'.csv', $columns, $captions, $rows);
    }

    protected function statement(Request $request, string $kind)
    {
        $data = $this->input($request, [
            'counterparty_id' => 'required|string|max:64',
            'from' => 'required|date_format:Y-m-d',
            'to' => 'required|date_format:Y-m-d|after_or_equal:from',
        ]);
        $report = $this->reports->statementOfAccount($kind, $data['counterparty_id'], $data['from'], $data['to'], array_diff_key($this->filters($data), ['counterparty_id' => true]));

        if (! $this->wantsCsv($request)) {
            return $this->successResponse($report['title'], $report);
        }
        $columns = ['trx_date', 'journal_no', 'document_ref', 'description', 'due_date', 'debit', 'credit', 'balance'];
        $captions = array_map(fn ($c) => Trans::get('subledger.columns.'.$c), $columns);
        $rows = [['description' => Trans::get('subledger.columns.opening_balance'), 'balance' => $report['opening_balance']], ...$report['rows'],
            ['description' => Trans::get('subledger.columns.closing_balance'), 'debit' => $report['totals']['debit'], 'credit' => $report['totals']['credit'], 'balance' => $report['totals']['closing_balance']]];

        return $this->streamCsv($report['report'].'-'.$report['counterparty_id'].'.csv', $columns, $captions, $rows);
    }

    protected function items(Request $request, string $kind)
    {
        $data = $this->input($request, ['status' => 'nullable|in:open,all']);
        $perPage = min(max((int) $request->query('per_page', 15), 1), max((int) config('accounting.max_per_page', 100), 1));
        $query = $this->reports->items($kind, $this->filters($data))
            ->when(($data['status'] ?? 'open') === 'open', fn ($q) => $q->where('open_amount', '<>', 0))
            ->orderBy('due_date')->orderBy('id');
        $page = $query->paginate($perPage);

        return ApiResponse::enabled() ? ApiResponse::paginated($page) : $page;
    }

    protected function input(Request $request, array $rules): array
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));

        return $request->validate($rules + [
            'format' => 'nullable|in:json,csv',
            'entity_id' => 'nullable|string|max:64',
            'branch_id' => 'nullable|string|max:64',
            'account_id' => 'nullable|uuid',
            'counterparty_type' => 'nullable|string|max:100',
            'counterparty_id' => 'nullable|string|max:64',
        ]);
    }

    /** Tenant first, then the route id (a UUID; anything else is not found, PostgreSQL would reject the comparison). */
    protected function routeId(Request $request, string $name): string
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));
        $id = (string) $request->route($name);
        abort_unless(\Illuminate\Support\Str::isUuid($id), 404);

        return $id;
    }

    protected function filters(array $data): array
    {
        return array_intersect_key($data, array_flip(SubledgerReportService::FILTERS));
    }

    protected function wantsCsv(Request $request): bool
    {
        if ($request->input('format') !== 'csv') {
            return false;
        }
        if (config('accounting.routes.authorize', true)) {
            $ability = config('accounting.permissions.reports.export');
            Gate::authorize(is_string($ability) && $ability !== '' ? $ability : 'accounting-unconfigured-permission');
        }

        return true;
    }
}
