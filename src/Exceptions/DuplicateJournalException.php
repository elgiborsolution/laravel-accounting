<?php

namespace ESolution\LaravelAccounting\Exceptions;

use ESolution\LaravelAccounting\Support\Trans;

use Throwable;

/**
 * journalByMapping(): another call with the same idempotency_key committed first, but its journal is not
 * visible yet (typically inside the caller's REPEATABLE READ / SERIALIZABLE transaction). Retry the call
 * after that transaction ends: it then returns the existing journal.
 */
class DuplicateJournalException extends AccountingException
{
    public const STATUS = 409;

    public const ERROR_CODE = 'JOURNAL_DUPLICATE_IDEMPOTENCY_KEY';

    public function __construct(public readonly string $idempotencyKey, ?Throwable $previous = null)
    {
        parent::__construct(Trans::get('messages.journal.duplicate_retry'), 0, $previous);
    }
}
