<?php

namespace ESolution\LaravelAccounting\Exceptions;

use ESolution\LaravelAccounting\Support\Trans;

class JournalNotDraftException extends AccountingException
{
    public const STATUS = 409;

    public const ERROR_CODE = 'ACCOUNTING_JOURNAL_NOT_DRAFT';

    public function __construct(?string $message = null, array $replace = [])
    {
        parent::__construct($message ?? Trans::get('messages.journal_not_draft', $replace));
    }
}
