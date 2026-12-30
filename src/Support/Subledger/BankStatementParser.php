<?php

namespace ESolution\LaravelAccounting\Support\Subledger;

use DateTimeImmutable;
use ESolution\LaravelAccounting\Support\Money;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Bank statement CSV -> normalised lines with a configurable profile (accounting.bank_reconciliation.profiles):
 * column map (header names or 0-based indexes), date format, decimal style (comma = Indonesian 1.234.567,89, dot =
 * 1,234,567.89), debit/credit columns or one signed amount column (leading '-', parentheses, trailing CR/DB or K/D).
 * Output amounts are signed decimal strings: money in > 0, money out < 0. Every invalid row is reported (rows.N).
 */
final class BankStatementParser
{
    /** @return array<string, mixed> the named profile from config, or the given array */
    public static function profile(string|array $profile): array
    {
        $resolved = is_array($profile) ? $profile : config('accounting.bank_reconciliation.profiles.'.$profile);
        if (! is_array($resolved) || ! is_array($resolved['columns'] ?? null) || ! isset($resolved['columns']['date'])
            || ! in_array($resolved['amount'] ?? 'debit_credit', ['debit_credit', 'signed'], true)
            || (($resolved['amount'] ?? 'debit_credit') === 'signed' ? ! isset($resolved['columns']['amount']) : ! isset($resolved['columns']['debit'], $resolved['columns']['credit']))) {
            throw ValidationException::withMessages(['profile' => [Trans::get('subledger.bank.profile_invalid', ['profile' => is_string($profile) ? $profile : '-'])]]);
        }

        return $resolved;
    }

    /**
     * @return array<int, array{date: string, description: ?string, reference: ?string, amount: string, balance: ?string}> keyed by file line
     */
    public static function parseFile(string $path, string|array $profile): array
    {
        $profile = self::profile($profile);
        $content = is_file($path) && is_readable($path) ? file_get_contents($path) : false;
        if ($content === false) {
            throw ValidationException::withMessages(['file' => [Trans::get('subledger.bank.file_unreadable')]]);
        }
        // Bank exports from Windows/Excel are often Windows-1252, not UTF-8: convert (every byte is valid 1252 except
        // five undefined ones, which mean the file is something else: refuse it).
        if (! mb_check_encoding($content, 'UTF-8')) {
            if (preg_match('/[\x81\x8D\x8F\x90\x9D]/', $content)) {
                throw ValidationException::withMessages(['file' => [Trans::get('subledger.bank.encoding_invalid')]]);
            }
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $content);
        rewind($handle);

        $delimiter = (string) ($profile['delimiter'] ?? ',');
        $records = [];
        try {
            $line = 0;
            while (($values = fgetcsv($handle, null, $delimiter !== '' ? $delimiter[0] : ',', '"', '')) !== false) {
                $line++;
                $records[$line] = $values;
            }
        } finally {
            fclose($handle);
        }

        // Rows before the data: skip_rows (bank preamble), then a header row when a column is mapped by name.
        $records = array_slice($records, max(0, (int) ($profile['skip_rows'] ?? 0)), null, true);
        $byName = array_filter($profile['columns'], fn ($c) => is_string($c)) !== [];
        $header = [];
        if ($byName) {
            $first = array_key_first($records);
            $header = array_map(fn ($c) => strtolower(trim((string) $c, " \t\n\r\0\x0B\xEF\xBB\xBF")), (array) ($records[$first] ?? []));
            unset($records[$first]);
        }

        $index = [];
        foreach ($profile['columns'] as $field => $column) {
            $position = is_int($column) ? $column : array_search(strtolower(trim((string) $column)), $header, true);
            if ($position === false) {
                if (in_array($field, ['date', 'amount', 'debit', 'credit'], true)) {
                    throw ValidationException::withMessages(['file' => [Trans::get('subledger.bank.column_missing', ['column' => (string) $column])]]);
                }

                continue;
            }
            $index[$field] = $position;
        }

        $rows = [];
        foreach ($records as $line => $values) {
            if (array_filter($values, fn ($v) => trim((string) $v) !== '') === []) {
                continue;
            }
            $rows[$line] = array_map(fn ($position) => trim((string) ($values[$position] ?? '')), $index);
        }

        return self::normalise($rows, $profile);
    }

    /**
     * Raw rows (field => string) to normalised lines with the profile's date/decimal/amount rules.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array{date: string, description: ?string, reference: ?string, amount: string, balance: ?string}>
     */
    public static function normalise(array $rows, string|array $profile): array
    {
        $profile = self::profile($profile);
        $decimal = (string) ($profile['decimal'] ?? 'dot');
        $out = [];
        $errors = [];

        foreach ($rows as $line => $row) {
            try {
                $date = self::date((string) ($row['date'] ?? ''), (string) ($profile['date_format'] ?? 'Y-m-d'));
                if (($profile['amount'] ?? 'debit_credit') === 'signed') {
                    [$amount, $sign] = self::amount((string) ($row['amount'] ?? ''), $decimal);
                    $amount = $sign < 0 ? Money::sub('0', $amount) : $amount;
                } else {
                    // The column already says the direction: a sign marker in it (-, (..), CR/DB, K/D) is ambiguous.
                    foreach (['debit', 'credit'] as $side) {
                        if (preg_match('/^\s*[-(+]|(CR|DB|K|D)\s*\)?\s*$/i', (string) ($row[$side] ?? ''))) {
                            throw new InvalidArgumentException(Trans::get('subledger.bank.sign_ambiguous', ['value' => (string) $row[$side]]));
                        }
                    }
                    [$debit] = self::amount((string) ($row['debit'] ?? ''), $decimal);
                    [$credit] = self::amount((string) ($row['credit'] ?? ''), $decimal);
                    $amount = ($profile['debit_is_outflow'] ?? true) ? Money::sub($credit, $debit) : Money::sub($debit, $credit);
                }
                if (Money::isZero($amount)) {
                    throw new InvalidArgumentException(Trans::get('subledger.bank.amount_zero'));
                }
                $balance = trim((string) ($row['balance'] ?? '')) === '' ? null : self::signedValue((string) $row['balance'], $decimal);
            } catch (InvalidArgumentException $e) {
                $errors["rows.{$line}"][] = Trans::get('subledger.bank.row_invalid', ['line' => $line, 'error' => $e->getMessage()]);

                continue;
            }

            $description = trim((string) ($row['description'] ?? ''));
            $reference = trim((string) ($row['reference'] ?? ''));
            $out[$line] = [
                'date' => $date,
                'description' => $description === '' ? null : mb_substr($description, 0, 500),
                'reference' => $reference === '' ? null : mb_substr($reference, 0, 100),
                'amount' => $amount,
                'balance' => $balance,
            ];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $out;
    }

    /** A real date in the profile format, as Y-m-d. */
    public static function date(string $value, string $format): string
    {
        $parsed = DateTimeImmutable::createFromFormat('!'.$format, trim($value));
        $warnings = DateTimeImmutable::getLastErrors();
        if ($parsed === false || ($warnings !== false && ($warnings['warning_count'] > 0 || $warnings['error_count'] > 0))) {
            throw new InvalidArgumentException(Trans::get('subledger.bank.date_invalid', ['value' => $value, 'format' => $format]));
        }

        return $parsed->format('Y-m-d');
    }

    /**
     * Unsigned amount and its sign marker: -1 for '-', '(..)', DB / D suffix; +1 otherwise (CR / K suffix or none).
     * Empty = 0. comma: '.' groups thousands, ',' is the decimal mark; dot: the reverse.
     *
     * @return array{0: string, 1: int}
     */
    public static function amount(string $value, string $decimal): array
    {
        $value = trim(str_ireplace(['rp', 'idr', ' ', "\u{A0}"], '', $value));
        if ($value === '') {
            return [Money::of(0), 1];
        }

        $sign = 1;
        if (preg_match('/^(.*?)(CR|DB|K|D)$/i', $value, $m)) {
            $value = $m[1];
            $sign = in_array(strtoupper($m[2]), ['DB', 'D'], true) ? -1 : 1;
        }
        if (preg_match('/^\((.*)\)$/', $value, $m)) {
            $value = $m[1];
            $sign = -1;
        }
        if (str_starts_with($value, '-')) {
            $value = substr($value, 1);
            $sign = -1;
        } elseif (str_starts_with($value, '+')) {
            $value = substr($value, 1);
        }

        [$group, $mark] = $decimal === 'comma' ? ['.', ','] : [',', '.'];
        $pattern = '/^(\d{1,3}(\\'.$group.'\d{3})+|\d+)(\\'.$mark.'\d{1,2})?$/';
        if (! preg_match($pattern, $value)) {
            throw new InvalidArgumentException(Trans::get('subledger.bank.amount_invalid', ['value' => $value]));
        }

        return [Money::of(str_replace([$group, $mark], ['', '.'], $value)), $sign];
    }

    private static function signedValue(string $value, string $decimal): string
    {
        [$amount, $sign] = self::amount($value, $decimal);

        return $sign < 0 ? Money::sub('0', $amount) : $amount;
    }
}
