<?php

namespace ESolution\LaravelAccounting\Exceptions;

/**
 * A statement line correction or session balance change refused (409, 5.4), with its own stable code. Extends
 * SubledgerStateException, so callers catching that keep working.
 */
class BankStatementLineException extends SubledgerStateException
{
    /** The session is closed: reopen it first. */
    public const SESSION_CLOSED = 'ACCOUNTING_BANK_RECONCILIATION_CLOSED';

    /** The statement line is matched: unmatch it first. */
    public const LINE_MATCHED = 'ACCOUNTING_BANK_STATEMENT_LINE_MATCHED';

    /** The statement line has an adjusting journal that is not reversed: reverse it first (then the line is editable). */
    public const LINE_ADJUSTED = 'ACCOUNTING_BANK_STATEMENT_LINE_ADJUSTED';

    public function __construct(private string $lineCode, string $message)
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return $this->lineCode;
    }
}
