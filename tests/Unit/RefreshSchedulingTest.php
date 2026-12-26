<?php

use App\Services\RefreshScheduler;

// Create a fresh scheduler instance before each test.
beforeEach(function () {
    $this->scheduler = new RefreshScheduler;
});

// Profiles with more than 100,000 likes should refresh every 24 hours.
it('schedules profiles above 100000 likes every 24 hours', function () {
    expect($this->scheduler->intervalForLikes(100001))
        ->toBe(86400);
});

// Profiles with exactly 100,000 likes should refresh every 72 hours.
it('schedules profiles with exactly 100000 likes every 72 hours', function () {
    expect($this->scheduler->intervalForLikes(100000))
        ->toBe(259200);
});

// Profiles with fewer than 100,000 likes should refresh every 72 hours.
it('schedules profiles below 100000 likes every 72 hours', function () {
    expect($this->scheduler->intervalForLikes(99999))
        ->toBe(259200);
});
