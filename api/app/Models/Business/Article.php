<?php

namespace App\Models\Business;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Article extends Model
{
    use SoftDeletes;

    protected $table = 'pub_articles';

    protected $guarded = [];

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function latestExecution(): HasOne
    {
        return $this->hasOne(Execution::class)->latestOfMany();
    }

    public function latestMetric(): HasOne
    {
        return $this->hasOne(Metric::class)->ofMany(['collected_at' => 'max', 'id' => 'max'], fn ($q) => $q->whereNull('error'));
    }

    public function latestMetricAttempt(): HasOne
    {
        return $this->hasOne(Metric::class)->latestOfMany();
    }

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'assets' => 'array',
            'preview' => 'array',
            'issue' => 'array',
            'paused' => 'boolean',
            'revision' => 'integer',
            'delivery_at' => 'datetime',
            'uploaded_at' => 'datetime',
            'started_at' => 'datetime',
            'drafted_at' => 'datetime',
            'published_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }
}
