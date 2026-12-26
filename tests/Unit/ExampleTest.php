<?php

use App\Services\ProfilePayload;

it('rejects fractional revision values', function () {
    (new ProfilePayload)->normalize([
        'profile' => ['likes' => 120000],
        'revision' => 10.5,
    ]);
})->throws(InvalidArgumentException::class, 'Profile revision is missing or invalid.');
