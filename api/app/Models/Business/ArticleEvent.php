<?php

namespace App\Models\Business;

use Illuminate\Database\Eloquent\Model;

class ArticleEvent extends Model
{
    protected $table = 'pub_article_events';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'facts' => 'array',
        ];
    }
}
