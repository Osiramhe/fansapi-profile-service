<?php

namespace App\Providers;

use App\Contracts\OnlyFansClient;
use App\Services\Upstream\HttpOnlyFansClient;
use App\Services\Upstream\SimulatedOnlyFansClient;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(OnlyFansClient::class, function ($app): OnlyFansClient {
            return config('services.onlyfans.driver') === 'http'
                ? $app->make(HttpOnlyFansClient::class)
                : $app->make(SimulatedOnlyFansClient::class);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
