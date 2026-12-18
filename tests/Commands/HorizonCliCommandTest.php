<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Shuai\LaravelHorizonCli\Data\HorizonActions;
use Shuai\LaravelHorizonCli\Data\HorizonData;

function bindHorizonCliDependencies(array $dataOverrides = []): void
{
    app()->instance(HorizonData::class, mockHorizonData($dataOverrides));
    app()->instance(HorizonActions::class, mockHorizonActions());
}

it('prints a plain overview with --once', function () {
    bindHorizonCliDependencies();

    $exitCode = Artisan::call('horizon:cli', ['--once' => true]);
    $output = Artisan::output();

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('Horizon >')
        ->and($output)->toContain('Overview')
        ->and($output)->toContain('HORIZON STATUS')
        ->and($output)->toContain('QUEUES (2)')
        ->and($output)->toContain('MASTERS (1)')
        ->and($output)->toContain('default')
        ->and($output)->toContain('refresh 5s')
        ->and($output)->not->toContain("\033[")
        ->and(count(explode("\n", trim($output))))->toBeLessThan(60);
});

it('falls back to the plain overview when output is not interactive', function () {
    bindHorizonCliDependencies();

    $exitCode = Artisan::call('horizon:cli');

    expect($exitCode)->toBe(0)
        ->and(Artisan::output())->toContain('HORIZON STATUS');
});

it('uses the interval option for the plain overview header', function () {
    bindHorizonCliDependencies();

    Artisan::call('horizon:cli', ['--once' => true, '--interval' => 2]);

    expect(Artisan::output())->toContain('refresh 2s');
});

it('falls back to the configured interval when the option is invalid', function () {
    bindHorizonCliDependencies();
    config()->set('horizon-cli.refresh_interval', 9);

    Artisan::call('horizon:cli', ['--once' => true, '--interval' => 'abc']);

    expect(Artisan::output())->toContain('refresh 9s');
});

it('clamps the configured interval to at least one second', function () {
    bindHorizonCliDependencies();
    config()->set('horizon-cli.refresh_interval', 0);

    Artisan::call('horizon:cli', ['--once' => true]);

    expect(Artisan::output())->toContain('refresh 1s');
});

it('handles data errors in plain output', function () {
    bindHorizonCliDependencies([
        'overview' => fn () => throw new RuntimeException('horizon redis down'),
    ]);

    Artisan::call('horizon:cli', ['--once' => true]);
    $output = Artisan::output();

    expect($output)->toContain('Error loading data')
        ->and($output)->toContain('horizon redis down');
});
