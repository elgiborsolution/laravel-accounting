<?php

namespace ESolution\LaravelAccounting\Http\Controllers\Api;

use Closure;
use Dedoc\Scramble\Attributes\Response;
use ESolution\LaravelAccounting\Http\Concerns\ExportsDocuments;
use ESolution\LaravelAccounting\Http\Concerns\StreamsCsv;
use ESolution\LaravelAccounting\Http\Controllers\BaseController;
use ESolution\LaravelAccounting\Services\StatementService;
use ESolution\LaravelAccounting\Support\Coa\CoaTemplate;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * SAK statements (5.0). Every endpoint accepts format=json|csv|xlsx|pdf (csv/xlsx/pdf need the reports.export
 * permission; xlsx/pdf need the optional phpoffice/phpspreadsheet / dompdf/dompdf, docs/exports.md)
 * and the dimension filters entity_id, branch_id, project_id, cost_center_id (422 when the journal schema
 * has no such column yet).
 */
class StatementController extends BaseController
{
    use ExportsDocuments, StreamsCsv;

    /** accounting.permissions key checked for format=csv|xlsx|pdf. */
    protected string $exportPermission = 'reports.export';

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
     * Saldo per Kategori Akun (5.4): SAK sections -> account categories -> subcategories -> accounts with rolled-up totals.
     * Balance-sheet sections as of end_date, pendapatan/beban for start_date..end_date (default start: fiscal year start).
     */
    #[Response(200, type: 'array{status: int, message: string, data: array{statement: string, title: string, columns: array<string, mixed>, rows: list<array<string, mixed>>, totals: array<string, mixed>, checks: array<string, mixed>, sections: list<array{key: string, type: string, label: string, total: string, categories: list<array<string, mixed>>}>}}')]
    #[Response(422, 'Validation error, or a dimension filter on a column the journal schema does not have.', type: 'array{message: string, errors: array<string, list<string>>}')]
    public function categoryTree(Request $request)
    {
        $data = $this->input($request, ['start_date' => 'nullable|date|before_or_equal:end_date', 'end_date' => 'required|date', 'include_zero' => 'nullable|boolean']);

        return $this->respond($request, $this->statements->categoryTree($data['start_date'] ?? null, $data['end_date'], $data, $request->boolean('include_zero')));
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

        return $this->respondPaged($request, $data, 100, fn (int $page, int $perPage) => $this->statements->generalLedger($data['account_id'], $data['start_date'], $data['end_date'], $page, $perPage, $data));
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

        return $this->respondPaged($request, $data, 50, fn (int $page, int $perPage) => $this->statements->generalJournal($data['start_date'], $data['end_date'], $page, $perPage, $data));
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
            'format' => 'nullable|in:json,csv,xlsx,pdf',
            'entity_id' => 'nullable|string|max:64',
            'branch_id' => 'nullable|string|max:64',
            'project_id' => 'nullable|string|max:64',
            'cost_center_id' => 'nullable|string|max:64',
        ]);
    }

    /** JSON: the requested page. CSV/XLSX/PDF: every row, fetched page by page (max_per_page) while exporting. */
    protected function respondPaged(Request $request, array $data, int $defaultPerPage, Closure $fetch)
    {
        if (in_array($request->input('format'), [null, 'json'], true)) {
            return $this->respond($request, $fetch((int) ($data['page'] ?? 1), (int) ($data['per_page'] ?? $defaultPerPage)));
        }

        $perPage = (int) config('accounting.statements.max_per_page', 500);

        return $this->respond($request, $fetch(1, $perPage), fn (int $page) => $fetch($page, $perPage));
    }

    protected function respond(Request $request, array $statement, ?Closure $nextPage = null)
    {
        $format = $request->input('format');
        if (in_array($format, [null, 'json'], true)) {
            return $this->successResponse(($statement['title'] ?? 'Statement').' retrieved successfully', $statement);
        }

        if (config('accounting.routes.authorize', true)) {
            $ability = config('accounting.permissions.'.$this->exportPermission);
            Gate::authorize(is_string($ability) && $ability !== '' ? $ability : 'accounting-unconfigured-permission');
        }

        [$columns, $captions, $rows] = $this->table($statement, $nextPage);
        $basename = $statement['statement'].'-'.now()->format('Ymd-His');

        return $format === 'csv'
            ? $this->streamCsv($basename.'.csv', $columns, $captions, $rows)
            : $this->documentResponse($request, $format, $basename, (string) ($statement['title'] ?? $statement['statement']), $columns, $captions, $rows);
    }

    /**
     * One line per row (journal lines expanded), columns = union of the flattened row keys of the first page.
     * $nextPage(n) returns page n of a paginated statement; pages 2..last_page are fetched lazily while exporting.
     *
     * @return array{0: list<string>, 1: list<string>, 2: \Generator}
     */
    protected function table(array $statement, ?Closure $nextPage = null): array
    {
        $lines = $this->csvLines($statement['rows']);
        $columns = array_values(array_unique(array_merge(...array_map('array_keys', $lines ?: [[]]))));
        $all = function () use ($lines, $statement, $nextPage) {
            yield from $lines;
            for ($page = 2; $nextPage && $page <= ($statement['meta']['last_page'] ?? 1); $page++) {
                yield from $this->csvLines($nextPage($page)['rows']);
            }
        };

        return [$columns, array_map(fn (string $column) => $this->caption($column), $columns), $all()];
    }

    /**
     * @deprecated 5.1: use table() (shared by CSV, XLSX and PDF); kept for subclasses.
     */
    protected function csv(array $statement, ?Closure $nextPage = null): StreamedResponse
    {
        [$columns, $captions, $rows] = $this->table($statement, $nextPage);

        return $this->streamCsv($statement['statement'].'-'.now()->format('Ymd-His').'.csv', $columns, $captions, $rows);
    }

    /** @return list<array<string, mixed>> */
    protected function csvLines(array $rows): array
    {
        $lines = [];
        foreach ($rows as $row) {
            if (isset($row['lines']) && is_array($row['lines'])) {
                $header = Arr::except($row, ['lines']);
                foreach ($row['lines'] as $line) {
                    $lines[] = Arr::dot($header + ['line' => $line]);
                }

                continue;
            }
            $lines[] = Arr::dot($row);
        }

        return $lines;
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
}
