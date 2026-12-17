<?php

namespace App\Models\Business;

use Illuminate\Database\Eloquent\Model;

class Metric extends Model
{
    protected $table = 'pub_metrics';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'missing' => 'array',
            'collected_at' => 'datetime',
        ];
    }
}
