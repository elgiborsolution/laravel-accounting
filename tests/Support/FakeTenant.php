<?php

namespace ESolution\LaravelAccounting\Tests\Support;

use Illuminate\Database\Eloquent\Model;

class FakeTenant extends Model
{
    protected $connection = 'testbench';

    protected $table = 'tenants';

    protected $guarded = [];

    public $incrementing = false;

    protected $keyType = 'string';
}
