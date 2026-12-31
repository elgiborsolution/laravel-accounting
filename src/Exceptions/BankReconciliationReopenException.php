<?php

namespace ESolution\LaravelAccounting\Exceptions;

/**
 * A bank reconciliation reopen refused (409), with its own stable code. Extends SubledgerStateException, so callers
 * catching that keep working (5.3).
 */
class BankReconciliationReopenException extends SubledgerStateException
{
    /** The session is not closed. */
    public const NOT_CLOSED = 'ACCOUNTING_BANK_RECONCILIATION_NOT_CLOSED';

    /** A later session of the same account exists (open or closed). */
    public const NOT_LATEST = 'ACCOUNTING_BANK_RECONCILIATION_NOT_LATEST';

    /** The session's period end lies in a closed fiscal month: reopen the month first. */
    public const PERIOD_CLOSED = 'ACCOUNTING_BANK_RECONCILIATION_PERIOD_CLOSED';

    /** create(): an earlier session of the account was reopened and is still open; close it before starting a later one. */
    public const EARLIER_REOPENED = 'ACCOUNTING_BANK_RECONCILIATION_EARLIER_REOPENED';

    public function __construct(private string $reopenCode, string $message)
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return $this->reopenCode;
    }
}
