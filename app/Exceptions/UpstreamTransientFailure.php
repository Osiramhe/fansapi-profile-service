<?php

namespace App\Exceptions;

use RuntimeException;

class UpstreamTransientFailure extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $responseStatus = null
    ) {
        parent::__construct($message);
    }
}
