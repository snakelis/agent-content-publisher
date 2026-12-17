<?php

namespace App\Models\Business;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Execution extends Model
{
    protected $table = 'pub_executions';

    protected $guarded = [];

    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class);
    }

    protected function casts(): array
    {
        return [
            'input' => 'array',
            'result' => 'array',
            'worker_token_id' => 'integer',
            'attempt' => 'integer',
            'retries' => 'integer',
            'checks' => 'integer',
            'lease_expires_at' => 'datetime',
            'submitted_at' => 'datetime',
            'available_at' => 'datetime',
        ];
    }
}
