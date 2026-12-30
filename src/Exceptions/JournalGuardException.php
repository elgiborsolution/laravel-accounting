<?php

namespace ESolution\LaravelAccounting\Exceptions;

use ESolution\LaravelAccounting\Support\Trans;

/** Thrown by a Contracts\JournalGuard to refuse a journal change; the message is shown to the user. */
class JournalGuardException extends AccountingException
{
    public const STATUS = 409;

    public const ERROR_CODE = 'ACCOUNTING_JOURNAL_GUARDED';

    public function __construct(?string $message = null, array $replace = [])
    {
        parent::__construct($message ?? Trans::get('journal_guard.refused', $replace));
    }
}
