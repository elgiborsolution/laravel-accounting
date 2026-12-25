<?php

namespace ESolution\LaravelAccounting\Exceptions;

use Exception;

class ImmutableJournalException extends Exception
{
    public function __construct(string $message = 'Posted journals are immutable. Create a reversing journal instead of editing existing entries.')
    {
        parent::__construct($message);
    }
}
