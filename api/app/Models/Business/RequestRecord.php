<?php

namespace App\Models\Business;

use Illuminate\Database\Eloquent\Model;

class RequestRecord extends Model
{
    protected $table = 'pub_requests';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'response' => 'array',
            'http_status' => 'integer',
        ];
    }
}
