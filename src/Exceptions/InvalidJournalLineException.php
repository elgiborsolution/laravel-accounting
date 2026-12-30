<?php

namespace ESolution\LaravelAccounting\Exceptions;

use ESolution\LaravelAccounting\Support\Trans;

class InvalidJournalLineException extends AccountingException
{
    public const STATUS = 422;

    public const ERROR_CODE = 'JOURNAL_INVALID_LINE';

    public function __construct(?string $message = null)
    {
        parent::__construct($message ?? Trans::get('messages.journal.line_invalid'));
    }
}
