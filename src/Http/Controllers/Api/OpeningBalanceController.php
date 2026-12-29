<?php

namespace ESolution\LaravelAccounting\Http\Controllers\Api;

use ESolution\LaravelAccounting\Http\Controllers\BaseController;
use ESolution\LaravelAccounting\Services\OpeningBalanceService;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Http\Request;

class OpeningBalanceController extends BaseController
{
    /**
     * Post opening balances (saldo awal) at a cut-over date: one OPENING_BALANCE journal per entity / branch / date.
     *
     * Send `lines[]` (JSON) or a CSV `file` (columns account_code, debit, credit, optional description, project_id,
     * cost_center_id, counterparty_type, counterparty_id). The same lines again return the posted journal (200);
     * different lines answer 409 unless `replace` is true (the old journal is reversed on its own date).
     * Validation errors are keyed `lines.<n>` with n = the line (CSV: file line number, JSON: 1-based index).
     */
    public function store(Request $request, $tenantId = null)
    {
        $this->initializeTenantIfNeeded($tenantId);

        $validated = $request->validate([
            'date' => 'required|date_format:Y-m-d',
            'entity_id' => 'nullable|string|max:64',
            'branch_id' => 'nullable|string|max:64',
            'replace' => 'nullable|boolean',
            'dry_run' => 'nullable|boolean',
            'file' => 'required_without:lines|file|mimes:csv,txt|max:10240',
            'lines' => 'required_without:file|array|min:1|max:10000',
            'lines.*.account_code' => 'nullable|string|max:50',
            'lines.*.debit' => 'nullable|numeric|min:0',
            'lines.*.credit' => 'nullable|numeric|min:0',
            'lines.*.description' => 'nullable|string|max:255',
            'lines.*.project_id' => 'nullable|string|max:64',
            'lines.*.cost_center_id' => 'nullable|string|max:64',
            'lines.*.counterparty_type' => 'nullable|string|max:50',
            'lines.*.counterparty_id' => 'nullable|string|max:64',
        ]);

        $lines = $request->hasFile('file')
            ? OpeningBalanceService::linesFromCsv((string) $request->file('file')->getRealPath())
            : array_map(fn ($line, $i) => ['line' => $i + 1] + array_map(fn ($v) => is_scalar($v) ? (string) $v : null, (array) $line), $validated['lines'], array_keys($validated['lines']));

        $result = app(OpeningBalanceService::class)->import($lines, $validated['date'], [
            'entity_id' => $validated['entity_id'] ?? null,
            'branch_id' => $validated['branch_id'] ?? null,
            'replace' => (bool) ($validated['replace'] ?? false),
            'dry_run' => (bool) ($validated['dry_run'] ?? false),
        ]);

        $journal = $result['journal'];

        return $this->successResponse(Trans::get('integration.opening_balance.result.'.$result['status'], [
            'journal' => $journal->journal_no ?? '-', 'debit' => $result['total_debit'], 'credit' => $result['total_credit'],
            'difference' => $result['difference'], 'lines' => $result['lines'],
        ]), [
            'status' => $result['status'],
            'journal' => $journal ? ['id' => $journal->id, 'journal_no' => $journal->journal_no, 'trx_date' => $journal->trx_date->toDateString(), 'status' => $journal->status->value] : null,
            'total_debit' => $result['total_debit'],
            'total_credit' => $result['total_credit'],
            'difference' => $result['difference'],
            'lines' => $result['lines'],
        ], in_array($result['status'], ['created', 'replaced'], true) ? 201 : 200);
    }
}
