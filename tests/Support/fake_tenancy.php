<?php

use ESolution\LaravelAccounting\Tests\Support\FakeTenancy;

if (! function_exists('tenancy')) {
    function tenancy(): FakeTenancy
    {
        return FakeTenancy::$instance ??= new FakeTenancy;
    }
}
