<?php

namespace ESolution\LaravelAccounting\Tests\Support;

/** Minimal stand-in for stancl/tenancy's tenancy() manager. */
class FakeTenancy
{
    public static ?self $instance = null;

    public bool $initialized = false;

    public ?object $tenant = null;

    public static function reset(): void
    {
        static::$instance = new static;
    }

    public function initialize(object $tenant): void
    {
        $this->tenant = $tenant;
        $this->initialized = true;
    }

    public function end(): void
    {
        $this->tenant = null;
        $this->initialized = false;
    }
}
