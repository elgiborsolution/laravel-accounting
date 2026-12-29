<?php

namespace ESolution\LaravelAccounting\Http\Controllers\Api;

use Dedoc\Scramble\Attributes\Response;
use ESolution\LaravelAccounting\Http\Controllers\BaseController;
use ESolution\LaravelAccounting\Services\StatementService;
use ESolution\LaravelAccounting\Support\Coa\CoaTemplate;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * SAK statements (5.0). Every endpoint accepts format=json|csv (csv needs the reports.export permission)
 * and the dimension filters entity_id, branch_id, project_id, cost_center_id (422 when the journal schema
 * has no such column yet).
 */
class StatementController extends BaseController
{
    public function __construct(protected StatementService $statements) {}

    /**
     * Statement set required for a reporting tier.
     */
    #[Response(200, type: 'array{status: int, message: string, data: array{tier: string, statements: list<array{key: string, title: string}>}}')]
    public function index(Request $request)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));
        $data = $request->validate(['tier' => 'nullable|in:'.implode(',', CoaTemplate::TIERS)]);
        $tier = $data['tier'] ?? (string) config('accounting.coa.tier', 'sak_ep');

        return $this->successResponse('Statements retrieved successfully', ['tier' => $tier, 'statements' => $this->statements->statementSet($tier)]);
    }

    /**
     * Laporan Posisi Keuangan as of a date, with a comparative column (default: end of the previous fiscal year).
     */
    #[Response(200, type: 'array{status: int, message: string, data: array{statement: string, title: string, tier: string, columns: array<string, mixed>, rows: list<array<string, mixed>>, totals: array<string, mixed>, checks: array<string, mixed>}}')]
    public function financialPosition(Request $request)
    {
        $data = $this->input($request, ['as_of' => 'required|date', 'compare_as_of' => 'nullable|date']);

        return $this->respond($request, $this->statements->financialPosition($data['as_of'], $data['compare_as_of'] ?? null, $data, $data['tier'] ?? null));
    }

    /**
     * Laporan Laba Rugi dan Penghasilan Komprehensif Lain (SAK EMKM: Laporan Laba Rugi) for a period.
     */
    #[Response(200, type: 'array{status: int, message: string, data: array{statement: string, title: string, tier: string, columns: array<string, mixed>, rows: list<array<string, mixed>>, totals: array<string, mixed>, checks: array<string, mixed>}}')]
    public function profitOrLoss(Request $request)
    {
        $data = $this->input($request, $this->periodRules());

        return $this->respond($request, $this->statements->profitOrLoss($data['start_date'], $data['end_date'], $data['compare_start_date'] ?? null, $data['compare_end_date'] ?? null, $data, $data['tier'] ?? null));
    }

    /**
     * Laporan Perubahan Ekuitas for a period (components: modal, saldo laba, PKL).
     */
    #[Response(200, type: 'array{status: int, message: string, data: array{statement: string, title: string, components: list<array{key: string, label: string}>, rows: list<array<string, mixed>>, totals: array<string, mixed>, checks: array<string, mixed>}}')]
    public function changesInEquity(Request $request)
    {
        $data = $this->input($request, $this->periodRules());

        return $this->respond($request, $this->statements->changesInEquity($data['start_date'], $data['end_date'], $data['compare_start_date'] ?? null, $data['compare_end_date'] ?? null, $data, $data['tier'] ?? null));
    }

    /**
     * Laporan Arus Kas, indirect (default) or direct method, classified from account cash-flow tags.
     */
    #[Response(200, type: 'array{status: int, message: string, data: array{statement: string, title: string, method: string, rows: list<array<string, mixed>>, totals: array<string, mixed>, checks: array<string, mixed>}}')]
    public function cashFlow(Request $request)
    {
        $data = $this->input($request, $this->periodRules() + ['method' => 'nullable|in:indirect,direct']);

        return $this->respond($request, $this->statements->cashFlow($data['start_date'], $data['end_date'], $data['method'] ?? 'indirect', $data['compare_start_date'] ?? null, $data['compare_end_date'] ?? null, $data, $data['tier'] ?? null));
    }

    /**
     * Neraca Saldo: saldo awal, mutasi debit, mutasi kredit, saldo akhir per account.
     */
    #[Response(200, type: 'array{status: int, message: string, data: array{statement: string, title: string, rows: list<array<string, mixed>>, totals: array<string, string>, checks: array{is_balanced: bool}}}')]
    public function trialBalance(Request $request)
    {
        $data = $this->input($request, ['start_date' => 'required|date', 'end_date' => 'required|date|after_or_equal:start_date']);

        return $this->respond($request, $this->statements->trialBalance($data['start_date'], $data['end_date'], $data));
    }

    /**
     * Buku Besar of one account (headers include their sub-accounts), paginated with a running balance.
     */
    #[Response(200, type: 'array{status: int, message: string, data: array{statement: string, account: array<string, mixed>, opening_balance: string, closing_balance: string, rows: list<array<string, mixed>>, meta: array{current_page: int, per_page: int, total: int, last_page: int}}}')]
    public function generalLedger(Request $request)
    {
        $data = $this->input($request, [
            'account_id' => 'required|uuid',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:'.(int) config('accounting.statements.max_per_page', 500),
        ]);

        return $this->respond($request, $this->statements->generalLedger($data['account_id'], $data['start_date'], $data['end_date'], (int) ($data['page'] ?? 1), (int) ($data['per_page'] ?? 100), $data));
    }

    /**
     * Jurnal Umum: posted journals with their lines, paginated.
     */
    #[Response(200, type: 'array{status: int, message: string, data: array{statement: string, rows: list<array<string, mixed>>, totals: array{debit: string, credit: string}, meta: array{current_page: int, per_page: int, total: int, last_page: int}}}')]
    public function generalJournal(Request $request)
    {
        $data = $this->input($request, [
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:'.(int) config('accounting.statements.max_per_page', 500),
        ]);

        return $this->respond($request, $this->statements->generalJournal($data['start_date'], $data['end_date'], (int) ($data['page'] ?? 1), (int) ($data['per_page'] ?? 50), $data));
    }

    protected function periodRules(): array
    {
        return [
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'compare_start_date' => 'nullable|required_with:compare_end_date|date',
            'compare_end_date' => 'nullable|required_with:compare_start_date|date|after_or_equal:compare_start_date',
        ];
    }

    protected function input(Request $request, array $rules): array
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));

        return $request->validate($rules + [
            'tier' => 'nullable|in:'.implode(',', CoaTemplate::TIERS),
            'format' => 'nullable|in:json,csv',
            'entity_id' => 'nullable|string|max:64',
            'branch_id' => 'nullable|string|max:64',
            'project_id' => 'nullable|string|max:64',
            'cost_center_id' => 'nullable|string|max:64',
        ]);
    }

    protected function respond(Request $request, array $statement)
    {
        if ($request->input('format') !== 'csv') {
            return $this->successResponse(($statement['title'] ?? 'Statement').' retrieved successfully', $statement);
        }

        if (config('accounting.routes.authorize', true)) {
            $ability = config('accounting.permissions.reports.export');
            Gate::authorize(is_string($ability) && $ability !== '' ? $ability : 'accounting-unconfigured-permission');
        }

        return $this->csv($statement);
    }

    /** One CSV line per row (journal lines expanded), columns = union of the flattened row keys. */
    protected function csv(array $statement): StreamedResponse
    {
        $lines = [];
        foreach ($statement['rows'] as $row) {
            if (isset($row['lines']) && is_array($row['lines'])) {
                $header = Arr::except($row, ['lines']);
                foreach ($row['lines'] as $line) {
                    $lines[] = Arr::dot($header + ['line' => $line]);
                }

                continue;
            }
            $lines[] = Arr::dot($row);
        }
        $columns = array_values(array_unique(array_merge(...array_map('array_keys', $lines ?: [[]]))));
        $filename = $statement['statement'].'-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($columns, $lines) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // BOM: spreadsheet apps read UTF-8 correctly
            fputcsv($out, array_map(fn (string $column) => $this->caption($column), $columns), escape: '');
            foreach ($lines as $line) {
                fputcsv($out, array_map(fn (string $column) => $this->cell($line[$column] ?? ''), $columns), escape: '');
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Header caption of a flattened key (amounts.current -> "Periode Berjalan"), in accounting.default_language. */
    protected function caption(string $column): string
    {
        $locale = (string) config('accounting.default_language', 'id');
        $parts = [];
        foreach (explode('.', $column) as $segment) {
            foreach (['columns', 'changes_in_equity'] as $group) {
                $key = "accounting::reports.{$group}.{$segment}";
                if (($label = __($key, [], $locale)) !== $key) {
                    break;
                }
                $label = $segment;
            }
            if ($label !== '') {
                $parts[] = $label;
            }
        }

        return implode(' - ', $parts);
    }

    /** Neutralise spreadsheet formula injection in text cells, also behind leading whitespace (amounts are plain decimals). */
    protected function cell(mixed $value): string
    {
        $value = is_array($value) ? '' : (is_bool($value) ? ($value ? '1' : '0') : (string) $value);
        $first = ltrim($value, " \t\r\n")[0] ?? '';
        $risky = in_array($first, ['=', '+', '@'], true) || ($first === '-' && ! is_numeric($value)) || ($value !== '' && in_array($value[0], ["\t", "\r"], true));

        return $risky ? "'".$value : $value;
    }
}
