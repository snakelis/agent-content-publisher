<?php

namespace App\Models\Business;

use Illuminate\Database\Eloquent\Model;

class Notification extends Model
{
    protected $table = 'pub_notifications';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'next_attempt_at' => 'datetime',
        ];
    }
}
