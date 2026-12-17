<?php

namespace App\Models\Business;

use Illuminate\Database\Eloquent\Model;

class Client extends Model
{
    protected $table = 'pub_clients';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'last_request_at' => 'datetime',
            'last_delivery_at' => 'datetime',
        ];
    }
}
