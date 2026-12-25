<?php

namespace Ikidnapmyself\AiBilling\Tests\Support;

use Illuminate\Database\Eloquent\Model;

class User extends Model
{
    protected $table = 'test_users';

    protected $guarded = [];

    public $timestamps = false;
}
