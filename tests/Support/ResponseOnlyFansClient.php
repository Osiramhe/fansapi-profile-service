<?php

namespace Tests\Support;

use App\Contracts\OnlyFansClient;
use App\Models\Account;
use Throwable;

class ResponseOnlyFansClient implements OnlyFansClient
{
    public function __construct(private array|Throwable $response) {}

    public function fetchProfile(Account $account): array
    {
        if ($this->response instanceof Throwable) {
            throw $this->response;
        }

        return $this->response;
    }
}
