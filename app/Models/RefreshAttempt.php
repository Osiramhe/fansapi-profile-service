<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RefreshAttempt extends Model
{
    protected $fillable = [
        'account_id',
        'profile_id',
        'job_id',
        'attempt_number',
        'status',
        'started_at',
        'finished_at',
        'error_message',
        'response_status',
        'duration_ms',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'response_status' => 'integer',
            'attempt_number' => 'integer',
            'duration_ms' => 'integer',
            'metadata' => 'array',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
