<?php

namespace ESolution\LaravelAccounting\Support\Exports;

use Dompdf\Dompdf;
use ESolution\LaravelAccounting\Exceptions\ExportUnavailableException;
use ESolution\LaravelAccounting\Support\Money;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * XLSX (phpoffice/phpspreadsheet) and PDF (dompdf/dompdf) of a statement or tax report (5.1 G5d, docs/exports.md).
 * Both libraries are optional (composer `suggest`); a missing one is ExportUnavailableException (501).
 * Amount cells are the API's decimal strings ("-1234.50"): XLSX keeps them numeric with the format
 * #,##0.00;(#,##0.00) (separators follow the reader's locale), PDF prints Indonesian notation 1.234,50 / (1.234,50).
 * Rows are counted while read; more than exports.<format>_max_rows is a 422 before anything is sent.
 * Machine columns (type, key, level, *_id, *_key) are left out; `level` indents the caption column and
 * heading / subtotal / total rows are bold, as in a printed SAK statement.
 */
class DocumentExporter
{
    /** format => [class that must exist, composer package]; tests replace the class to simulate a missing library. */
    public static array $libraries = [
        'xlsx' => ['PhpOffice\PhpSpreadsheet\Spreadsheet', 'phpoffice/phpspreadsheet'],
        'pdf' => ['Dompdf\Dompdf', 'dompdf/dompdf'],
    ];

    public const FORMATS = ['xlsx', 'pdf'];

    public const CONTENT_TYPES = [
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'pdf' => 'application/pdf',
    ];

    private const AMOUNT = '/^-?\d+\.\d{2}$/';

    private const EMPHASIS = ['heading', 'subtotal', 'total'];

    public static function assertAvailable(string $format): void
    {
        [$class, $package] = self::$libraries[$format];
        if (! class_exists($class)) {
            throw new ExportUnavailableException(strtoupper($format), $package);
        }
    }

    /**
     * @param  array{title: string, header: list<string>, captions: list<string>, columns: list<string>, rows: iterable<array<string, mixed>>}  $doc
     * @return string file contents
     */
    public function render(string $format, array $doc): string
    {
        self::assertAvailable($format);
        $visible = array_keys(array_filter($doc['columns'], fn (string $c) => ! in_array($c, ['id', 'type', 'key', 'level'], true)
            && ! str_ends_with($c, '_id') && ! str_ends_with($c, '_key') && ! str_ends_with($c, '.id')));
        $doc['captions'] = array_values(array_intersect_key($doc['captions'], array_flip($visible)));
        $doc['columns'] = array_values(array_intersect_key($doc['columns'], array_flip($visible)));
        $rows = $this->rows($format, $doc['columns'], $doc['rows']);

        return $format === 'xlsx' ? $this->xlsx($doc, $rows) : $this->pdf($doc, $rows);
    }

    /**
     * Cell values of each row in column order (+ `level` / `bold` presentation hints), refused above the row cap.
     *
     * @return list<array{values: list<string>, level: int, bold: bool}>
     */
    protected function rows(string $format, array $columns, iterable $rows): array
    {
        $max = (int) config("accounting.exports.{$format}_max_rows", $format === 'xlsx' ? 20000 : 3000);
        $out = [];
        foreach ($rows as $row) {
            if (count($out) >= $max) {
                throw ValidationException::withMessages(['format' => [Trans::get('exports.document.too_many_rows', ['format' => strtoupper($format), 'max' => $max])]]);
            }
            $out[] = [
                'values' => array_map(fn (string $column) => $this->value($row[$column] ?? ''), $columns),
                'level' => max(0, min(6, (int) ($row['level'] ?? 0))),
                'bold' => in_array($row['type'] ?? null, self::EMPHASIS, true),
            ];
        }

        return $out;
    }

    protected function value(mixed $value): string
    {
        return is_array($value) ? '' : (is_bool($value) ? ($value ? '1' : '0') : (string) $value);
    }

    protected function xlsx(array $doc, array $rows): string
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setTitle(mb_substr(str_replace(['*', ':', '/', '\\', '?', '[', ']'], ' ', $doc['title']), 0, 31));
        $string = DataType::TYPE_STRING;
        $numeric = DataType::TYPE_NUMERIC;

        $r = 1;
        foreach ([$doc['title'], ...$doc['header']] as $line) {
            $sheet->setCellValueExplicit([1, $r], $line, $string);
            $r++;
        }
        $sheet->getStyle([1, 1])->getFont()->setBold(true)->setSize(13);
        $headerRow = ++$r;
        foreach ($doc['captions'] as $c => $caption) {
            $sheet->setCellValueExplicit([$c + 1, $r], $caption, $string);
        }
        $last = max(count($doc['captions']), 1);
        $sheet->getStyle([1, $r, $last, $r])->getFont()->setBold(true);
        $amountColumns = [];
        $label = array_search('label', $doc['columns'], true);
        foreach ($rows as $row) {
            $r++;
            if ($row['bold']) {
                $sheet->getStyle([1, $r, $last, $r])->getFont()->setBold(true);
            }
            if ($label !== false && $row['level'] > 0) {
                $sheet->getStyle([$label + 1, $r])->getAlignment()->setIndent($row['level']);
            }
            foreach ($row['values'] as $c => $value) {
                if (preg_match(self::AMOUNT, $value)) {
                    // Numeric string straight into a numeric cell: no float in this code path.
                    $sheet->setCellValueExplicit([$c + 1, $r], $value, $numeric);
                    $amountColumns[$c] = true;
                } elseif ($value !== '') {
                    // Explicit text: never evaluated as a formula, leading zeros kept.
                    $sheet->setCellValueExplicit([$c + 1, $r], $value, $string);
                }
            }
        }
        for ($c = 0; $c < $last; $c++) {
            $sheet->getColumnDimensionByColumn($c + 1)->setWidth(isset($amountColumns[$c]) ? 18 : 30);
            if (isset($amountColumns[$c]) && $r > $headerRow) {
                $sheet->getStyle([$c + 1, $headerRow + 1, $c + 1, $r])->getNumberFormat()->setFormatCode('#,##0.00;(#,##0.00)');
            }
        }
        $sheet->freezePane([1, $headerRow + 1]);
        $sheet->getHeaderFooter()->setOddFooter('&R'.str_replace(['{PAGE_NUM}', '{PAGE_COUNT}'], ['&P', '&N'], Trans::get('exports.document.page')));
        $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd($headerRow, $headerRow);

        $file = tempnam(sys_get_temp_dir(), 'acc-xlsx');
        try {
            (new Xlsx($book))->save($file);

            return (string) file_get_contents($file);
        } finally {
            @unlink($file);
            $book->disconnectWorksheets();
        }
    }

    protected function pdf(array $doc, array $rows): string
    {
        $e = fn (string $text) => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"/><style>'
            .'@page{margin:28pt 24pt 36pt 24pt}body{font-family:"DejaVu Sans",sans-serif;font-size:7.5pt}h1{font-size:11pt;margin:0 0 2pt}'
            .'p{margin:0 0 1pt}table{width:100%;border-collapse:collapse;margin-top:8pt}thead{display:table-header-group}'
            .'th{background:#e8e8e8;text-align:left;border-bottom:0.6pt solid #555;padding:2pt 3pt}td{border-bottom:0.3pt solid #bbb;padding:1.5pt 3pt;vertical-align:top}'
            .'.n{text-align:right;white-space:nowrap}tr.b td{font-weight:bold}</style></head><body>';
        $html .= '<h1>'.$e($doc['title']).'</h1>';
        foreach ($doc['header'] as $line) {
            $html .= '<p>'.$e($line).'</p>';
        }
        $html .= '<table><thead><tr>';
        foreach ($doc['captions'] as $caption) {
            $html .= '<th>'.$e($caption).'</th>';
        }
        $html .= '</tr></thead><tbody>';
        $label = array_search('label', $doc['columns'], true);
        foreach ($rows as $row) {
            $html .= $row['bold'] ? '<tr class="b">' : '<tr>';
            foreach ($row['values'] as $c => $value) {
                $indent = $c === $label && $row['level'] > 0 ? ' style="padding-left:'.(3 + 8 * $row['level']).'pt"' : '';
                $html .= preg_match(self::AMOUNT, $value) ? '<td class="n">'.$e(self::idr($value)).'</td>' : '<td'.$indent.'>'.$e($value).'</td>';
            }
            $html .= '</tr>';
        }
        $html .= '</tbody></table></body></html>';

        $pdf = new Dompdf(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'defaultFont' => 'DejaVu Sans']);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4', count($doc['captions']) > 6 ? 'landscape' : 'portrait');
        $pdf->render();
        $canvas = $pdf->getCanvas();
        $canvas->page_text($canvas->get_width() - 140, $canvas->get_height() - 24, Trans::get('exports.document.page'), $pdf->getFontMetrics()->getFont('DejaVu Sans'), 7);

        return (string) $pdf->output();
    }

    /** Indonesian notation of a decimal string: "-1234567.50" -> "(1.234.567,50)" (SAK presentation of negatives). */
    public static function idr(string $amount): string
    {
        $negative = str_starts_with($amount, '-') && ! Money::isZero($amount);
        [$int, $fraction] = explode('.', ltrim($amount, '-')) + [1 => '00'];
        $formatted = strrev(implode('.', str_split(strrev($int), 3))).','.$fraction;

        return $negative ? '('.$formatted.')' : $formatted;
    }
}
