<?php

use App\Services\ProfilePayload;

// Create a fresh payload normalizer for each test.
beforeEach(function () {
    $this->normalizer = new ProfilePayload;
});

// Extract likes from a valid nested profile payload.
it('extracts likes from the nested profile payload', function () {
    $result = $this->normalizer->normalize([
        'profile' => [
            'username' => 'testuser',
            'likes' => 120000,
            'revision' => 10,
        ],
    ]);

    expect($result['likes'])->toBe(120000);
});

it('accepts the legacy top-level payload format', function () {
    $fixture = json_decode(
        file_get_contents(dirname(__DIR__).'/Fixtures/old-format.json'),
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    $result = $this->normalizer->normalize($fixture);

    expect($result['likes'])->toBe(120000);
    expect($result['revision'])->toBe(10);
});

it('reads revision from the root of the current payload format', function () {
    $fixture = json_decode(
        file_get_contents(dirname(__DIR__).'/Fixtures/new-format.json'),
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    $result = $this->normalizer->normalize($fixture);

    expect($result['likes'])->toBe(121000);
    expect($result['revision'])->toBe(11);
});

// Accept zero as a valid likes value.
it('accepts zero likes as a valid value', function () {
    $result = $this->normalizer->normalize([
        'profile' => [
            'username' => 'testuser',
            'likes' => 0,
            'revision' => 1,
        ],
    ]);

    expect($result['likes'])->toBe(0);
});

// Reject a profile payload with missing likes.
it('rejects missing likes', function () {
    $this->normalizer->normalize([
        'profile' => [
            'username' => 'testuser',
            'revision' => 1,
        ],
    ]);
})->throws(InvalidArgumentException::class);

// Reject negative likes values.
it('rejects negative likes', function () {
    $this->normalizer->normalize([
        'profile' => [
            'username' => 'testuser',
            'likes' => -1,
            'revision' => 1,
        ],
    ]);
})->throws(InvalidArgumentException::class);

// Reject likes values that are not numeric.
it('rejects non-numeric likes', function () {
    $this->normalizer->normalize([
        'profile' => [
            'username' => 'testuser',
            'likes' => 'invalid',
            'revision' => 1,
        ],
    ]);
})->throws(InvalidArgumentException::class);
