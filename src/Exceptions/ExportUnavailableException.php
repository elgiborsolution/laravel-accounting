<?php

namespace ESolution\LaravelAccounting\Exceptions;

use ESolution\LaravelAccounting\Support\Trans;

/** XLSX / PDF export requested while its optional library (composer `suggest`) is not installed. */
class ExportUnavailableException extends AccountingException
{
    public const STATUS = 501;

    public const ERROR_CODE = 'EXPORT_LIBRARY_MISSING';

    public function __construct(string $format, string $package)
    {
        parent::__construct(Trans::get('exports.document.unavailable', ['format' => $format, 'package' => $package]));
    }
}
