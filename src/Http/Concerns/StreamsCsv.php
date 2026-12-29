<?php

namespace ESolution\LaravelAccounting\Http\Concerns;

use Symfony\Component\HttpFoundation\StreamedResponse;

/** UTF-8 (BOM) CSV download with spreadsheet formula-injection protection; shared by statements and tax reports. */
trait StreamsCsv
{
    /**
     * @param  list<string>  $columns  row keys, in order
     * @param  list<string>  $captions  header captions, same order
     * @param  iterable<array<string, mixed>>  $lines
     */
    protected function streamCsv(string $filename, array $columns, array $captions, iterable $lines): StreamedResponse
    {
        return response()->streamDownload(function () use ($columns, $captions, $lines) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // BOM: spreadsheet apps read UTF-8 correctly
            fputcsv($out, array_map(fn (string $caption) => $this->cell($caption), $captions), escape: '');
            foreach ($lines as $line) {
                fputcsv($out, array_map(fn (string $column) => $this->cell($line[$column] ?? ''), $columns), escape: '');
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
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
