<?php

declare(strict_types=1);

namespace CyanRock\LaravelHorizonCli\Tests;

use CyanRock\LaravelHorizonCli\LaravelHorizonCliServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

class TestCase extends Orchestra
{
    protected function getPackageProviders($app)
    {
        return [
            LaravelHorizonCliServiceProvider::class,
        ];
    }

    public function getEnvironmentSetUp($app)
    {
        config()->set('database.default', 'testing');
    }
}
