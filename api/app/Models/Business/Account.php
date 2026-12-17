<?php

namespace App\Models\Business;

use Illuminate\Database\Eloquent\Model;

class Account extends Model
{
    protected $table = 'pub_accounts';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'defaults' => 'array',
            'login' => 'array',
            'paused' => 'boolean',
            'revision' => 'integer',
            'last_worker_seen_at' => 'datetime',
        ];
    }
}
