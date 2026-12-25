<?php

namespace ESolution\LaravelAccounting\Exceptions;

class JournalImmutableException extends AccountingException
{
    public const STATUS = 409;

    public const ERROR_CODE = 'JOURNAL_IMMUTABLE';

    public function __construct(string $message = 'Posted journals are immutable. Create a reversing journal instead of editing existing entries.')
    {
        parent::__construct($message);
    }
}
