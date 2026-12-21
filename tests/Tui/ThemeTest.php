<?php

declare(strict_types=1);

use CyanRock\LaravelHorizonCli\Tui\Ansi;
use CyanRock\LaravelHorizonCli\Tui\Theme;

it('renders title bars padded to the full width', function () {
    $line = Theme::titleBar(' Horizon ', ' 12:00:00 ', 30);

    expect(Ansi::strip($line))->toBe(' Horizon '.str_repeat(' ', 11).' 12:00:00 ')
        ->and($line)->toContain("\033[1;38;5;231;48;5;24m");
});

it('renders tabs, section headers and selected rows', function () {
    expect(Ansi::strip(Theme::tabActive('1 Overview')))->toBe(' 1 Overview ')
        ->and(Ansi::strip(Theme::tab('2 Queues')))->toBe(' 2 Queues ')
        ->and(Ansi::strip(Theme::section('QUEUES')))->toBe(' QUEUES')
        ->and(Ansi::strip(Theme::selectedRow('row', 6)))->toBe('row   ')
        ->and(Theme::selectedRow('row', 6))->toContain("\033[1;38;5;231;48;5;25m");
});

it('maps statuses to colors', function () {
    expect(Theme::statusColor('running'))->toBe(42)
        ->and(Theme::statusColor('completed'))->toBe(42)
        ->and(Theme::statusColor('paused'))->toBe(214)
        ->and(Theme::statusColor('pending'))->toBe(214)
        ->and(Theme::statusColor('failed'))->toBe(203)
        ->and(Theme::statusColor('silenced'))->toBe(244)
        ->and(Theme::statusColor('unknown'))->toBe(250);
});

it('renders flash badges, key hints and prompts', function () {
    expect(Ansi::strip(Theme::flash('success', 'done')))->toBe(' OK  done')
        ->and(Ansi::strip(Theme::flash('error', 'bad')))->toBe(' ERR  bad')
        ->and(Ansi::strip(Theme::flash('warning', 'careful')))->toBe(' WARN  careful')
        ->and(Ansi::strip(Theme::flash('info', 'note')))->toBe(' INFO  note')
        ->and(Ansi::strip(Theme::keyHint('j/k', 'Move')))->toBe('<j/k> Move')
        ->and(Ansi::strip(Theme::prompt(':', 'queues')))->toStartWith(':queues');
});
