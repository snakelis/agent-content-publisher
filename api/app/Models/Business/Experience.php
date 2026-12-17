<?php

namespace App\Models\Business;

use Illuminate\Database\Eloquent\Model;

class Experience extends Model
{
    protected $table = 'pub_experience';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'revision' => 'integer',
        ];
    }
}
