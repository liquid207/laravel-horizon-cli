<?php

declare(strict_types=1);

use CyanRock\LaravelHorizonCli\Support\Payload;

it('unserializes a serialized command payload and strips mangled property names', function () {
    $command = 'O:12:"App\\Jobs\\Foo":2:{s:6:"public";s:3:"yes";s:21:"'."\0".'App\\Jobs\\Foo'."\0".'private";i:7;}';

    $pretty = Payload::prettyData([
        'displayName' => 'App\\Jobs\\Foo',
        'command' => $command,
    ]);

    expect($pretty)->toBe([
        'public' => 'yes',
        'private' => 7,
    ]);
});

it('normalizes nested objects from serialized commands', function () {
    $inner = (object) ['value' => 42];
    $outer = (object) ['inner' => $inner, 'list' => [$inner, 'text']];

    $pretty = Payload::prettyData([
        'displayName' => 'App\\Jobs\\Foo',
        'command' => serialize($outer),
    ]);

    expect($pretty)->toBe([
        'inner' => ['value' => 42],
        'list' => [
            ['value' => 42],
            'text',
        ],
    ]);
});

it('returns raw data when the command cannot be unserialized', function () {
    expect(Payload::prettyData('text'))->toBe('text')
        ->and(Payload::prettyData([]))->toBe([])
        ->and(Payload::prettyData(['command' => 'not-serialized']))->toBe(['command' => 'not-serialized'])
        ->and(Payload::prettyData(['command' => 'O:8:"stdClass":1:{']))->toBe(['command' => 'O:8:"stdClass":1:{']);
});

it('keeps closure command payloads untouched', function () {
    $data = [
        'displayName' => 'Closure',
        'command' => 'O:34:"Illuminate\\Queue\\CallQueuedClosure":1:{s:7:"closure";N;}',
    ];

    expect(Payload::prettyData($data))->toBe($data);
});

it('extracts a batch id from pretty data', function () {
    expect(Payload::batchId(['batchId' => 'batch-1']))->toBe('batch-1')
        ->and(Payload::batchId(['batchId' => 123]))->toBe('123')
        ->and(Payload::batchId(['batchId' => '']))->toBeNull()
        ->and(Payload::batchId(['batchId' => null]))->toBeNull()
        ->and(Payload::batchId(['other' => 'batch-1']))->toBeNull()
        ->and(Payload::batchId('nope'))->toBeNull();
});

it('calculates delayed until timestamps', function () {
    $pushedAt = 1_700_000_000.0;

    expect(Payload::delayedUntil(['delay' => ['h' => 2, 'i' => 30]], $pushedAt))
        ->toBe(date('Y-m-d H:i:s', (int) $pushedAt + 7200 + 1800))
        ->and(Payload::delayedUntil(['delay' => 120], $pushedAt))
        ->toBe(date('Y-m-d H:i:s', (int) $pushedAt + 120))
        ->and(Payload::delayedUntil(['delay' => ['date' => '2023-11-15 03:00:00', 'timezone' => 'UTC']], $pushedAt))
        ->toBe((new DateTimeImmutable('2023-11-15 03:00:00', new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone(date_default_timezone_get()))
            ->format('Y-m-d H:i:s'))
        ->and(Payload::delayedUntil(['delay' => null], $pushedAt))->toBeNull()
        ->and(Payload::delayedUntil(['delay' => []], $pushedAt))->toBeNull()
        ->and(Payload::delayedUntil(['delay' => ['date' => 'not a date']], $pushedAt))->toBeNull()
        ->and(Payload::delayedUntil(['delay' => 60], 0))->toBeNull()
        ->and(Payload::delayedUntil('nope', $pushedAt))->toBeNull();
});

it('detects delayed jobs', function () {
    expect(Payload::isDelayed(['delay' => ['h' => 1]]))->toBeTrue()
        ->and(Payload::isDelayed(['delay' => 30]))->toBeTrue()
        ->and(Payload::isDelayed(['delay' => null], 5))->toBeTrue()
        ->and(Payload::isDelayed(['delay' => false], 0))->toBeFalse()
        ->and(Payload::isDelayed([], null))->toBeFalse()
        ->and(Payload::isDelayed('nope', 10))->toBeTrue();
});

it('normalizes payload tags', function () {
    expect(Payload::tags(['tags' => ['orders', '', 'billing', 'orders', 42]]))
        ->toBe(['orders', 'billing', '42'])
        ->and(Payload::tags(['tags' => '["alpha","beta","alpha"]']))
        ->toBe(['alpha', 'beta'])
        ->and(Payload::tags(['tags' => 'not-json']))->toBe([])
        ->and(Payload::tags(['tags' => null]))->toBe([])
        ->and(Payload::tags([]))->toBe([]);
});
