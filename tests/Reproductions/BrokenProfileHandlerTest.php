<?php

use App\Models\Account;
use App\Support\Reproduction\BrokenProfileHandler;

it('preserves the stored likes count for nested profile responses', function () {
    $account = Account::create([
        'external_id' => 'broken-nested-response',
        'username' => 'fixture-user',
    ]);
    $profile = $account->profiles()->create([
        'payload' => ['username' => 'fixture-user', 'likes' => 120000, 'revision' => 10],
        'revision' => 10,
    ]);

    (new BrokenProfileHandler)->handle(
        $profile,
        ['profile' => ['likes' => 121000], 'revision' => 11]
    );

    expect($profile->fresh()->payload['likes'])->toBe(120000);
});

it('marks HTTP error responses as successful and overwrites likes with zero', function (int $status) {
    $account = Account::create([
        'external_id' => 'broken-http-'.$status,
        'username' => 'fixture-user',
    ]);
    $profile = $account->profiles()->create([
        'payload' => ['username' => 'fixture-user', 'likes' => 120000, 'revision' => 10],
        'revision' => 10,
    ]);

    $attempt = (new BrokenProfileHandler)->handle($profile, ['body' => ''], $status);

    expect($attempt->status)->toBe('succeeded');
    expect($profile->fresh()->payload['likes'])->toBe(0);
})->with([429, 500]);
