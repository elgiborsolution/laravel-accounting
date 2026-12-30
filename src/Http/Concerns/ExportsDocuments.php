<?php

namespace ESolution\LaravelAccounting\Http\Concerns;

use ESolution\LaravelAccounting\Contracts\TaxExportDataProvider;
use ESolution\LaravelAccounting\Support\Exports\DocumentExporter;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** format=xlsx|pdf download of a statement or tax report with a company header (5.1 G5d, docs/exports.md). */
trait ExportsDocuments
{
    /**
     * @param  list<string>  $columns  row keys, in order
     * @param  list<string>  $captions  header captions, same order
     * @param  iterable<array<string, mixed>>  $rows
     */
    protected function documentResponse(Request $request, string $format, string $basename, string $title, array $columns, array $captions, iterable $rows): StreamedResponse
    {
        // Rendered before the response is sent: a row-cap 422 or a missing library 501 is a normal JSON error.
        $content = app(DocumentExporter::class)->render($format, [
            'title' => $title, 'header' => $this->documentHeader($request), 'columns' => $columns, 'captions' => $captions, 'rows' => $rows,
        ]);

        return response()->streamDownload(fn () => print ($content), $basename.'.'.$format, ['Content-Type' => DocumentExporter::CONTENT_TYPES[$format]]);
    }

    /** Taxpayer name, NPWP (TaxExportDataProvider, for the entity_id filter) and the period of the request. */
    protected function documentHeader(Request $request): array
    {
        $taxpayer = app(TaxExportDataProvider::class)->taxpayer($request->filled('entity_id') ? (string) $request->input('entity_id') : null);
        $period = match (true) {
            $request->filled('as_of') => Trans::get('exports.document.as_of', ['date' => $request->input('as_of')]),
            $request->filled('start_date') => Trans::get('exports.document.period', ['start' => $request->input('start_date'), 'end' => $request->input('end_date')]),
            $request->filled('masa') => Trans::get('exports.document.masa', ['masa' => $request->input('masa')]),
            $request->filled('year') => Trans::get('exports.document.year', ['year' => $request->input('year')]),
            default => null,
        };

        return array_values(array_filter([
            $taxpayer['name'] ?? null,
            ! empty($taxpayer['npwp']) ? Trans::get('exports.document.npwp').': '.$taxpayer['npwp'] : null,
            $period,
        ]));
    }
}
