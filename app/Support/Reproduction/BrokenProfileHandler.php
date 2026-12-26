<?php

namespace App\Support\Reproduction;

use App\Models\Profile;
use App\Models\RefreshAttempt;

/**
 * Deliberately broken pre-fix behavior used only by the incident reproduction.
 * Do not use this class in application refresh flows.
 */
class BrokenProfileHandler
{
    /**
     * @param  array<string, mixed>  $response
     */
    public function handle(Profile $profile, array $response, int $httpStatus = 200): RefreshAttempt
    {
        $payload = $profile->payload;
        $payload['likes'] = $response['likes'] ?? 0;
        $payload['revision'] = $response['revision'] ?? ($payload['revision'] ?? 0);

        $profile->update([
            'payload' => $payload,
            'revision' => $payload['revision'],
            'fetched_at' => now(),
        ]);

        return RefreshAttempt::create([
            'account_id' => $profile->account_id,
            'profile_id' => $profile->id,
            'status' => 'succeeded',
            'response_status' => $httpStatus,
            'started_at' => now(),
            'finished_at' => now(),
        ]);
    }
}
