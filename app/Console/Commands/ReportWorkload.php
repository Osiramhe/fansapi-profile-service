<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\RefreshAttempt;
use Illuminate\Console\Command;
use Illuminate\Queue\RedisQueue;
use Illuminate\Support\Facades\Storage;
use JsonException;
use Throwable;

class ReportWorkload extends Command
{
    // Define the artisan command name.
    protected $signature = 'profiles:report-workload {--phase=after : Label this report as baseline or after-fix}';

    // Describe what this command does.
    protected $description = 'Report profile refresh workload results';

    public function handle(): int
    {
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

        // Load the profile and refresh attempts for the workload accounts.
        $accounts = Account::with(['profile', 'profiles', 'refreshAttempts'])
            ->whereIn('external_id', [
                'workload-rate-limited',
                'workload-healthy',
            ])
            ->get();

        // Display account profile data and refresh attempt counts.
        $this->table(
            [
                'Account',
                'Profiles',
                'Stored likes',
                'Revision',
                'Attempts',
                'Successful',
                'Failed',
            ],
            $accounts->map(function ($account) use ($runId, $runData) {
                // Use an empty array when the account has no stored profile.
                $payload = $account->profile?->payload ?? [];
                $attempts = $account->refreshAttempts->when(
                    $runId !== null,
                    fn ($attempts) => $attempts->filter(
                        fn (RefreshAttempt $attempt): bool => ($attempt->metadata['workload_run_id'] ?? null) === $runId
                    )
                );

                return [
                    $account->username,
                    $account->external_id === 'workload-rate-limited' && isset($runData['burst'])
                        ? $runData['burst']
                        : $account->profiles->count(),
                    $payload['likes'] ?? 'N/A',
                    $payload['revision'] ?? 'N/A',
                    $attempts->count(),
                    $attempts
                        ->where('status', 'succeeded')->count(),
                    $attempts
                        ->filter(fn (RefreshAttempt $attempt): bool => ! in_array(
                            $attempt->status,
                            ['succeeded', 'ignored_stale', 'unchanged_revision', 'processing'],
                            true
                        ))
                        ->count(),
                ];
            })->all()
        );

        $this->newLine();

        $this->info('Attempt totals by status:');

        // Count all refresh attempts and group them by status.
        $attemptQuery = RefreshAttempt::query()
            ->whereIn('account_id', $accounts->modelKeys());

        if ($runId !== null) {
            $attemptQuery->where('metadata->workload_run_id', $runId);
        }

        $totals = $attemptQuery
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->get();

        // Display the totals for each refresh attempt status.
        $this->table(
            ['Status', 'Total'],
            $totals->map(fn ($row) => [
                $row->status,
                $row->total,
            ])->all()
        );

        $accountIds = $accounts->modelKeys();
        $metricsQuery = RefreshAttempt::query()->whereIn('account_id', $accountIds);

        if ($runId !== null) {
            $metricsQuery->where('metadata->workload_run_id', $runId);
        }

        $attemptCount = (clone $metricsQuery)->count();
        $successfulRefreshes = (clone $metricsQuery)->where('status', 'succeeded')->count();
        $oldestWaitingAccount = Account::query()
            ->whereIn('id', $accountIds)
            ->whereNotNull('refresh_enqueued_at')
            ->whereNotNull('refresh_pending_until')
            ->where('refresh_pending_until', '>', now())
            ->orderBy('refresh_enqueued_at')
            ->first();
        $oldestWaitingAge = $oldestWaitingAccount?->refresh_enqueued_at
            ? $oldestWaitingAccount->refresh_enqueued_at->diffInSeconds(now())
            : 0;
        $waitingAccounts = Account::query()
            ->whereIn('id', $accountIds)
            ->whereNotNull('refresh_enqueued_at')
            ->whereNotNull('refresh_pending_until')
            ->where('refresh_pending_until', '>', now())
            ->count();
        $redisQueueMetrics = $this->redisQueueMetrics($runId);

        if ($redisQueueMetrics !== null) {
            $oldestWaitingAge = $redisQueueMetrics['oldest_waiting_age_seconds'];
        }

        $this->newLine();
        $this->info('Workload metrics ('.$this->option('phase').'):');
        $this->line('Run ID: '.($runId ?? 'all historical workload attempts'));
        $this->table(
            ['Metric', 'Value'],
            [
                ['Successful refreshes', $successfulRefreshes],
                [
                    'Attempts per successful refresh',
                    $successfulRefreshes > 0
                        ? number_format($attemptCount / $successfulRefreshes, 2)
                        : 'N/A',
                ],
                ['Waiting jobs', $redisQueueMetrics['waiting_jobs'] ?? 'N/A'],
                ['Oldest waiting job age (seconds)', $oldestWaitingAge],
                ['Accounts with pending lease', $waitingAccounts],
            ]
        );

        // Return success after the report is printed.
        return self::SUCCESS;
    }

    /**
     * @return array{waiting_jobs: int, oldest_waiting_age_seconds: int|float}|null
     */
    private function redisQueueMetrics(?string $runId): ?array
    {
        if (config('queue.connections.redis.driver') !== 'redis') {
            return null;
        }

        try {
            $queue = app('queue')->connection('redis');

            if (! $queue instanceof RedisQueue) {
                return null;
            }

            $jobs = $queue->pendingJobs('profiles')->merge($queue->delayedJobs('profiles'));

            if ($runId !== null) {
                $jobs = $jobs->filter(
                    fn ($job): bool => str_contains(
                        (string) data_get($job->payload, 'data.command', ''),
                        $runId
                    )
                );
            }

            $oldestJob = $jobs
                ->filter(fn ($job): bool => $job->createdAt !== null)
                ->sortBy(fn ($job): int => $job->createdAt->getTimestamp())
                ->first();

            return [
                'waiting_jobs' => $jobs->count(),
                'oldest_waiting_age_seconds' => $oldestJob?->createdAt
                    ? $oldestJob->createdAt->diffInSeconds(now())
                    : 0,
            ];
        } catch (Throwable) {
            return null;
        }
    }
}
