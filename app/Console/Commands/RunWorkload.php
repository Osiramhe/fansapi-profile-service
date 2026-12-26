<?php

namespace App\Console\Commands;

use App\Jobs\RefreshProfile;
use App\Models\Account;
use App\Models\Profile;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

// Artisan command that dispatches profile refresh jobs for test accounts.
class RunWorkload extends Command
{
    // Define the command name used in Artisan.
    protected $signature = 'profiles:run-workload {--burst=8 : Number of rate-limited profiles to enqueue}';

    // Describe what this command does.
    protected $description = 'Dispatch the two-account workload';

    public function handle(): int
    {
        // Create or update the account that should simulate rate limiting.
        $rateLimited = Account::updateOrCreate(
            ['external_id' => 'workload-rate-limited'],
            [
                'username' => 'rate-limited',
                'simulation_scenario' => 'rate_limited',
                'is_active' => true,
            ]
        );

        // Create or update the healthy account without a simulation scenario.
        $healthy = Account::updateOrCreate(
            ['external_id' => 'workload-healthy'],
            [
                'username' => 'healthy-account',
                'simulation_scenario' => null,
                'is_active' => true,
            ]
        );

        $burst = max(1, (int) $this->option('burst'));
        $runId = (string) Str::uuid();
        $enqueuedAt = now();

        Storage::disk('local')->put('workload/current-run.json', json_encode([
            'run_id' => $runId,
            'burst' => $burst,
            'started_at' => $enqueuedAt->toISOString(),
        ], JSON_THROW_ON_ERROR));

        $rateLimited->update([
            'next_refresh_at' => $enqueuedAt,
            'refresh_pending_until' => $enqueuedAt->copy()->addMinutes(31),
            'refresh_enqueued_at' => $enqueuedAt,
        ]);
        $healthy->update([
            'next_refresh_at' => $enqueuedAt,
            'refresh_pending_until' => $enqueuedAt->copy()->addMinutes(31),
            'refresh_enqueued_at' => $enqueuedAt,
        ]);

        $rateLimitedProfiles = $rateLimited->profiles()->get();

        for ($index = 1; $index <= $burst; $index++) {
            $username = 'rate-limited-'.$index;
            $profile = $rateLimitedProfiles->first(
                fn (Profile $candidate): bool => ($candidate->payload['username'] ?? null) === $username
            );

            $profile ??= $rateLimited->profiles()->create([
                'payload' => [
                    'username' => $username,
                    'likes' => 120000,
                    'revision' => 10,
                ],
                'revision' => 10,
            ]);

            $profile->update([
                'payload' => [
                    'username' => $username,
                    'likes' => 120000,
                    'revision' => 10,
                ],
                'revision' => 10,
            ]);

            RefreshProfile::dispatch($rateLimited->id, $profile->id, $runId);
        }

        $healthyProfile = $healthy->profile()->first() ?? $healthy->profiles()->create([
            'payload' => [
                'username' => $healthy->username,
                'likes' => 120000,
                'revision' => 10,
            ],
            'revision' => 10,
        ]);

        $healthyProfile->update([
            'payload' => [
                'username' => $healthy->username,
                'likes' => 120000,
                'revision' => 10,
            ],
            'revision' => 10,
        ]);

        RefreshProfile::dispatch($healthy->id, $healthyProfile->id, $runId);

        // Confirm that the workload was dispatched.
        $this->info("Dispatched {$burst} rate-limited profile jobs and one healthy profile job. Run ID: {$runId}");

        // Show the accounts included in the workload.
        $this->table(
            ['Account', 'ID', 'Scenario'],
            [
                [$rateLimited->username, $rateLimited->id, 'Rate limited'],
                [$healthy->username, $healthy->id, 'Healthy'],
            ]
        );

        // Return success to indicate that the command completed.
        return self::SUCCESS;
    }
}
