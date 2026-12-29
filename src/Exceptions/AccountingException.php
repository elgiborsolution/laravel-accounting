<?php

namespace ESolution\LaravelAccounting\Exceptions;

use ElgiborSolution\Support\Contracts\ApiException;
use Exception;

/**
 * Base for domain errors. API routes render these as JSON with the HTTP
 * status and stable machine-readable `code` below; messages are safe to show.
 */
abstract class AccountingException extends Exception implements ApiException
{
    /** HTTP status for API responses. */
    public const STATUS = 422;

    /** Stable error code for API clients. */
    public const ERROR_CODE = 'ACCOUNTING_ERROR';

    public function status(): int
    {
        return static::STATUS;
    }

    public function errorCode(): string
    {
        return static::ERROR_CODE;
    }

    /** Extra top-level fields of the JSON error body (both envelope modes). */
    public function responseData(): array
    {
        return [];
    }
}
