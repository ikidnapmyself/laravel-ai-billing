<?php

namespace Ikidnapmyself\AiBilling\Tests\Support;

use Illuminate\Database\Eloquent\Model;

class Document extends Model
{
    protected $table = 'test_documents';

    protected $guarded = [];

    public $timestamps = false;
}
