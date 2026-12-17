<?php

namespace App\Models\Business;

use Illuminate\Database\Eloquent\Model;

class Review extends Model
{
    protected $table = 'pub_reviews';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'revision' => 'integer',
        ];
    }
}
