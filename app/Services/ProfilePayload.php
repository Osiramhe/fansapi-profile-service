<?php

namespace App\Services;

use InvalidArgumentException;

class ProfilePayload
{
    public function normalize(array $response): array
    {
        $profile = $response['profile'] ?? $response;

        if (! is_array($profile)) {
            throw new InvalidArgumentException(
                'Profile data is missing / malformed.'
            );
        }

        $likes = $profile['likes'] ?? $response['likes'] ?? null;

        if ($likes === null) {
            throw new InvalidArgumentException(
                'Profile likes value is missing.'
            );
        }

        if (
            ! is_int($likes) &&
            ! (is_string($likes) && ctype_digit($likes))
        ) {
            throw new InvalidArgumentException(
                'Profile likes must be a non-negative integer.'
            );
        }

        $likes = (int) $likes;

        if ($likes < 0) {
            throw new InvalidArgumentException(
                'Profile likes cannot be negative.'
            );
        }

        $revision = $response['revision'] ?? $profile['revision'] ?? null;

        if (
            (! is_int($revision) && ! (is_string($revision) && ctype_digit($revision))) ||
            (int) $revision < 0
        ) {
            throw new InvalidArgumentException(
                'Profile revision is missing or invalid.'
            );
        }

        return [
            'username' => $profile['username'] ?? null,
            'display_name' => $profile['display_name'] ?? null,
            'bio' => $profile['bio'] ?? null,
            'likes' => $likes,
            'revision' => (int) $revision,
        ];
    }
}
