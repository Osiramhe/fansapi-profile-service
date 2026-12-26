<?php

namespace App\Services\Upstream;

use App\Contracts\OnlyFansClient;
use App\Exceptions\UpstreamPermanentFailure;
use App\Exceptions\UpstreamRateLimited;
use App\Exceptions\UpstreamTransientFailure;
use App\Models\Account;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class HttpOnlyFansClient implements OnlyFansClient
{
    public function fetchProfile(Account $account): array
    {
        $baseUrl = rtrim((string) config('services.onlyfans.base_url'), '/');

        if ($baseUrl === '') {
            throw new UpstreamPermanentFailure('The upstream base URL is not configured.');
        }

        $path = str_replace(
            '{username}',
            rawurlencode($account->username),
            (string) config('services.onlyfans.profile_path', '/users/{username}')
        );
        $url = $baseUrl.'/'.ltrim($path, '/');
        $request = Http::acceptJson()
            ->timeout((int) config('services.onlyfans.timeout', 12))
            ->connectTimeout((int) config('services.onlyfans.connect_timeout', 5));
        $token = (string) config('services.onlyfans.token', '');

        if ($token !== '') {
            $request = $request->withToken($token);
        }

        try {
            $response = $request->get($url);
        } catch (ConnectionException) {
            throw new UpstreamTransientFailure('The upstream request timed out or could not connect.');
        }

        if ($response->status() === 429) {
            throw new UpstreamRateLimited(
                'The upstream service rate limited the request.',
                $this->retryAfterSeconds($response)
            );
        }

        if ($response->serverError()) {
            throw new UpstreamTransientFailure(
                'The upstream service returned a server error.',
                $response->status()
            );
        }

        if ($response->clientError()) {
            throw new UpstreamPermanentFailure(
                'The upstream service rejected the request.',
                $response->status()
            );
        }

        if (! $response->successful()) {
            throw new UpstreamTransientFailure(
                'The upstream service returned an unexpected status.',
                $response->status()
            );
        }

        $payload = $response->json();

        if (! is_array($payload)) {
            throw new UpstreamPermanentFailure(
                'The upstream response body is not a JSON object.',
                $response->status()
            );
        }

        return $payload;
    }

    private function retryAfterSeconds(Response $response): ?int
    {
        $retryAfter = trim((string) $response->header('Retry-After'));

        if ($retryAfter === '') {
            return null;
        }

        if (ctype_digit($retryAfter)) {
            return (int) $retryAfter;
        }

        $timestamp = strtotime($retryAfter);

        return $timestamp === false
            ? null
            : max(0, $timestamp - now()->getTimestamp());
    }
}
