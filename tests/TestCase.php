<?php

declare(strict_types=1);

namespace Oltrematica\FakeParking\Tests;

use Oltrematica\FakeParking\FakeParkingServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

class TestCase extends Orchestra
{
    /**
     * @param  \Illuminate\Foundation\Application  $app
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [FakeParkingServiceProvider::class];
    }
}
