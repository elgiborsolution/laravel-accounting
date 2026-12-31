<?php

namespace ESolution\LaravelAccounting\Http\Controllers\Api;

use Dedoc\Scramble\Attributes\Response;
use ElgiborSolution\Support\Http\ApiResponse;
use ESolution\LaravelAccounting\Http\Concerns\StreamsCsv;
use ESolution\LaravelAccounting\Http\Controllers\BaseController;
use ESolution\LaravelAccounting\Models\Subledger\BankMatch;
use ESolution\LaravelAccounting\Models\Subledger\BankReconciliation;
use ESolution\LaravelAccounting\Models\Subledger\BankStatementLine;
use ESolution\LaravelAccounting\Services\Subledger\BankReconciliationService;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Rekonsiliasi bank (5.1 G5b): sessions per bank/cash account x statement period, statement import, matching,
 * adjusting journals, Laporan Rekonsiliasi Bank (format=json|csv; csv also needs reports.export) and close.
 */
class BankReconciliationController extends BaseController
{
    use StreamsCsv;

    public function __construct(protected BankReconciliationService $reconciliations) {}

    /** Sessions (filter account_id, status). */
    public function index(Request $request)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));
        $data = $request->validate(['account_id' => 'nullable|uuid', 'status' => 'nullable|in:open,closed']);
        $perPage = min(max((int) $request->query('per_page', 15), 1), max((int) config('accounting.max_per_page', 100), 1));
        $page = BankReconciliation::query()
            ->when($data['account_id'] ?? null, fn ($q, $id) => $q->where('account_id', $id))
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->orderByDesc('period_start')->orderBy('id')->paginate($perPage);

        return ApiResponse::enabled() ? ApiResponse::paginated($page) : $page;
    }

    /** Open a session for a bank/cash account and statement period (no overlap per account). */
    #[Response(409, 'Period overlaps another session of the account, or an earlier session of it was reopened and is still open.', type: "array{status: int, message: string, code: 'ACCOUNTING_SUBLEDGER_STATE'|'ACCOUNTING_BANK_RECONCILIATION_EARLIER_REOPENED', errors: null, data: null}")]
    public function store(Request $request)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));
        $data = $request->validate([
            'account_id' => 'required|uuid',
            'period_start' => 'required|date_format:Y-m-d',
            'period_end' => 'required|date_format:Y-m-d|after_or_equal:period_start',
            'statement_closing_balance' => 'required|numeric',
            'statement_opening_balance' => 'nullable|numeric',
            'notes' => 'nullable|string|max:500',
        ]);

        return $this->successResponse(Trans::get('subledger.messages.session_created'), $this->reconciliations->create($data), 201);
    }

    /** Session with its statement lines and matches. */
    public function show(Request $request)
    {
        $session = BankReconciliation::query()->findOrFail($this->routeId($request, 'id'));

        return $this->successResponse(Trans::get('subledger.titles.bank_reconciliation'), $session->toArray() + [
            'statement_lines' => BankStatementLine::query()->where('reconciliation_id', $session->id)->orderBy('line_date')->orderBy('id')->get(),
            'matches' => BankMatch::query()->where('reconciliation_id', $session->id)->with(['statementLines', 'bookLines'])->orderBy('created_at')->orderBy('id')->get(),
        ]);
    }

    /** Import statement lines: CSV `file` with a `profile` (accounting.bank_reconciliation.profiles), or JSON `lines[]`. Duplicates are skipped; probable ones (no running balance) are listed in `possible_duplicates` — resend their line keys in `allow_duplicates` to import them. */
    public function import(Request $request)
    {
        $id = $this->routeId($request, 'id');
        $data = $request->validate([
            'file' => 'required_without:lines|file|max:10240',
            'profile' => ['nullable', 'string', Rule::in(array_keys((array) config('accounting.bank_reconciliation.profiles', [])))],
            'lines' => 'required_without:file|array|max:5000',
            'lines.*.date' => 'required_with:lines|date_format:Y-m-d',
            'lines.*.amount' => 'nullable|numeric',
            'lines.*.debit' => 'nullable|numeric|min:0',
            'lines.*.credit' => 'nullable|numeric|min:0',
            'lines.*.balance' => 'nullable|numeric',
            'lines.*.description' => 'nullable|string|max:500',
            'lines.*.reference' => 'nullable|string|max:100',
            'allow_duplicates' => 'nullable|array|max:5000',
            'allow_duplicates.*' => 'integer|min:0',
        ]);
        $result = $request->hasFile('file')
            ? $this->reconciliations->importFile($id, (string) $request->file('file')->getRealPath(), $data['profile'] ?? 'default', $data['allow_duplicates'] ?? [])
            : $this->reconciliations->importLines($id, $data['lines'], $data['allow_duplicates'] ?? []);

        return $this->successResponse(Trans::get('subledger.messages.imported', ['imported' => $result['imported'], 'duplicates' => $result['duplicates']]), $result, 201);
    }

    /** Auto-match by exact amount within accounting.bank_reconciliation.match_window_days, reference hits first. */
    public function autoMatch(Request $request)
    {
        return $this->successResponse(Trans::get('subledger.messages.auto_matched'), $this->reconciliations->autoMatch($this->routeId($request, 'id')));
    }

    /** Manual match: statement lines and posted bank-account journal lines with equal signed totals. */
    public function match(Request $request)
    {
        $id = $this->routeId($request, 'id');
        $data = $request->validate([
            'statement_line_ids' => 'present|array|max:500',
            'statement_line_ids.*' => 'uuid',
            'journal_entry_detail_ids' => 'present|array|max:500',
            'journal_entry_detail_ids.*' => 'uuid',
        ]);

        return $this->successResponse(Trans::get('subledger.messages.matched'), $this->reconciliations->match($id, $data['statement_line_ids'], $data['journal_entry_detail_ids']), 201);
    }

    /** Undo a match (open sessions only). */
    public function unmatch(Request $request)
    {
        $id = $this->routeId($request, 'id');
        $this->reconciliations->unmatch($id, $this->uuid((string) $request->route('matchId')));

        return $this->successResponse(Trans::get('subledger.messages.unmatched'));
    }

    /** Adjusting journal (biaya administrasi bank, pendapatan bunga, PPh final atas bunga) for an unmatched statement line, posted through roles and matched. */
    public function adjust(Request $request)
    {
        $id = $this->routeId($request, 'id');
        $data = $request->validate([
            'statement_line_id' => 'required|uuid',
            'type' => ['required', 'string', Rule::in(array_keys((array) config('accounting.bank_reconciliation.adjustments', [])))],
            'entity_id' => 'nullable|string|max:64',
            'branch_id' => 'nullable|string|max:64',
            'description' => 'nullable|string|max:255',
        ]);
        $journal = $this->reconciliations->adjust($id, $data['statement_line_id'], $data['type'], $data);

        return $this->successResponse(Trans::get('subledger.messages.adjusted'), $journal->setRelation('details', $journal->details()->get()), 201);
    }

    /** Close a reconciled session (difference zero); its matches are locked. */
    #[Response(404, 'Session not found (or not a UUID).', type: 'array{message: string}')]
    #[Response(409, 'Session already closed, or difference not zero.', type: "array{status: int, message: string, code: 'ACCOUNTING_SUBLEDGER_STATE', errors: null, data: null}")]
    public function close(Request $request)
    {
        return $this->successResponse(Trans::get('subledger.messages.closed'), $this->reconciliations->close($this->routeId($request, 'id')));
    }

    /**
     * Reopen the latest closed session of its account (5.3): `reason` required; matches are kept, the frozen report
     * moves to the reopen history. 409 ACCOUNTING_BANK_RECONCILIATION_NOT_CLOSED / _NOT_LATEST / _PERIOD_CLOSED.
     */
    #[Response(404, 'Session not found (or not a UUID).', type: 'array{message: string}')]
    #[Response(409, 'Reopen refused; or the reopen history table is not migrated (ACCOUNTING_SUBLEDGER_STATE).', type: "array{status: int, message: string, code: 'ACCOUNTING_BANK_RECONCILIATION_NOT_CLOSED'|'ACCOUNTING_BANK_RECONCILIATION_NOT_LATEST'|'ACCOUNTING_BANK_RECONCILIATION_PERIOD_CLOSED'|'ACCOUNTING_SUBLEDGER_STATE', errors: null, data: null}")]
    public function reopen(Request $request)
    {
        $id = $this->routeId($request, 'id');
        $data = $request->validate(['reason' => 'required|string|max:1000']);

        return $this->successResponse(Trans::get('subledger.messages.reopened'), $this->reconciliations->reopen($id, $data['reason']));
    }

    /** Change saldo menurut bank of an open session (5.4): statement_closing_balance and/or statement_opening_balance (null clears it). */
    #[Response(404, 'Session not found (or not a UUID).', type: 'array{message: string}')]
    #[Response(409, 'Session closed.', type: "array{status: int, message: string, code: 'ACCOUNTING_BANK_RECONCILIATION_CLOSED', errors: null, data: null}")]
    public function update(Request $request)
    {
        $id = $this->routeId($request, 'id');
        $data = $request->validate([
            'statement_closing_balance' => 'required_without:statement_opening_balance|numeric',
            'statement_opening_balance' => 'nullable|numeric',
        ]);

        return $this->successResponse(Trans::get('subledger.messages.balance_updated'), $this->reconciliations->updateStatementBalance($id, $data));
    }

    /** Correct an unmatched statement line of an open session (5.4): date, description, amount (signed, non-zero), reference, balance. */
    #[Response(404, 'Session or statement line not found (or not a UUID).', type: 'array{message: string}')]
    #[Response(409, 'Session closed, line matched (unmatch first) or line has an adjusting journal that is not reversed.', type: "array{status: int, message: string, code: 'ACCOUNTING_BANK_RECONCILIATION_CLOSED'|'ACCOUNTING_BANK_STATEMENT_LINE_MATCHED'|'ACCOUNTING_BANK_STATEMENT_LINE_ADJUSTED', errors: null, data: null}")]
    public function updateLine(Request $request)
    {
        $id = $this->routeId($request, 'id');
        $data = $request->validate([
            'date' => 'sometimes|required|date_format:Y-m-d',
            'amount' => 'sometimes|required|numeric',
            'description' => 'sometimes|nullable|string|max:500',
            'reference' => 'sometimes|nullable|string|max:100',
            'balance' => 'sometimes|nullable|numeric',
        ]);

        return $this->successResponse(Trans::get('subledger.messages.line_updated'), $this->reconciliations->updateLine($id, $this->uuid((string) $request->route('lineId')), $data));
    }

    /** Delete an unmatched statement line of an open session (5.4). */
    #[Response(404, 'Session or statement line not found (or not a UUID).', type: 'array{message: string}')]
    #[Response(409, 'Session closed, line matched (unmatch first) or line has an adjusting journal that is not reversed.', type: "array{status: int, message: string, code: 'ACCOUNTING_BANK_RECONCILIATION_CLOSED'|'ACCOUNTING_BANK_STATEMENT_LINE_MATCHED'|'ACCOUNTING_BANK_STATEMENT_LINE_ADJUSTED', errors: null, data: null}")]
    public function deleteLine(Request $request)
    {
        $id = $this->routeId($request, 'id');
        $this->reconciliations->deleteLine($id, $this->uuid((string) $request->route('lineId')));

        return $this->successResponse(Trans::get('subledger.messages.line_deleted'));
    }

    /** Laporan Rekonsiliasi Bank (live for open sessions, frozen for closed ones). */
    #[Response(200, type: 'array{status: int, message: string, data: array{report: string, title: string, statement_balance: string, deposits_in_transit: string, outstanding_payments: string, adjusted_bank_balance: string, book_balance: string, unrecorded_credits: string, unrecorded_debits: string, adjusted_book_balance: string, difference: string, outstanding_book_lines: list<array<string, mixed>>, unmatched_statement_lines: list<array<string, mixed>>}}')]
    public function report(Request $request)
    {
        $id = $this->routeId($request, 'id');
        $request->validate(['format' => 'nullable|in:json,csv']);
        $report = $this->reconciliations->report($id);

        if ($request->input('format') !== 'csv') {
            return $this->successResponse($report['title'], $report);
        }
        if (config('accounting.routes.authorize', true)) {
            $ability = config('accounting.permissions.reports.export');
            Gate::authorize(is_string($ability) && $ability !== '' ? $ability : 'accounting-unconfigured-permission');
        }

        $rows = [];
        foreach (['statement_balance', 'deposits_in_transit', 'outstanding_payments', 'adjusted_bank_balance', 'book_balance', 'unrecorded_credits', 'unrecorded_debits', 'adjusted_book_balance', 'difference'] as $key) {
            $rows[] = ['section' => Trans::get('subledger.bank.report.'.$key), 'amount' => $report[$key]];
        }
        foreach ($report['outstanding_book_lines'] as $line) {
            $rows[] = ['section' => Trans::get('subledger.bank.report.outstanding_line'), 'date' => $line['trx_date'], 'description' => $line['description'], 'reference' => $line['reference_no'] ?? $line['journal_no'], 'amount' => $line['amount']];
        }
        foreach ($report['unmatched_statement_lines'] as $line) {
            $rows[] = ['section' => Trans::get('subledger.bank.report.unmatched_line'), 'date' => $line['line_date'], 'description' => $line['description'], 'reference' => $line['reference'], 'amount' => $line['amount']];
        }
        $columns = ['section', 'date', 'description', 'reference', 'amount'];

        return $this->streamCsv('bank-reconciliation-'.$report['period_end'].'.csv', $columns, array_map(fn ($c) => Trans::get('subledger.bank.columns.'.$c), $columns), $rows);
    }

    protected function routeId(Request $request, string $name): string
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));

        return $this->uuid((string) $request->route($name));
    }

    /** Ids are UUIDs: anything else is not found (PostgreSQL would reject the comparison). */
    protected function uuid(string $id): string
    {
        abort_unless(Str::isUuid($id), 404);

        return $id;
    }
}
