<?php

namespace ESolution\LaravelAccounting\Exceptions;

use ESolution\LaravelAccounting\Support\Trans;

class IdempotencyKeyReusedException extends AccountingException
{
    public const STATUS = 409;

    public const ERROR_CODE = 'IDEMPOTENCY_KEY_REUSED';

    public function __construct(?string $message = null, array $replace = [])
    {
        parent::__construct($message ?? Trans::get('messages.idempotency_key_reused', $replace));
    }
}
