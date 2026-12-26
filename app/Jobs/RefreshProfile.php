<?php

namespace App\Jobs;

use App\Contracts\OnlyFansClient;
use App\Exceptions\UpstreamPermanentFailure;
use App\Exceptions\UpstreamRateLimited;
use App\Exceptions\UpstreamTransientFailure;
use App\Jobs\Middleware\ThrottleAccount;
use App\Models\Account;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Services\ProfilePayload;
use App\Services\RefreshScheduler;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

// This queued job refreshes one account's profile from the upstream service.
class RefreshProfile implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $maxExceptions = 5;

    // Stop the job if it runs longer than 45 seconds.
    public int $timeout = 45;

    public int $uniqueFor = 1860;

    public function __construct(
        public int $accountId,
        public ?int $profileId = null,
        public ?string $workloadRunId = null
    ) {
        // Send profile refresh jobs to the dedicated profiles queue.
        $this->onQueue('profiles');
    }

    // Give each profile its own queue identity; an uninitialized account is unique by account.
    public function uniqueId(): string
    {
        $identity = $this->profileIdentity();
        $runPrefix = $this->workloadRunId !== null ? $this->workloadRunId.':' : '';

        return 'profile-refresh:'.$runPrefix.$identity;
    }

    // Wait longer between each retry attempt.
    public function backoff(): array
    {
        return [30, 60, 120, 300];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(30);
    }

    public function middleware(): array
    {
        return [
            new ThrottleAccount,
            (new WithoutOverlapping('profile-refresh-overlap:'.$this->profileIdentity()))
                ->expireAfter(1860),
        ];
    }

    public function handle(
        OnlyFansClient $client,
        ProfilePayload $normalizer,
        RefreshScheduler $scheduler
    ): void {
        // Load the account targeted by this job.
        $account = Account::findOrFail($this->accountId);

        // Do not refresh accounts that have been disabled.
        if (! $account->is_active) {
            return;
        }

        $profile = $this->profileId
            ? $account->profiles()->findOrFail($this->profileId)
            : $account->profile()->first();
        $attemptNumber = max(1, (int) $this->attempts());

        $attempt = RefreshAttempt::create([
            'account_id' => $account->id,
            'profile_id' => $profile?->id,
            'job_id' => $this->job?->getJobId(),
            'attempt_number' => $attemptNumber,
            'status' => 'processing',
            'started_at' => now(),
        ]);

        // Use the start time to calculate the refresh duration later.
        $started = microtime(true);

        try {
            $response = $client->fetchProfile($account);
            $payload = $normalizer->normalize($response);
            $outcome = DB::transaction(function () use (
                $account,
                $profile,
                $payload,
                $attempt,
                $started,
                $scheduler

            ) {
                if ($profile) {
                    $updated = DB::table('profiles')
                        ->where('id', $profile->id)
                        ->where('revision', '<', $payload['revision'])
                        ->update([
                            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                            'revision' => $payload['revision'],
                            'fetched_at' => now(),
                            'updated_at' => now(),
                        ]);

                    if ($updated === 0) {
                        $current = $profile->fresh();
                        $outcome = $current->revision > $payload['revision']
                            ? 'ignored_stale'
                            : 'unchanged_revision';

                        $account->update([
                            'last_refreshed_at' => now(),
                            'refresh_pending_until' => null,
                            'refresh_enqueued_at' => null,
                        ]);
                        $scheduler->scheduleNext(
                            $account,
                            (int) ($current->payload['likes'] ?? 0)
                        );
                        $attempt->update([
                            'status' => $outcome,
                            'finished_at' => now(),
                            'response_status' => 200,
                            'duration_ms' => (int) ((microtime(true) - $started) * 1000),
                            'metadata' => $this->attemptMetadata([
                                'received_revision' => $payload['revision'],
                            ]),
                        ]);

                        return $outcome;
                    }
                } else {
                    $profile = $account->profiles()->create([
                        'payload' => $payload,
                        'revision' => $payload['revision'],
                        'fetched_at' => now(),
                    ]);
                }

                $account->update([
                    'last_refreshed_at' => now(),
                    'refresh_pending_until' => null,
                    'refresh_enqueued_at' => null,
                ]);
                $scheduler->scheduleNext($account, $payload['likes']);
                $attempt->update([
                    'profile_id' => $profile->id,
                    'status' => 'succeeded',
                    'finished_at' => now(),
                    'response_status' => 200,
                    'duration_ms' => (int) ((microtime(true) - $started) * 1000),
                    'metadata' => $this->attemptMetadata([
                        'revision' => $payload['revision'],
                        'likes' => $payload['likes'],
                    ]),
                ]);

                return 'succeeded';
            });

            $this->logAttempt($attempt, $outcome, 200, $attemptNumber);
        } catch (UpstreamRateLimited $exception) {
            $delay = $exception->retryAfter ?? random_int(5, 15) * $attemptNumber;
            $this->recordFailure($account, $attempt, $started, $attemptNumber, 'rate_limited', 429, $delay);
            $this->release($delay);
        } catch (UpstreamPermanentFailure $exception) {
            $outcome = $exception->responseStatus === 200
                ? 'invalid_response'
                : 'permanent_failure';
            $this->recordFailure(
                $account,
                $attempt,
                $started,
                $attemptNumber,
                $outcome,
                $exception->responseStatus
            );
            $this->scheduleAfterTerminalFailure($account, $profile);
            $this->fail($exception);
        } catch (\InvalidArgumentException $exception) {
            $this->recordFailure($account, $attempt, $started, $attemptNumber, 'invalid_response', 200);
            $this->scheduleAfterTerminalFailure($account, $profile);
            $this->fail($exception);
        } catch (Throwable $exception) {
            $delay = $this->backoff()[min($attemptNumber - 1, count($this->backoff()) - 1)];
            $outcome = $exception instanceof UpstreamTransientFailure &&
                $exception->responseStatus !== null &&
                $exception->responseStatus >= 500 &&
                $exception->responseStatus <= 599
                ? 'server_error'
                : ($exception instanceof UpstreamTransientFailure ? 'upstream_timeout' : 'transient_failure');
            $status = $exception instanceof UpstreamTransientFailure
                ? $exception->responseStatus
                : null;
            $this->recordFailure($account, $attempt, $started, $attemptNumber, $outcome, $status, $delay);
            throw $exception;
        }
    }

    // Run when the job has used all of its retry attempts.
    public function failed(?Throwable $exception): void
    {
        $account = Account::find($this->accountId);

        if ($account) {
            $this->scheduleAfterTerminalFailure(
                $account,
                $this->profileId ? Profile::find($this->profileId) : $account->profile
            );
        }

        Log::error('profile.refresh.exhausted', [
            'account_id' => $this->accountId,
            'profile_id' => $this->profileId,
            'job_id' => $this->job?->getJobId(),
            'failure_type' => $exception ? $exception::class : null,
            'outcome' => 'exhausted',
        ]);
    }

    private function recordFailure(
        Account $account,
        RefreshAttempt $attempt,
        float $started,
        int $attemptNumber,
        string $outcome,
        ?int $responseStatus,
        ?int $delay = null
    ): void {
        $attempt->update([
            'status' => $outcome,
            'finished_at' => now(),
            'response_status' => $responseStatus,
            'duration_ms' => (int) ((microtime(true) - $started) * 1000),
            'metadata' => $this->attemptMetadata(array_filter([
                'retry_delay_seconds' => $delay,
                'failure_type' => $outcome,
            ], static fn (mixed $value): bool => $value !== null)),
        ]);

        if ($delay !== null) {
            $account->update([
                'next_refresh_at' => now()->addSeconds($delay),
                'refresh_pending_until' => now()->addSeconds($delay + 60),
            ]);
        }

        $this->logAttempt($attempt, $outcome, $responseStatus, $attemptNumber);
    }

    private function scheduleAfterTerminalFailure(Account $account, ?Profile $profile): void
    {
        $account->update([
            'next_refresh_at' => now()->addMinutes(15),
            'refresh_pending_until' => null,
            'refresh_enqueued_at' => null,
        ]);

        if ($profile) {
            $account->update([
                'refresh_interval_seconds' => app(RefreshScheduler::class)
                    ->intervalForLikes((int) ($profile->payload['likes'] ?? 0)),
            ]);
        }
    }

    private function logAttempt(
        RefreshAttempt $attempt,
        string $outcome,
        ?int $responseStatus,
        int $attemptNumber
    ): void {
        Log::info('profile.refresh.attempt', [
            'account_id' => $attempt->account_id,
            'profile_id' => $attempt->profile_id ?? $this->profileId,
            'job_id' => $attempt->job_id,
            'attempt_number' => $attemptNumber,
            'outcome' => $outcome,
            'response_status' => $responseStatus,
        ]);
    }

    private function attemptMetadata(array $metadata): array
    {
        if ($this->workloadRunId !== null) {
            $metadata['workload_run_id'] = $this->workloadRunId;
        }

        return $metadata;
    }

    private function profileIdentity(): string
    {
        return $this->profileId ?? 'account-'.$this->accountId;
    }
}
