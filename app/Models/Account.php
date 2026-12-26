<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Account extends Model
{
    protected $fillable = [
        'external_id',
        'username',
        'is_active',
        'refresh_interval_seconds',
        'next_refresh_at',
        'last_refreshed_at',
        'refresh_pending_until',
        'refresh_enqueued_at',
        'simulation_scenario',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'refresh_interval_seconds' => 'integer',
            'next_refresh_at' => 'datetime',
            'last_refreshed_at' => 'datetime',
            'refresh_pending_until' => 'datetime',
            'refresh_enqueued_at' => 'datetime',
        ];
    }

    public function profiles(): HasMany
    {
        return $this->hasMany(Profile::class);
    }

    public function profile(): HasOne
    {
        return $this->hasOne(Profile::class)->oldestOfMany();
    }

    public function refreshAttempts(): HasMany
    {
        return $this->hasMany(RefreshAttempt::class);
    }
}
