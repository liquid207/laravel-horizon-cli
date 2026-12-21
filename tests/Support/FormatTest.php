<?php

declare(strict_types=1);

use CyanRock\LaravelHorizonCli\Support\Format;

it('truncates text by display width', function () {
    expect(Format::truncate('hello world', 8))->toBe('hello w…')
        ->and(Format::truncate('hello', 5))->toBe('hello')
        ->and(Format::truncate('hello', 0))->toBe('')
        ->and(Format::truncate('中文测试', 5))->toBe('中文…');
});

it('pads text to a display width', function () {
    expect(Format::pad('abc', 6))->toBe('abc   ')
        ->and(Format::pad('abcdef', 4))->toBe('abc…')
        ->and(Format::pad('中文', 6))->toBe('中文  ')
        ->and(Format::pad('abc', 0))->toBe('');
});

it('wraps text preserving newlines', function () {
    expect(Format::wrap('abcdef', 3))->toBe(['abc', 'def'])
        ->and(Format::wrap("ab\n\ncd", 5))->toBe(['ab', '', 'cd'])
        ->and(Format::wrap("line1\r\nline2", 10))->toBe(['line1', 'line2']);
});

it('formats durations and milliseconds', function () {
    expect(Format::duration(null))->toBe('-')
        ->and(Format::duration(0.0))->toBe('0ms')
        ->and(Format::duration(0.25))->toBe('250ms')
        ->and(Format::duration(1.5))->toBe('1.5s')
        ->and(Format::duration(60))->toBe('1m')
        ->and(Format::duration(125))->toBe('2m 5s')
        ->and(Format::duration(3600))->toBe('1h')
        ->and(Format::duration(3660))->toBe('1h 1m')
        ->and(Format::duration(90000))->toBe('1d 1h')
        ->and(Format::milliseconds(null))->toBe('-')
        ->and(Format::milliseconds(250.0))->toBe('250ms')
        ->and(Format::milliseconds(1500.0))->toBe('1.5s')
        ->and(Format::seconds(null))->toBe('-')
        ->and(Format::seconds(0.0))->toBe('0.00s')
        ->and(Format::seconds(1.234))->toBe('1.23s')
        ->and(Format::seconds(-2.0))->toBe('0.00s');
});

it('formats relative ages', function () {
    $now = 1_700_000_000.0;

    expect(Format::age(null, $now))->toBe('-')
        ->and(Format::age(0.0, $now))->toBe('-')
        ->and(Format::age($now + 5, $now))->toBe('<1s')
        ->and(Format::age($now - 12, $now))->toBe('12s')
        ->and(Format::age($now - 300, $now))->toBe('5m')
        ->and(Format::age($now - 7200, $now))->toBe('2h')
        ->and(Format::age($now - 172800, $now))->toBe('2d');
});

it('formats dates, times, class names and ids', function () {
    expect(Format::date(null))->toBe('-')
        ->and(Format::date(1_700_000_000.0))->toBe(date('Y-m-d H:i:s', 1_700_000_000))
        ->and(Format::time(null))->toBe('-')
        ->and(Format::time(1_700_000_000.0))->toBe(date('H:i:s', 1_700_000_000))
        ->and(Format::shortClass('App\\Jobs\\ProcessOrder'))->toBe('ProcessOrder')
        ->and(Format::shortClass('ProcessOrder'))->toBe('ProcessOrder')
        ->and(Format::shortId('1234567890'))->toBe('12345678')
        ->and(Format::shortId('1234'))->toBe('1234');
});

it('encodes pretty json', function () {
    expect(Format::json(['a' => 1, 'url' => 'https://example.test/中文']))
        ->toContain('"a": 1')
        ->toContain('https://example.test/中文');
});
