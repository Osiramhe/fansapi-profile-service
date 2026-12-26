<?php

namespace App\Services\Upstream;

use App\Contracts\OnlyFansClient;
use App\Exceptions\UpstreamPermanentFailure;
use App\Exceptions\UpstreamRateLimited;
use App\Exceptions\UpstreamTransientFailure;
use App\Models\Account;

class SimulatedOnlyFansClient implements OnlyFansClient
{
    // Fetch a simulated profile for the given account.
    public function fetchProfile(Account $account): array
    {
        // Set the default profile values.
        $likes = 120000;
        $revision = 10;

        // Return the new revision for healthy accounts and recovered workload accounts.
        if (in_array($account->username, ['healthy-account', 'rate-limited'], true)) {
            $likes = 121000;
            $revision = 11;
        }

        // Simulate an upstream HTTP 429 rate-limit response.
        if ($account->simulation_scenario === 'rate_limited') {
            throw new UpstreamRateLimited('Simulated upstream HTTP 429 without Retry-After.');
        }

        if ($account->simulation_scenario === 'server_error_empty') {
            throw new UpstreamTransientFailure('Simulated HTTP 500 with an empty body.', 500);
        }

        if ($account->simulation_scenario === 'timeout') {
            throw new UpstreamTransientFailure('Simulated upstream timeout.');
        }

        if ($account->simulation_scenario === 'permanent_failure') {
            throw new UpstreamPermanentFailure('Simulated non-retryable upstream failure.');
        }

        // Return the simulated profile data.
        return [
            'profile' => [
                'username' => $account->username,
                'likes' => $likes,
                'display_name' => ucfirst($account->username),
                'bio' => 'My simulated profile response.',
            ],
            'revision' => $revision,
        ];
    }
}
