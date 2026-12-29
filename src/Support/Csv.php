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
                // A one-column header holding ';' is a semicolon-separated export (Excel with Indonesian locale).
                $key = count($header) === 1 && str_contains((string) $header[0], ';') ? 'integration.csv.semicolon' : 'integration.csv.missing_columns';
                throw new InvalidArgumentException(Trans::get($key, ['file' => basename($path), 'columns' => implode(', ', $missing)]));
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

    /** A real calendar date in Y-m-d (2026-02-30 is refused), else null. */
    public static function date(?string $value): ?string
    {
        $value = trim((string) $value);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $value));

        return checkdate($m, $d, $y) ? $value : null;
    }

    /**
     * Plain amount: digits with an optional '.' decimal part (1500000 or 1500000.50). Thousands separators are
     * refused: "150.000" would otherwise read as 150.00. Empty = 0. Returns null when invalid.
     */
    public static function amount(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return '0';
        }

        return preg_match('/^\d{1,3}(\.\d{3})+$/', $value) || ! preg_match('/^\d+(\.\d+)?$/', $value) ? null : $value;
    }
}
