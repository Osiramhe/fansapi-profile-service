<?php

use App\Contracts\OnlyFansClient;
use App\Exceptions\UpstreamPermanentFailure;
use App\Exceptions\UpstreamRateLimited;
use App\Exceptions\UpstreamTransientFailure;
use App\Jobs\RefreshProfile;
use App\Models\Account;
use App\Services\ProfilePayload;
use App\Services\RefreshScheduler;
use App\Services\Upstream\SimulatedOnlyFansClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ResponseOnlyFansClient;

uses(RefreshDatabase::class);

it('stores data from a legacy top-level response', function () {
    $account = Account::create([
        'external_id' => 'legacy-format',
        'username' => 'fixture-user',
        'is_active' => true,
    ]);
    $response = json_decode(
        file_get_contents(base_path('tests/Fixtures/old-format.json')),
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    (new RefreshProfile($account->id))->handle(
        new ResponseOnlyFansClient($response),
        app(ProfilePayload::class),
        app(RefreshScheduler::class)
    );

    expect($account->fresh()->profile->payload['likes'])->toBe(120000);
    expect($account->fresh()->profile->revision)->toBe(10);
    expect($account->refreshAttempts()->first()->status)->toBe('succeeded');
});

it('stores nested profile data when revision is at the top level', function () {
    $account = Account::create([
        'external_id' => 'current-format',
        'username' => 'fixture-user',
        'is_active' => true,
    ]);
    $response = json_decode(
        file_get_contents(base_path('tests/Fixtures/new-format.json')),
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    (new RefreshProfile($account->id))->handle(
        new ResponseOnlyFansClient($response),
        app(ProfilePayload::class),
        app(RefreshScheduler::class)
    );

    expect($account->fresh()->profile->payload['likes'])->toBe(121000);
    expect($account->fresh()->profile->revision)->toBe(11);
});

it('refreshes and persists a profile through the configured HTTP client', function () {
    $account = Account::create([
        'external_id' => 'http-client-refresh',
        'username' => 'fixture-user',
        'is_active' => true,
    ]);
    $url = 'https://profiles.example.test/users/fixture-user';
    $response = json_decode(
        file_get_contents(base_path('tests/Fixtures/new-format.json')),
        true,
        512,
        JSON_THROW_ON_ERROR
    );
    config([
        'services.onlyfans.driver' => 'http',
        'services.onlyfans.base_url' => 'https://profiles.example.test',
        'services.onlyfans.profile_path' => '/users/{username}',
        'services.onlyfans.timeout' => 12,
        'services.onlyfans.connect_timeout' => 5,
        'services.onlyfans.token' => '',
    ]);
    Http::preventStrayRequests();
    Http::fake([$url => Http::response($response, 200)]);

    (new RefreshProfile($account->id))->handle(
        app(OnlyFansClient::class),
        app(ProfilePayload::class),
        app(RefreshScheduler::class)
    );

    expect($account->fresh()->profile->payload['likes'])->toBe(121000);
    expect($account->fresh()->profile->revision)->toBe(11);
});

it('keeps the last good profile after an empty HTTP 500 response', function () {
    $account = Account::create([
        'external_id' => 'failed-request',
        'username' => 'fixture-user',
        'is_active' => true,
    ]);
    $profile = $account->profiles()->create([
        'payload' => ['username' => 'fixture-user', 'likes' => 120000, 'revision' => 10],
        'revision' => 10,
    ]);
    $job = new RefreshProfile($account->id, $profile->id);

    try {
        $job->handle(
            new ResponseOnlyFansClient(new UpstreamTransientFailure('HTTP 500 empty body', 500)),
            app(ProfilePayload::class),
            app(RefreshScheduler::class)
        );
    } catch (UpstreamTransientFailure) {
    }

    expect($profile->fresh()->payload['likes'])->toBe(120000);
    expect($profile->fresh()->revision)->toBe(10);
    expect($account->refreshAttempts()->latest('id')->first()->status)->toBe('server_error');
});

it('records a timeout as transient and keeps the last good profile', function () {
    $account = Account::create([
        'external_id' => 'timeout-request',
        'username' => 'fixture-user',
        'is_active' => true,
    ]);
    $profile = $account->profiles()->create([
        'payload' => ['username' => 'fixture-user', 'likes' => 120000, 'revision' => 10],
        'revision' => 10,
    ]);
    $job = new RefreshProfile($account->id, $profile->id);

    try {
        $job->handle(
            new ResponseOnlyFansClient(new UpstreamTransientFailure('Simulated timeout')),
            app(ProfilePayload::class),
            app(RefreshScheduler::class)
        );
    } catch (UpstreamTransientFailure) {
    }

    expect($profile->fresh()->payload['likes'])->toBe(120000);
    expect($account->refreshAttempts()->latest('id')->first()->status)->toBe('upstream_timeout');
});

it('uses a jittered retry delay for 429 responses without Retry-After', function () {
    $account = Account::create([
        'external_id' => 'rate-limit',
        'username' => 'fixture-user',
        'is_active' => true,
    ]);
    $profile = $account->profiles()->create([
        'payload' => ['username' => 'fixture-user', 'likes' => 120000, 'revision' => 10],
        'revision' => 10,
    ]);

    (new RefreshProfile($account->id, $profile->id))->handle(
        new ResponseOnlyFansClient(new UpstreamRateLimited),
        app(ProfilePayload::class),
        app(RefreshScheduler::class)
    );

    $attempt = $account->refreshAttempts()->latest('id')->first();
    $delay = $attempt->metadata['retry_delay_seconds'];

    expect($attempt->status)->toBe('rate_limited');
    expect($delay)->toBeGreaterThanOrEqual(5)->toBeLessThanOrEqual(15);
    expect($profile->fresh()->payload['likes'])->toBe(120000);
});

it('stops retrying a permanent upstream failure immediately', function () {
    $account = Account::create([
        'external_id' => 'permanent-failure',
        'username' => 'fixture-user',
        'is_active' => true,
    ]);
    $profile = $account->profiles()->create([
        'payload' => ['username' => 'fixture-user', 'likes' => 120000, 'revision' => 10],
        'revision' => 10,
    ]);

    (new RefreshProfile($account->id, $profile->id))->handle(
        new ResponseOnlyFansClient(new UpstreamPermanentFailure('Permanent upstream rejection')),
        app(ProfilePayload::class),
        app(RefreshScheduler::class)
    );

    expect($account->refreshAttempts()->count())->toBe(1);
    expect($account->refreshAttempts()->first()->status)->toBe('permanent_failure');
    expect($profile->fresh()->payload['likes'])->toBe(120000);
});

it('records malformed profile data as terminal invalid_response', function () {
    $account = Account::create([
        'external_id' => 'malformed-response',
        'username' => 'fixture-user',
        'is_active' => true,
    ]);
    $profile = $account->profiles()->create([
        'payload' => ['username' => 'fixture-user', 'likes' => 120000, 'revision' => 10],
        'revision' => 10,
    ]);

    (new RefreshProfile($account->id, $profile->id))->handle(
        new ResponseOnlyFansClient([
            'profile' => ['username' => 'fixture-user'],
            'revision' => 11,
        ]),
        app(ProfilePayload::class),
        app(RefreshScheduler::class)
    );

    expect($account->refreshAttempts()->count())->toBe(1);
    expect($account->refreshAttempts()->first()->status)->toBe('invalid_response');
    expect($profile->fresh()->payload['likes'])->toBe(120000);
});

it('uses an exception cap and a time window instead of a fixed try count', function () {
    $job = new RefreshProfile(1);
    $deadline = $job->retryUntil();

    expect($job->maxExceptions)->toBe(5);
    expect(property_exists($job, 'tries'))->toBeFalse();
    expect($deadline)->toBeInstanceOf(DateTimeInterface::class);
    expect($deadline->getTimestamp())->toBeGreaterThan(now()->addMinutes(29)->getTimestamp());
});

it('records an older response as ignored when it arrives after a newer revision', function () {
    $account = Account::create([
        'external_id' => 'stale-response',
        'username' => 'fixture-user',
        'is_active' => true,
    ]);
    $profile = $account->profiles()->create([
        'payload' => ['username' => 'fixture-user', 'likes' => 121000, 'revision' => 11],
        'revision' => 11,
    ]);

    (new RefreshProfile($account->id, $profile->id))->handle(
        new ResponseOnlyFansClient([
            'profile' => ['username' => 'fixture-user', 'likes' => 120000],
            'revision' => 10,
        ]),
        app(ProfilePayload::class),
        app(RefreshScheduler::class)
    );

    expect($profile->fresh()->payload['likes'])->toBe(121000);
    expect($account->refreshAttempts()->first()->status)->toBe('ignored_stale');
});

it('stores a new profile revision after the rate-limited workload is recovered', function () {
    $account = Account::create([
        'external_id' => 'recovered-rate-limit',
        'username' => 'rate-limited',
        'simulation_scenario' => null,
        'is_active' => true,
    ]);
    $profile = $account->profiles()->create([
        'payload' => ['username' => 'rate-limited-1', 'likes' => 120000, 'revision' => 10],
        'revision' => 10,
    ]);

    (new RefreshProfile($account->id, $profile->id))->handle(
        new SimulatedOnlyFansClient,
        app(ProfilePayload::class),
        app(RefreshScheduler::class)
    );

    expect($profile->fresh()->payload['likes'])->toBe(121000);
    expect($profile->fresh()->revision)->toBe(11);
    expect($account->refreshAttempts()->first()->status)->toBe('succeeded');
});

it('does not duplicate a profile when a committed refresh is replayed', function () {
    $account = Account::create([
        'external_id' => 'replayed-job',
        'username' => 'fixture-user',
        'is_active' => true,
    ]);
    $response = ['profile' => ['username' => 'fixture-user', 'likes' => 121000], 'revision' => 11];
    $job = new RefreshProfile($account->id);
    $client = new ResponseOnlyFansClient($response);

    $job->handle($client, app(ProfilePayload::class), app(RefreshScheduler::class));
    $job->handle($client, app(ProfilePayload::class), app(RefreshScheduler::class));

    expect($account->profiles()->count())->toBe(1);
    expect($account->profile->revision)->toBe(11);
    expect($account->refreshAttempts()->pluck('status')->all())
        ->toBe(['succeeded', 'unchanged_revision']);
});

it('queues duplicate dispatches only once for a profile', function () {
    $account = Account::create([
        'external_id' => 'unique-profile',
        'username' => 'fixture-user',
        'is_active' => true,
    ]);
    $profile = $account->profiles()->create([
        'payload' => ['username' => 'fixture-user', 'likes' => 120000, 'revision' => 10],
        'revision' => 10,
    ]);
    Queue::fake();

    RefreshProfile::dispatch($account->id, $profile->id);
    RefreshProfile::dispatch($account->id, $profile->id);

    Queue::assertPushed(RefreshProfile::class, 1);
});

it('does not enqueue accounts whose refresh job is already pending', function () {
    Account::create([
        'external_id' => 'pending-refresh',
        'username' => 'fixture-user',
        'is_active' => true,
        'next_refresh_at' => now()->subMinute(),
        'refresh_pending_until' => now()->addMinutes(10),
        'refresh_enqueued_at' => now()->subSeconds(30),
    ]);
    Queue::fake();

    $this->artisan('profiles:dispatch-due')->assertExitCode(0);

    Queue::assertNothingPushed();
});

it('dispatches each burst profile independently from the healthy account', function () {
    Storage::fake('local');
    Queue::fake();

    $this->artisan('profiles:run-workload', ['--burst' => 3])->assertExitCode(0);

    $rateLimited = Account::where('external_id', 'workload-rate-limited')->firstOrFail();
    $healthy = Account::where('external_id', 'workload-healthy')->firstOrFail();

    expect($rateLimited->profiles()->count())->toBe(3);
    expect($healthy->profiles()->count())->toBe(1);
    Queue::assertPushed(RefreshProfile::class, 4);
    Queue::assertPushed(RefreshProfile::class, fn (RefreshProfile $job): bool => $job->accountId === $healthy->id
    );
});
