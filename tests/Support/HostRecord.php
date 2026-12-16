<?php

namespace Dcodegroup\LaravelLoggedInboundEmail\Tests\Support;

use Dcodegroup\LaravelLoggedInboundEmail\Concerns\HasInboundEmailRecords;
use Illuminate\Database\Eloquent\Model;

/**
 * Stand-in for a consuming-app model that inbound emails link to.
 */
class HostRecord extends Model
{
    use HasInboundEmailRecords;

    protected $table = 'host_records';

    protected $guarded = [];
}
