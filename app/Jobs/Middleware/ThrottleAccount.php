<?php

namespace App\Jobs\Middleware;

use Illuminate\Support\Facades\Redis;

class ThrottleAccount
{
    public function handle(object $job, callable $next): void
    {
        $accountId = $job->accountId;

        Redis::throttle('profile-account:'.$accountId)
            ->block(0)
            ->allow(1)
            ->every(2)
            ->then(
                fn () => $next($job),
                fn () => $job->release(random_int(1, 3))
            );
    }
}
