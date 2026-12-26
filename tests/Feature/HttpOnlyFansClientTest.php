<?php

use App\Exceptions\UpstreamPermanentFailure;
use App\Exceptions\UpstreamRateLimited;
use App\Exceptions\UpstreamTransientFailure;
use App\Models\Account;
use App\Services\Upstream\HttpOnlyFansClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

it('fetches a legacy fixture from the configured profile endpoint', function () {
    $url = 'https://profiles.example.test/users/fixture-user';
    $payload = json_decode(
        file_get_contents(base_path('tests/Fixtures/old-format.json')),
        true,
        512,
        JSON_THROW_ON_ERROR
    );
    config([
        'services.onlyfans.base_url' => 'https://profiles.example.test',
        'services.onlyfans.profile_path' => '/users/{username}',
        'services.onlyfans.timeout' => 12,
        'services.onlyfans.connect_timeout' => 5,
        'services.onlyfans.token' => '',
    ]);
    Http::preventStrayRequests();
    Http::fake([$url => Http::response($payload, 200)]);

    $response = (new HttpOnlyFansClient)->fetchProfile(new Account(['username' => 'fixture-user']));

    expect($response)->toBe($payload);
    Http::assertSent(fn (Request $request): bool => $request->url() === $url);
});

it('fetches a nested fixture with a root revision', function () {
    $url = 'https://profiles.example.test/users/fixture-user';
    $payload = json_decode(
        file_get_contents(base_path('tests/Fixtures/new-format.json')),
        true,
        512,
        JSON_THROW_ON_ERROR
    );
    config([
        'services.onlyfans.base_url' => 'https://profiles.example.test',
        'services.onlyfans.profile_path' => '/users/{username}',
        'services.onlyfans.timeout' => 12,
        'services.onlyfans.connect_timeout' => 5,
        'services.onlyfans.token' => '',
    ]);
    Http::preventStrayRequests();
    Http::fake([$url => Http::response($payload, 200)]);

    $response = (new HttpOnlyFansClient)->fetchProfile(new Account(['username' => 'fixture-user']));

    expect($response['profile']['likes'])->toBe(121000);
    expect($response['revision'])->toBe(11);
});

it('maps a fixture 429 without Retry-After to a rate-limit exception', function () {
    $url = 'https://profiles.example.test/users/fixture-user';
    $fixture = json_decode(
        file_get_contents(base_path('tests/Fixtures/rate-limited-429.json')),
        true,
        512,
        JSON_THROW_ON_ERROR
    );
    config(['services.onlyfans.base_url' => 'https://profiles.example.test']);
    Http::preventStrayRequests();
    Http::fake([
        $url => Http::response($fixture['body'], $fixture['status'], $fixture['headers']),
    ]);

    $exception = null;

    try {
        (new HttpOnlyFansClient)->fetchProfile(new Account(['username' => 'fixture-user']));
    } catch (UpstreamRateLimited $caught) {
        $exception = $caught;
    }

    expect($exception)->toBeInstanceOf(UpstreamRateLimited::class);
    expect($exception->retryAfter)->toBeNull();
});

it('honors a numeric Retry-After value', function () {
    $url = 'https://profiles.example.test/users/fixture-user';
    config(['services.onlyfans.base_url' => 'https://profiles.example.test']);
    Http::preventStrayRequests();
    Http::fake([
        $url => Http::response('', 429, ['Retry-After' => '17']),
    ]);

    $exception = null;

    try {
        (new HttpOnlyFansClient)->fetchProfile(new Account(['username' => 'fixture-user']));
    } catch (UpstreamRateLimited $caught) {
        $exception = $caught;
    }

    expect($exception)->toBeInstanceOf(UpstreamRateLimited::class);
    expect($exception->retryAfter)->toBe(17);
});

it('maps an empty fixture 500 to a transient server error', function () {
    $url = 'https://profiles.example.test/users/fixture-user';
    $fixture = json_decode(
        file_get_contents(base_path('tests/Fixtures/server-error-500.json')),
        true,
        512,
        JSON_THROW_ON_ERROR
    );
    config(['services.onlyfans.base_url' => 'https://profiles.example.test']);
    Http::preventStrayRequests();
    Http::fake([
        $url => Http::response($fixture['body'], $fixture['status'], $fixture['headers']),
    ]);

    $exception = null;

    try {
        (new HttpOnlyFansClient)->fetchProfile(new Account(['username' => 'fixture-user']));
    } catch (UpstreamTransientFailure $caught) {
        $exception = $caught;
    }

    expect($exception)->toBeInstanceOf(UpstreamTransientFailure::class);
    expect($exception->responseStatus)->toBe(500);
});

it('treats other client errors as permanent', function () {
    $url = 'https://profiles.example.test/users/fixture-user';
    config(['services.onlyfans.base_url' => 'https://profiles.example.test']);
    Http::preventStrayRequests();
    Http::fake([$url => Http::response('', 404)]);

    $exception = null;

    try {
        (new HttpOnlyFansClient)->fetchProfile(new Account(['username' => 'fixture-user']));
    } catch (UpstreamPermanentFailure $caught) {
        $exception = $caught;
    }

    expect($exception)->toBeInstanceOf(UpstreamPermanentFailure::class);
    expect($exception->responseStatus)->toBe(404);
});

it('maps connection failures to a transient timeout failure', function () {
    $url = 'https://profiles.example.test/users/fixture-user';
    config(['services.onlyfans.base_url' => 'https://profiles.example.test']);
    Http::preventStrayRequests();
    Http::fake([$url => Http::failedConnection('simulated timeout')]);

    $exception = null;

    try {
        (new HttpOnlyFansClient)->fetchProfile(new Account(['username' => 'fixture-user']));
    } catch (UpstreamTransientFailure $caught) {
        $exception = $caught;
    }

    expect($exception)->toBeInstanceOf(UpstreamTransientFailure::class);
    expect($exception->responseStatus)->toBeNull();
});

it('rejects a successful response with a non-object JSON body', function () {
    $url = 'https://profiles.example.test/users/fixture-user';
    config(['services.onlyfans.base_url' => 'https://profiles.example.test']);
    Http::preventStrayRequests();
    Http::fake([$url => Http::response('{malformed', 200)]);

    $exception = null;

    try {
        (new HttpOnlyFansClient)->fetchProfile(new Account(['username' => 'fixture-user']));
    } catch (UpstreamPermanentFailure $caught) {
        $exception = $caught;
    }

    expect($exception)->toBeInstanceOf(UpstreamPermanentFailure::class);
    expect($exception->responseStatus)->toBe(200);
});
