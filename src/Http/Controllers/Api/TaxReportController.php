<?php

namespace ESolution\LaravelAccounting\Http\Controllers\Api;

use Dedoc\Scramble\Attributes\Response;
use ESolution\LaravelAccounting\Http\Concerns\ExportsDocuments;
use ESolution\LaravelAccounting\Http\Concerns\StreamsCsv;
use ESolution\LaravelAccounting\Http\Controllers\BaseController;
use ESolution\LaravelAccounting\Models\TaxCode;
use ESolution\LaravelAccounting\Services\TaxReportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Tax reports (5.0 G3). Every endpoint accepts format=json|csv|xlsx|pdf; csv/xlsx/pdf need the tax_reports.export
 * permission and have Indonesian column headers (lang tax.columns, accounting.default_language); xlsx/pdf need the
 * optional phpoffice/phpspreadsheet / dompdf/dompdf (docs/exports.md).
 */
class TaxReportController extends BaseController
{
    use ExportsDocuments, StreamsCsv;

    public function __construct(protected TaxReportService $reports) {}

    /**
     * Rekap PPN Masa: keluaran / retur / masukan credited / non-creditable per kode transaksi, with the netting summary.
     */
    #[Response(200, type: 'array{status: int, message: string, data: array{report: string, title: string, masa: string, rows: list<array<string, mixed>>, totals: array<string, string>}}')]
    public function ppnMasa(Request $request)
    {
        $data = $this->input($request, ['masa' => 'required|string']);

        return $this->respond($request, $this->reports->ppnMasa($data['masa'], $this->filters($data)));
    }

    /**
     * Rekap PPh potong/pungut per masa and tax object (direction output = withheld by us, input = withheld from us).
     */
    #[Response(200, type: 'array{status: int, message: string, data: array{report: string, title: string, masa: string, direction: string, rows: list<array<string, mixed>>, totals: array<string, string>}}')]
    public function pphMasa(Request $request)
    {
        $data = $this->input($request, ['masa' => 'required|string', 'direction' => 'nullable|in:output,input']);

        return $this->respond($request, $this->reports->pphMasa($data['masa'], $data['direction'] ?? 'output', $this->filters($data)));
    }

    /**
     * Bukti potong register: every PPh line of the masa with slip number, counterparty and amounts.
     */
    #[Response(200, type: 'array{status: int, message: string, data: array{report: string, title: string, masa: string, rows: list<array<string, mixed>>, totals: array<string, string>}}')]
    public function bupotRegister(Request $request)
    {
        $data = $this->input($request, ['masa' => 'required|string', 'tax_type' => ['nullable', Rule::in(TaxCode::TYPES)]]);

        return $this->respond($request, $this->reports->bupotRegister($data['masa'], $data['tax_type'] ?? null, $this->filters($data)));
    }

    /**
     * Rekonsiliasi fiskal worksheet for a fiscal year (from each P&L account's fiscal_treatment).
     */
    #[Response(200, type: 'array{status: int, message: string, data: array{report: string, title: string, year: int, rows: list<array<string, mixed>>, totals: array<string, string>}}')]
    public function fiscalReconciliation(Request $request)
    {
        $data = $this->input($request, ['year' => 'required|integer|min:2000|max:2999']);

        return $this->respond($request, $this->reports->fiscalReconciliation((int) $data['year'], $this->filters($data)));
    }

    /**
     * Tax calendar (setor / lapor deadlines) for the masa of a year and that year's annual returns.
     */
    #[Response(200, type: 'array{status: int, message: string, data: array{report: string, title: string, year: int, holiday_shift_applied: bool, rows: list<array<string, mixed>>}}')]
    public function calendar(Request $request)
    {
        $data = $this->input($request, ['year' => 'required|integer|min:2000|max:2999']);

        return $this->respond($request, $this->reports->calendar((int) $data['year']));
    }

    protected function input(Request $request, array $rules): array
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));

        return $request->validate($rules + ['format' => 'nullable|in:json,csv,xlsx,pdf', 'entity_id' => 'nullable|string|max:64', 'branch_id' => 'nullable|string|max:64']);
    }

    /** Journal dimension filters (422 from the service while the column does not exist). */
    protected function filters(array $data): array
    {
        return array_intersect_key($data, array_flip(['entity_id', 'branch_id']));
    }

    protected function respond(Request $request, array $report)
    {
        $format = $request->input('format');
        if (in_array($format, [null, 'json'], true)) {
            return $this->successResponse($report['title'].' retrieved successfully', $report);
        }

        if (config('accounting.routes.authorize', true)) {
            $ability = config('accounting.permissions.tax_reports.export');
            Gate::authorize(is_string($ability) && $ability !== '' ? $ability : 'accounting-unconfigured-permission');
        }

        // Machine keys (*_key) stay in JSON only; CSV shows the Indonesian labels.
        $columns = array_values(array_filter(array_keys($report['rows'][0] ?? ($report['report'] === 'ppn_masa' ? ['section' => 0, 'ppn' => 0] : [])), fn (string $c) => ! str_ends_with($c, '_key')));
        $locale = (string) config('accounting.default_language', 'id');
        $captions = array_map(fn (string $c) => (string) __('accounting::tax.columns.'.$c, [], $locale), $columns);
        $rows = $report['rows'];
        if ($report['report'] === 'ppn_masa') {
            // Netting summary below the sections: caption in the first column, amount in the PPN column.
            foreach ($report['totals'] as $key => $value) {
                $rows[] = [$columns[0] => (string) __('accounting::tax.totals.'.$key, [], $locale), 'ppn' => $value];
            }
        }

        $basename = $report['report'].'-'.now()->format('Ymd-His');

        return $format === 'csv'
            ? $this->streamCsv($basename.'.csv', $columns, $captions, $rows)
            : $this->documentResponse($request, $format, $basename, $report['title'], $columns, $captions, $rows);
    }
}
