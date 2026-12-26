<?php

namespace App\Console\Commands;

use App\Jobs\RefreshProfile;
use App\Models\Account;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use JsonException;

// Artisan command for recovering the account that is blocked by a simulated rate limit.
class RecoverWorkload extends Command
{
    // Register the command name used from the terminal.
    protected $signature = 'profiles:recover-workload';

    // Describe what this command does.
    protected $description = 'Recover the rate-limited workload account';

    // Run the workload account recovery process.
    public function handle(): int
    {
        // Find the account marked as workload-rate-limited.
        $account = Account::where(
            'external_id',
            'workload-rate-limited'
        )->first();

        // Stop with an error if the account does not exist.
        if (! $account) {
            $this->error('Workload account not found.');

            return self::FAILURE;
        }

        $runId = null;
        $runData = null;

        if (Storage::disk('local')->exists('workload/current-run.json')) {
            try {
                $runData = json_decode(
                    Storage::disk('local')->get('workload/current-run.json'),
                    true,
                    512,
                    JSON_THROW_ON_ERROR
                );
                $runId = $runData['run_id'] ?? null;
            } catch (JsonException) {
            }
        }

        // Clear the scenario and lease another bounded recovery window.
        $account->update([
            'simulation_scenario' => null,
            'next_refresh_at' => now(),
            'refresh_pending_until' => now()->addMinutes(31),
            'refresh_enqueued_at' => now(),
        ]);

        $profiles = $account->profiles;

        if (isset($runData['burst']) && is_int($runData['burst'])) {
            $workloadUsernames = array_map(
                static fn (int $index): string => 'rate-limited-'.$index,
                range(1, $runData['burst'])
            );
            $profiles = $profiles->filter(
                fn ($profile): bool => in_array(
                    $profile->payload['username'] ?? null,
                    $workloadUsernames,
                    true
                )
            );
        }

        if ($profiles->isEmpty()) {
            RefreshProfile::dispatch($account->id, null, $runId);
        } else {
            foreach ($profiles as $profile) {
                RefreshProfile::dispatch($account->id, $profile->id, $runId);
            }
        }

        // Confirm that the recovery refresh was dispatched.
        $this->info('Recovery refresh dispatched.');

        // Return success to indicate the command completed.
        return self::SUCCESS;
    }
}
