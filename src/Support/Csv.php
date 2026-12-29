<?php

namespace ESolution\LaravelAccounting\Support;

use InvalidArgumentException;

/**
 * Reads a CSV file with a header row into associative rows keyed by file line number (header = line 1).
 * Header names are lower-cased and trimmed (a UTF-8 BOM is dropped); blank lines are skipped.
 */
final class Csv
{
    /**
     * @param  list<string>  $required  columns that must be in the header
     * @return array<int, array<string, string>>
     */
    public static function read(string $path, array $required = []): array
    {
        if (! is_file($path) || ! is_readable($path) || ($handle = fopen($path, 'r')) === false) {
            throw new InvalidArgumentException(Trans::get('integration.csv.unreadable', ['file' => $path]));
        }

        try {
            $header = array_map(fn ($column) => strtolower(trim((string) $column, " \t\n\r\0\x0B\xEF\xBB\xBF")), (array) fgetcsv($handle, escape: '\\'));
            $missing = array_diff($required, $header);
            if ($missing !== []) {
                throw new InvalidArgumentException(Trans::get('integration.csv.missing_columns', ['file' => basename($path), 'columns' => implode(', ', $missing)]));
            }

            $rows = [];
            $line = 1;
            while (($values = fgetcsv($handle, escape: '\\')) !== false) {
                $line++;
                if ($values === [null] || array_filter($values, fn ($v) => trim((string) $v) !== '') === []) {
                    continue;
                }
                $row = [];
                foreach ($header as $i => $column) {
                    $row[$column] = trim((string) ($values[$i] ?? ''));
                }
                $rows[$line] = $row;
            }

            return $rows;
        } finally {
            fclose($handle);
        }
    }
}
