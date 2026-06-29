<?php

declare(strict_types=1);

namespace Oltrematica\FakeParking;

use Illuminate\Support\ServiceProvider as LaravelServiceProvider;

class FakeParkingServiceProvider extends LaravelServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/fake-parking.php', 'fake-parking');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/fake-parking.php' => config_path('fake-parking.php'),
            ], 'fake-parking-config');
        }
    }
}
