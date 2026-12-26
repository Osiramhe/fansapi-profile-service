<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Scout\Searchable;

class Profile extends Model
{
    use Searchable;

    protected $fillable = [
        'account_id',
        'payload',
        'revision',
        'fetched_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'revision' => 'integer',
            'fetched_at' => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function toSearchableArray(): array
    {
        return [
            'username' => $this->payload['username'] ?? '',
            'display_name' => $this->payload['display_name'] ?? '',
            'bio' => $this->payload['bio'] ?? '',
            'likes' => $this->payload['likes'] ?? 0,
        ];
    }
}
