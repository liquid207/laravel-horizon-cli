<?php

declare(strict_types=1);

use CyanRock\LaravelHorizonCli\Tui\Renderer;

it('performs a full repaint on first render and only repaints changed lines afterwards', function () {
    $renderer = new Renderer;

    $first = $renderer->render(['abc', 'def'], 2, 10);

    expect($first)->toContain("\033[2J")
        ->and($first)->toContain("\033[1;1Habc\033[0m\033[K")
        ->and($first)->toContain("\033[2;1Hdef\033[0m\033[K");

    expect($renderer->render(['abc', 'def'], 2, 10))->toBe('');

    $changed = $renderer->render(['abc', 'xyz'], 2, 10);

    expect($changed)->not->toContain("\033[2J")
        ->and($changed)->not->toContain("\033[1;1H")
        ->and($changed)->toContain("\033[2;1Hxyz\033[0m\033[K");
});

it('repaints fully when terminal size changes', function () {
    $renderer = new Renderer;
    $renderer->render(['abc'], 1, 10);

    $output = $renderer->render(['abc'], 1, 20);

    expect($output)->toContain("\033[2J")
        ->and($output)->toContain("\033[1;1Habc\033[0m\033[K");
});

it('pads missing lines and truncates long lines to width', function () {
    $renderer = new Renderer;
    $output = $renderer->render(['abcdefghij'], 3, 5);

    expect($output)->toContain("\033[1;1Habcd…\033[0m\033[K")
        ->and($output)->toContain("\033[2;1H\033[0m\033[K")
        ->and($output)->toContain("\033[3;1H\033[0m\033[K");
});

it('resets state so the next render repaints fully', function () {
    $renderer = new Renderer;
    $renderer->render(['abc'], 1, 10);
    $renderer->reset();

    expect($renderer->render(['abc'], 1, 10))->toContain("\033[2J");
});
