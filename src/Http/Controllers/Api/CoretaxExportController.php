<?php

namespace ESolution\LaravelAccounting\Http\Controllers\Api;

use ESolution\LaravelAccounting\Http\Controllers\BaseController;
use ESolution\LaravelAccounting\Services\CoretaxExportService;
use Illuminate\Http\Request;

/**
 * Coretax import XML (5.1 G5d, docs/coretax.md): e-Faktur keluaran, e-Bupot BPPU, BP21, BPMP for one masa.
 * Needs the tax_reports.export permission. 422 lists every problem per tax line; nothing is exported then.
 */
class CoretaxExportController extends BaseController
{
    public function __construct(protected CoretaxExportService $coretax) {}

    /**
     * Download the Coretax XML of a form (efaktur | bppu | bp21 | bpmp) for a masa (YYYY-MM).
     *
     * @response \Symfony\Component\HttpFoundation\StreamedResponse
     */
    public function show(Request $request, string $form)
    {
        $this->initializeTenantIfNeeded($request->route('tenantId'));
        $data = $request->validate([
            'masa' => 'required|string',
            'entity_id' => 'nullable|string|max:64',
            'branch_id' => 'nullable|string|max:64',
            'include_numbered' => 'nullable|boolean',
            'part' => 'nullable|integer|min:1',
        ]);

        $export = $this->coretax->export($form, $data['masa'], [
            'entity_id' => $data['entity_id'] ?? null,
            'branch_id' => $data['branch_id'] ?? null,
            'include_numbered' => (bool) ($data['include_numbered'] ?? false),
            'part' => isset($data['part']) ? (int) $data['part'] : null,
        ]);

        return response()->streamDownload(fn () => print ($export['xml']), $export['filename'], [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'X-Coretax-Records' => (string) $export['records'],
            'X-Coretax-Skipped' => (string) $export['skipped'],
        ]);
    }
}
