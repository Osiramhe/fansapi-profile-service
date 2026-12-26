<?php

namespace App\Exceptions;

use RuntimeException;

class UpstreamRateLimited extends RuntimeException
{
    public function __construct(
        string $message = 'Upstream rate limit reached.',
        public readonly ?int $retryAfter = null
    ) {
        parent::__construct($message);
    }
}
