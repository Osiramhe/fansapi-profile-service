<?php

namespace App\Services;

use App\Models\Account;

class RefreshScheduler
{
    public function intervalForLikes(int $likes): int
    {
        return $likes > 100000
            ? 86400
            : 259200;
    }

    public function scheduleNext(Account $account, int $likes): void
    {
        $interval = $this->intervalForLikes($likes);

        $account->update([
            'refresh_interval_seconds' => $interval,
            'next_refresh_at' => now()->addSeconds($interval),
            'refresh_pending_until' => null,
            'refresh_enqueued_at' => null,
        ]);
    }
}
