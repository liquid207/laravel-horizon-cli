<?php

declare(strict_types=1);

namespace Shuai\LaravelHorizonCli;

use Shuai\LaravelHorizonCli\Commands\HorizonCliCommand;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class LaravelHorizonCliServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('laravel-horizon-cli')
            ->hasConfigFile('horizon-cli')
            ->hasCommand(HorizonCliCommand::class);
    }
}
