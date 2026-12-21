<?php

declare(strict_types=1);

use CyanRock\LaravelHorizonCli\Tui\Key;
use CyanRock\LaravelHorizonCli\Tui\KeyParser;

function keyNames(array $keys): array
{
    return array_map(fn (Key $key) => $key->name === 'char' ? $key->text : $key->name, $keys);
}

it('parses printable characters and utf-8', function () {
    $parser = new KeyParser;

    $keys = $parser->feed('ab中');

    expect(keyNames($keys))->toBe(['a', 'b', '中'])
        ->and($parser->hasPending())->toBeFalse();
});

it('parses control keys', function () {
    $parser = new KeyParser;

    expect(keyNames($parser->feed("\r\t\x7f\x15\x04\x03")))
        ->toBe(['enter', 'tab', 'backspace', 'ctrl+u', 'ctrl+d', 'ctrl+c']);
});

it('parses escape sequences and buffers partial input', function () {
    $parser = new KeyParser;

    expect(keyNames($parser->feed("\x1b")))->toBe([])
        ->and($parser->hasPending())->toBeTrue()
        ->and(keyNames($parser->feed('[A')))->toBe(['up']);

    expect(keyNames($parser->feed("\x1b[B\x1b[C\x1b[D\x1b[H\x1b[F")))
        ->toBe(['down', 'right', 'left', 'home', 'end']);

    expect(keyNames($parser->feed("\x1b[5~\x1b[6~\x1b[3~\x1b[Z\x1bOA")))
        ->toBe(['pgup', 'pgdn', 'delete', 'shift+tab', 'up']);
});

it('ignores unknown csi sequences', function () {
    $parser = new KeyParser;

    expect($parser->feed("\x1b[999~x"))->toHaveCount(1)
        ->and(keyNames($parser->feed('x')))->toBe(['x']);
});

it('flushes a pending escape as esc', function () {
    $parser = new KeyParser;

    expect($parser->feed("\x1b"))->toBe([]);
    expect(keyNames($parser->flush()))->toBe(['esc'])
        ->and($parser->hasPending())->toBeFalse();

    $parser->feed("\x1b[");
    expect(keyNames($parser->flush()))->toBe(['esc']);
});

it('returns esc when followed by another key', function () {
    $parser = new KeyParser;

    expect(keyNames($parser->feed("\x1bq")))->toBe(['esc', 'q']);
});
