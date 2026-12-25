<?php

namespace CasSystem\LaravelClient\Tests\Support;

use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * People who sign in at a shop, whose staff is in the users table.
 */
class Customer extends Authenticatable
{
    protected $table = 'customers';
    protected $guarded = [];
}
