<?php

namespace App\Exceptions;

use RuntimeException;

class UpstreamPermanentFailure extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $responseStatus = null
    ) {
        parent::__construct($message);
    }
}
