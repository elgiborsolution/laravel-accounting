<?php

namespace ESolution\LaravelAccounting\Tests\Support;

use Illuminate\Database\Eloquent\Model;

/** Stand-in for laravel-authentication's Permission model (doctor permission check). */
class FakePermission extends Model
{
    protected $table = 'permissions';

    protected $guarded = [];

    public $timestamps = false;
}
