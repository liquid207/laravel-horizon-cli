<?php

declare(strict_types=1);

use CyanRock\LaravelHorizonCli\Tui\Ansi;

it('strips ansi sequences and calculates display width', function () {
    $styled = "\033[38;5;42mhello\033[0m";

    expect(Ansi::strip($styled))->toBe('hello')
        ->and(Ansi::width($styled))->toBe(5)
        ->and(Ansi::width('中文'))->toBe(4);
});

it('truncates styled text without breaking escape sequences', function () {
    $styled = "\033[38;5;42mabcdef\033[0m";
    $truncated = Ansi::truncate($styled, 4);

    expect(Ansi::strip($truncated))->toBe('abc…')
        ->and($truncated)->toEndWith("\033[0m")
        ->and(Ansi::width($truncated))->toBe(4);

    expect(Ansi::truncate('hello', 0))->toBe('')
        ->and(Ansi::truncate('hello', 10))->toBe('hello');
});

it('pads styled text to width', function () {
    expect(Ansi::pad("\033[32mab\033[0m", 5))->toBe("\033[32mab\033[0m   ")
        ->and(Ansi::strip(Ansi::pad("\033[32mabcdef\033[0m", 4)))->toBe('abc…');
});

it('styles text with 256 colors and attributes', function () {
    $styled = Ansi::style('x', foreground: 42, background: 24, bold: true, dim: true, reverse: true);

    expect($styled)->toBe("\033[1;2;7;38;5;42;48;5;24mx\033[0m")
        ->and(Ansi::style('x'))->toBe('x');
});

it('disables styling when NO_COLOR is set', function () {
    $previous = getenv('NO_COLOR');
    putenv('NO_COLOR=1');

    try {
        expect(Ansi::noColor())->toBeTrue()
            ->and(Ansi::style('x', foreground: 42))->toBe('x');
    } finally {
        if ($previous === false) {
            putenv('NO_COLOR');
        } else {
            putenv('NO_COLOR='.$previous);
        }
    }
});
