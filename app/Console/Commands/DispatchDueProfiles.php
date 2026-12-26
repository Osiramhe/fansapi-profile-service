<?php

namespace App\Console\Commands;

use App\Jobs\RefreshProfile;
use App\Models\Account;
use Illuminate\Console\Command;

class DispatchDueProfiles extends Command
{
    protected $signature = 'profiles:dispatch-due';

    protected $description = 'Dispatch due profile refreshes';

    public function handle(): int
    {
        $count = 0;

        Account::query()
            ->where('is_active', true)
            ->where(function ($query) {
                $query->whereNull('next_refresh_at')
                    ->orWhere('next_refresh_at', '<=', now());
            })
            ->where(function ($query) {
                $query->whereNull('refresh_pending_until')
                    ->orWhere('refresh_pending_until', '<=', now());
            })
            ->chunkById(500, function ($accounts) use (&$count) {
                foreach ($accounts as $account) {
                    $profiles = $account->profiles;

                    if ($profiles->isEmpty()) {
                        RefreshProfile::dispatch($account->id);
                        $count++;
                    } else {
                        foreach ($profiles as $profile) {
                            RefreshProfile::dispatch($account->id, $profile->id);
                            $count++;
                        }
                    }

                    $account->update([
                        'refresh_pending_until' => now()->addMinutes(31),
                        'refresh_enqueued_at' => now(),
                    ]);
                }
            });

        $this->info("Dispatched {$count} refresh jobs.");

        return self::SUCCESS;
    }
}
