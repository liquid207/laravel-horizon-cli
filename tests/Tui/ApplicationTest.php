<?php

declare(strict_types=1);

use Shuai\LaravelHorizonCli\Tui\Ansi;
use Shuai\LaravelHorizonCli\Tui\Application;
use Shuai\LaravelHorizonCli\Tui\Key;

it('boots on the overview dashboard', function () {
    $application = makeHorizonApplication();
    $application->boot();

    $output = renderPlain($application);

    expect($application->page())->toBe('overview')
        ->and($application->detail())->toBeNull()
        ->and($application->shouldQuit())->toBeFalse()
        ->and($application->refreshInterval())->toBe(5)
        ->and($output)->toContain('Horizon >')
        ->and($output)->toContain('Overview')
        ->and($output)->toContain('HORIZON STATUS')
        ->and($output)->toContain('running')
        ->and($output)->toContain('1 (0 paused)')
        ->and($output)->toContain('Jobs / min')
        ->and($output)->toContain('14')
        ->and($output)->toContain('Failed (1h)')
        ->and($output)->toContain('redis:default: 250ms')
        ->and($output)->toContain('QUEUES (2)')
        ->and($output)->toContain('MASTERS (1)')
        ->and($output)->toContain('master-1')
        ->and($output)->toContain('Updated')
        ->and($output)->toContain('<j/k> Scroll');
});

it('renders empty overview states', function () {
    $data = mockHorizonData([
        'overview' => fn () => array_merge(horizonTestOverview(), [
            'masters' => [],
            'masters_count' => 0,
            'supervisors_count' => 0,
            'paused_masters' => 0,
            'wait_queue' => null,
            'wait_seconds' => null,
            'queue_with_max_runtime' => '-',
            'queue_with_max_throughput' => '-',
            'failed_jobs' => 0,
            'total_failed' => 0,
            'status' => 'inactive',
        ]),
        'queues' => fn () => [],
    ]);

    $application = makeHorizonApplication($data);
    $application->boot();
    $output = renderPlain($application);

    expect($output)->toContain('inactive')
        ->and($output)->toContain('QUEUES (0)')
        ->and($output)->toContain('No queues.')
        ->and($output)->toContain('MASTERS (0)')
        ->and($output)->toContain('No masters.')
        ->and($output)->toContain('Wait');
});

it('navigates pages with number keys, tab and arrows', function () {
    $application = makeHorizonApplication();
    $application->boot();

    $application->handleKey(Key::char('2'));
    expect($application->page())->toBe('queues')
        ->and(renderPlain($application))->toContain('Queues')
        ->toContain('default')
        ->toContain('mail');

    $application->handleKey(Key::char('3'));
    expect($application->page())->toBe('supervisors')
        ->and(renderPlain($application))->toContain('supervisor-1')
        ->toContain('inactive');

    $application->handleKey(Key::named('tab'));
    expect($application->page())->toBe('jobs');

    $application->handleKey(Key::named('shift+tab'));
    expect($application->page())->toBe('supervisors');

    $application->handleKey(Key::char('5'));
    expect($application->page())->toBe('failed');

    $application->handleKey(Key::char('6'));
    expect($application->page())->toBe('batches')
        ->and(renderPlain($application))->toContain('Import orders');

    $application->handleKey(Key::char('7'));
    expect($application->page())->toBe('metrics');

    $application->handleKey(Key::char('8'));
    expect($application->page())->toBe('tags')
        ->and(renderPlain($application))->toContain('Monitoring');

    $application->handleKey(Key::char('1'));
    expect($application->page())->toBe('overview');

    $application->handleKey(Key::named('right'));
    expect($application->page())->toBe('queues');

    $application->handleKey(Key::named('right'));
    expect($application->page())->toBe('supervisors');

    $application->handleKey(Key::named('left'));
    expect($application->page())->toBe('queues');

    $application->handleKey(Key::named('left'));
    expect($application->page())->toBe('overview');
});

it('cycles job and metric subtabs with left and right keys', function () {
    $application = makeHorizonApplication();
    $application->boot();

    $application->handleKey(Key::char('4'));
    expect($application->page())->toBe('jobs')
        ->and(renderPlain($application))->toContain('Jobs (Recent)')
        ->toContain('rec00001');

    $application->handleKey(Key::named('right'));
    expect(renderPlain($application))->toContain('Jobs (Completed)')
        ->toContain('comp0001');

    $application->handleKey(Key::named('right'));
    expect(renderPlain($application))->toContain('Jobs (Silenced)')
        ->toContain('sil00001');

    $application->handleKey(Key::named('right'));
    expect(renderPlain($application))->toContain('Jobs (Pending)')
        ->toContain('pend0001')
        ->toContain('SendMail');

    $application->handleKey(Key::named('left'));
    expect(renderPlain($application))->toContain('Jobs (Silenced)');

    $application->handleKey(Key::char('7'));
    expect(renderPlain($application))->toContain('Metrics > Jobs')
        ->toContain('ProcessOrder')
        ->toContain('120')
        ->toContain('250ms');

    $application->handleKey(Key::named('right'));
    expect(renderPlain($application))->toContain('Metrics > Queues')
        ->toContain('default')
        ->toContain('80')
        ->toContain('400ms');

    $application->handleKey(Key::named('left'));
    expect(renderPlain($application))->toContain('Metrics > Jobs');
});

it('moves selection and opens queue details', function () {
    $application = makeHorizonApplication();
    $application->boot();
    $application->handleKey(Key::char('2'));

    $application->handleKey(Key::named('down'));
    $application->handleKey(Key::named('enter'));

    expect($application->detail())->not->toBeNull()
        ->and($application->detail()['kind'])->toBe('queue')
        ->and($application->detail()['row']['name'])->toBe('mail')
        ->and(renderPlain($application))->toContain('Queues > mail')
        ->toContain('Queue');

    $application->handleKey(Key::named('esc'));
    expect($application->detail())->toBeNull();

    $application->handleKey(Key::named('up'));
    $application->handleKey(Key::named('enter'));

    $output = renderPlain($application);

    expect($output)->toContain('Queues > default')
        ->and($output)->toContain('SPLIT QUEUES')
        ->and($output)->toContain('default:high');

    $application->handleKey(Key::named('esc'));

    $application->handleKey(Key::named('end'));
    $application->handleKey(Key::named('enter'));
    expect($application->detail()['row']['name'])->toBe('mail');

    $application->handleKey(Key::named('esc'));
    $application->handleKey(Key::named('home'));
    $application->handleKey(Key::named('enter'));
    expect($application->detail()['row']['name'])->toBe('default');
});

it('filters lists live and clears filters', function () {
    $application = makeHorizonApplication();
    $application->boot();
    $application->handleKey(Key::char('2'));

    $application->handleKey(Key::char('/'));
    expect(renderPlain($application))->toContain('Filter:');

    typeInto($application, 'mail');
    $live = renderPlain($application);
    expect($live)->toContain('mail')
        ->and($live)->not->toContain('default');

    $application->handleKey(Key::named('enter'));
    $filtered = renderPlain($application);
    expect($filtered)->toContain('1 item')
        ->and($filtered)->toContain('filter: mail')
        ->and($filtered)->toContain('mail')
        ->and($filtered)->not->toContain('default');

    $application->handleKey(Key::named('enter'));
    expect($application->detail()['row']['name'])->toBe('mail');
    $application->handleKey(Key::named('esc'));

    $application->handleKey(Key::named('esc'));
    $cleared = renderPlain($application);
    expect($cleared)->toContain('default')
        ->and($cleared)->not->toContain('filter: mail')
        ->and($cleared)->toContain('2 items');
});

it('supports filter input editing and no-match state', function () {
    $application = makeHorizonApplication();
    $application->boot();
    $application->handleKey(Key::char('2'));

    $application->handleKey(Key::char('/'));
    typeInto($application, 'mail');
    $application->handleKey(Key::named('backspace'));
    expect(renderPlain($application))->toContain('Filter: mai');

    $application->handleKey(Key::named('ctrl+u'));
    expect(renderPlain($application))->toContain('Filter:');

    typeInto($application, 'zzz');
    $application->handleKey(Key::named('enter'));

    $output = renderPlain($application);
    expect($output)->toContain('No resources match filter "zzz".')
        ->and($output)->toContain('0 items')
        ->and($output)->toContain('filter: zzz');

    $application->handleKey(Key::char('/'));
    typeInto($application, 'more');
    $application->handleKey(Key::named('esc'));

    $restored = renderPlain($application);
    expect($restored)->toContain('filter: zzz')
        ->and($restored)->not->toContain('more');
});

it('keeps filters per state and disables filtering on overview', function () {
    $application = makeHorizonApplication();
    $application->boot();

    $application->handleKey(Key::char('/'));
    expect(renderPlain($application))->toContain('Filter is not available on Overview.');
    $application->handleKey(Key::char('2'));

    $application->handleKey(Key::char('/'));
    typeInto($application, 'mail');
    $application->handleKey(Key::named('enter'));

    $application->handleKey(Key::char('3'));
    expect(renderPlain($application))->toContain('supervisor-1');

    $application->handleKey(Key::char('2'));
    $output = renderPlain($application);
    expect($output)->toContain('filter: mail')
        ->and($output)->toContain('mail')
        ->and($output)->not->toContain('default');
});

it('filters failed jobs and reflects the filtered count', function () {
    $application = makeHorizonApplication();
    $application->boot();
    $application->handleKey(Key::char('5'));

    $application->handleKey(Key::char('/'));
    typeInto($application, 'sendmail');
    $application->handleKey(Key::named('enter'));

    $output = renderPlain($application);
    expect($output)->toContain('1 of 2 failed jobs')
        ->and($output)->toContain('fail0002')
        ->and($output)->not->toContain('ChargeCard');
});

it('runs commands from the command prompt', function () {
    $application = makeHorizonApplication();
    $application->boot();

    $application->handleKey(Key::char(':'));
    typeCommand($application, 'queues');
    expect($application->page())->toBe('queues');

    $application->handleKey(Key::char(':'));
    typeCommand($application, 'jobs completed');
    expect($application->page())->toBe('jobs')
        ->and(renderPlain($application))->toContain('Jobs (Completed)');

    $application->handleKey(Key::char(':'));
    typeCommand($application, 'metrics queues');
    expect($application->page())->toBe('metrics')
        ->and(renderPlain($application))->toContain('Metrics > Queues');

    $application->handleKey(Key::char(':'));
    typeCommand($application, 'supervisors');
    expect($application->page())->toBe('supervisors');

    $application->handleKey(Key::char(':'));
    typeCommand($application, 'failed');
    expect($application->page())->toBe('failed');

    $application->handleKey(Key::char(':'));
    typeCommand($application, 'batches');
    expect($application->page())->toBe('batches');

    $application->handleKey(Key::char(':'));
    typeCommand($application, 'tags');
    expect($application->page())->toBe('tags');

    $application->handleKey(Key::char(':'));
    typeCommand($application, 'monitoring');
    expect($application->page())->toBe('tags');

    $application->handleKey(Key::char(':'));
    typeCommand($application, 'overview');
    expect($application->page())->toBe('overview')
        ->and(renderPlain($application))->toContain('HORIZON STATUS');

    $application->handleKey(Key::char(':'));
    typeCommand($application, 'refresh');
    expect(renderPlain($application))->toContain('Refreshed.');

    $application->handleKey(Key::char(':'));
    typeInto($application, 'help');
    $application->handleKey(Key::named('enter'));
    expect(renderPlain($application))->toContain('KEYBOARD SHORTCUTS');
    $application->handleKey(Key::named('esc'));

    $application->handleKey(Key::char(':'));
    typeCommand($application, 'quit');
    expect($application->shouldQuit())->toBeTrue();
});

it('reports unknown commands and invalid command arguments', function () {
    $application = makeHorizonApplication();
    $application->boot();

    $application->handleKey(Key::char(':'));
    typeCommand($application, 'bogus');

    expect($application->page())->toBe('overview')
        ->and(renderPlain($application))->toContain('Unknown command: bogus')
        ->and(renderPlain($application))->toContain('ERR');

    $application->handleKey(Key::char(':'));
    typeCommand($application, 'jobs nope');

    expect($application->page())->toBe('overview')
        ->and(renderPlain($application))->toContain('Unknown job type: nope');

    $application->handleKey(Key::char(':'));
    typeCommand($application, 'metrics nope');

    expect($render = renderPlain($application))->toContain('Unknown metric type: nope');
});

it('retries and forgets failed jobs from the failed list', function () {
    $calls = [];
    $actions = mockHorizonActions([
        'retryFailedJob' => function (string $id) use (&$calls): void {
            $calls[] = ['retry', $id];
        },
        'forgetFailedJob' => function (string $id) use (&$calls): void {
            $calls[] = ['forget', $id];
        },
    ]);
    $application = makeHorizonApplication(null, $actions);
    $application->boot();
    $application->handleKey(Key::char('5'));

    $output = renderPlain($application);
    expect($output)->toContain('fail0001')
        ->and($output)->toContain('ChargeCard')
        ->and($output)->toContain('RuntimeException: Card declined')
        ->and($output)->toContain('fail0002');

    $application->handleKey(Key::char('R'));
    expect(renderPlain($application))->toContain('Confirm: Retry failed job #fail0001 (ChargeCard)? [y/N]');
    $application->handleKey(Key::char('n'));
    expect($calls)->toBe([]);

    $application->handleKey(Key::char('R'));
    $application->handleKey(Key::char('y'));

    expect($calls)->toBe([['retry', 'fail0001']])
        ->and(renderPlain($application))->toContain('Retried failed job #fail0001');

    $application->handleKey(Key::named('down'));
    $application->handleKey(Key::char('d'));
    expect(renderPlain($application))->toContain('Confirm: Forget failed job #fail0002 (SendMail)? This cannot be undone.');
    $application->handleKey(Key::char('y'));

    expect($calls)->toBe([
        ['retry', 'fail0001'],
        ['forget', 'fail0002'],
    ])->and(renderPlain($application))->toContain('Forgot failed job #fail0002');
});

it('reports action failures through the flash line', function () {
    $actions = mockHorizonActions([
        'retryFailedJob' => fn (string $id) => throw new RuntimeException('redis unavailable'),
    ]);
    $application = makeHorizonApplication(null, $actions);
    $application->boot();
    $application->handleKey(Key::char('5'));

    $application->handleKey(Key::char('R'));
    $application->handleKey(Key::char('y'));

    expect(renderPlain($application))->toContain('ERR')
        ->and(renderPlain($application))->toContain('redis unavailable');
});

it('shows failed job details and acts from the detail view', function () {
    $calls = [];
    $actions = mockHorizonActions([
        'retryFailedJob' => function (string $id) use (&$calls): void {
            $calls[] = ['retry', $id];
        },
        'forgetFailedJob' => function (string $id) use (&$calls): void {
            $calls[] = ['forget', $id];
        },
    ]);
    $application = makeHorizonApplication(null, $actions);
    $application->boot();
    $application->handleKey(Key::char('5'));
    $application->handleKey(Key::named('enter'));

    $output = renderPlain($application);

    expect($application->detail()['kind'])->toBe('job')
        ->and($application->detail()['source'])->toBe('failed')
        ->and($output)->toContain('Failed Jobs > Job #fail0001')
        ->and($output)->toContain('PAYLOAD')
        ->and($output)->toContain('EXCEPTION')
        ->and($output)->toContain('RuntimeException: Card declined')
        ->and($output)->toContain('ChargeCard');

    $application->handleKey(Key::char('R'));
    $application->handleKey(Key::char('n'));
    expect($application->detail())->not->toBeNull();

    $application->handleKey(Key::char('R'));
    $application->handleKey(Key::char('y'));

    expect($calls)->toBe([['retry', 'fail0001']])
        ->and($application->detail())->toBeNull()
        ->and(renderPlain($application))->toContain('Retried failed job #fail0001');

    $application->handleKey(Key::named('enter'));
    $application->handleKey(Key::char('d'));
    $application->handleKey(Key::char('y'));

    expect($calls)->toBe([
        ['retry', 'fail0001'],
        ['forget', 'fail0001'],
    ])->and($application->detail())->toBeNull()
        ->and(renderPlain($application))->toContain('Forgot failed job #fail0001');
});

it('ignores retry and forget on non-failed jobs', function () {
    $application = makeHorizonApplication();
    $application->boot();
    $application->handleKey(Key::char('4'));
    $application->handleKey(Key::named('enter'));

    $application->handleKey(Key::char('R'));
    $application->handleKey(Key::char('d'));

    expect(renderPlain($application))->toContain('App\\Jobs\\ProcessOrder')
        ->and(renderPlain($application))->not->toContain('Confirm:');
});

it('pauses and resumes supervisors with confirmation', function () {
    $calls = [];
    $actions = mockHorizonActions([
        'pauseSupervisor' => function (string $name) use (&$calls): void {
            $calls[] = ['pause', $name];
        },
        'continueSupervisor' => function (string $name) use (&$calls): void {
            $calls[] = ['continue', $name];
        },
    ]);
    $application = makeHorizonApplication(null, $actions);
    $application->boot();
    $application->handleKey(Key::char('3'));

    $application->handleKey(Key::char('p'));
    expect(renderPlain($application))->toContain('Confirm: Pause supervisor supervisor-1?');
    $application->handleKey(Key::named('esc'));
    expect($calls)->toBe([]);

    $application->handleKey(Key::char('p'));
    $application->handleKey(Key::char('y'));

    expect($calls)->toBe([['pause', 'master-1:supervisor-1']])
        ->and(renderPlain($application))->toContain('Paused supervisor supervisor-1');

    $application->handleKey(Key::named('down'));
    $application->handleKey(Key::char('p'));
    expect(renderPlain($application))->toContain('Confirm: Resume supervisor supervisor-2?');
    $application->handleKey(Key::char('y'));

    expect($calls)->toBe([
        ['pause', 'master-1:supervisor-1'],
        ['continue', 'master-1:supervisor-2'],
    ])->and(renderPlain($application))->toContain('Resumed supervisor supervisor-2');

    $application->handleKey(Key::named('down'));
    $application->handleKey(Key::char('p'));

    expect(renderPlain($application))->toContain('Supervisor is inactive.')
        ->and($application->detail())->toBeNull();
});

it('pauses a supervisor from its detail view', function () {
    $calls = [];
    $actions = mockHorizonActions([
        'pauseSupervisor' => function (string $name) use (&$calls): void {
            $calls[] = $name;
        },
    ]);
    $application = makeHorizonApplication(null, $actions);
    $application->boot();
    $application->handleKey(Key::char('3'));
    $application->handleKey(Key::named('enter'));

    $output = renderPlain($application);
    expect($application->detail()['kind'])->toBe('supervisor')
        ->and($output)->toContain('Supervisors > supervisor-1')
        ->and($output)->toContain('WORKERS')
        ->and($output)->toContain('redis:default')
        ->and($output)->toContain('OPTIONS')
        ->and($output)->toContain('"balance": "auto"');

    $application->handleKey(Key::char('p'));
    expect(renderPlain($application))->toContain('Confirm: Pause supervisor supervisor-1?');
    $application->handleKey(Key::char('y'));

    expect($calls)->toBe(['master-1:supervisor-1'])
        ->and($application->detail())->toBeNull()
        ->and(renderPlain($application))->toContain('Paused supervisor supervisor-1');
});

it('opens metrics details with snapshots', function () {
    $application = makeHorizonApplication();
    $application->boot();
    $application->handleKey(Key::char('7'));
    $application->handleKey(Key::named('enter'));

    $output = renderPlain($application);

    expect($application->detail()['kind'])->toBe('metric')
        ->and($application->detail()['source'])->toBe('jobs')
        ->and($output)->toContain('Metrics > Jobs > ProcessOrder')
        ->and($output)->toContain('SNAPSHOTS (2)')
        ->and($output)->toContain('150')
        ->and($output)->toContain('300ms')
        ->and($output)->toContain('100')
        ->and($output)->toContain('200ms')
        ->and($output)->not->toContain('WAIT');

    $application->handleKey(Key::named('esc'));
    $application->handleKey(Key::named('right'));
    $application->handleKey(Key::named('enter'));

    $queueOutput = renderPlain($application);

    expect($application->detail()['source'])->toBe('queues')
        ->and($queueOutput)->toContain('Metrics > Queues > default')
        ->and($queueOutput)->toContain('SNAPSHOTS (2)')
        ->and($queueOutput)->toContain('WAIT')
        ->and($queueOutput)->toContain('100ms')
        ->and($queueOutput)->toContain('200ms');
});

it('reports metric snapshot errors inside the detail view', function () {
    $data = mockHorizonData([
        'metricSnapshots' => fn (string $kind, string $name) => throw new RuntimeException('metrics down'),
    ]);
    $application = makeHorizonApplication($data);
    $application->boot();
    $application->handleKey(Key::char('7'));
    $application->handleKey(Key::named('enter'));

    $output = renderPlain($application);

    expect($application->detail()['kind'])->toBe('metric')
        ->and($output)->toContain('No snapshots recorded.')
        ->and($output)->toContain('metrics down')
        ->and($output)->toContain('ERR');
});

it('opens tag details with recent jobs', function () {
    $seen = [];
    $data = mockHorizonData([
        'tagDetail' => function (string $tag) use (&$seen) {
            $seen[] = $tag;

            return horizonTestTagDetail();
        },
    ]);
    $application = makeHorizonApplication($data);
    $application->boot();
    $application->handleKey(Key::char('8'));

    $list = renderPlain($application);
    expect($list)->toContain('Monitoring')
        ->and($list)->toContain('orders')
        ->and($list)->toContain('billing');

    $application->handleKey(Key::named('enter'));

    $output = renderPlain($application);

    expect($application->detail()['kind'])->toBe('tag')
        ->and($seen)->toBe(['orders'])
        ->and($output)->toContain('Monitoring > orders')
        ->and($output)->toContain('Recent jobs')
        ->and($output)->toContain('RECENT JOBS (1)')
        ->and($output)->toContain('tagjob01')
        ->and($output)->toContain('ProcessOrder');
});

it('opens batch details', function () {
    $application = makeHorizonApplication();
    $application->boot();
    $application->handleKey(Key::char('6'));

    $list = renderPlain($application);
    expect($list)->toContain('batch-12')
        ->and($list)->toContain('Import orders')
        ->and($list)->toContain('7/10 (70%)')
        ->and($list)->toContain('pending');

    $application->handleKey(Key::named('enter'));

    $output = renderPlain($application);

    expect($application->detail()['kind'])->toBe('batch')
        ->and($output)->toContain('Batches > batch-12')
        ->and($output)->toContain('7 / 10 (70%)')
        ->and($output)->toContain('FAILED JOB IDS')
        ->and($output)->toContain('fail0001')
        ->and($output)->toContain('OPTIONS')
        ->and($output)->toContain('"allowFailures": true');
});

it('shows batch repository errors', function () {
    $data = mockHorizonData([
        'batches' => fn () => ['batches' => [], 'error' => 'Batches table is not available: no such table'],
    ]);
    $application = makeHorizonApplication($data);
    $application->boot();
    $application->handleKey(Key::char('6'));

    $output = renderPlain($application);

    expect($output)->toContain('Error loading data')
        ->and($output)->toContain('Batches table is not available: no such table')
        ->and($output)->toContain('Press r to retry.');
});

it('opens job details for other job types', function () {
    $application = makeHorizonApplication();
    $application->boot();
    $application->handleKey(Key::char('4'));
    $application->handleKey(Key::named('enter'));

    $output = renderPlain($application);

    expect($application->detail()['kind'])->toBe('job')
        ->and($application->detail()['source'])->toBe('recent')
        ->and($output)->toContain('Jobs (Recent) > Job #rec00001')
        ->and($output)->toContain('PAYLOAD')
        ->and($output)->toContain('"displayName": "App\\\\Jobs\\\\ProcessOrder"')
        ->and($output)->not->toContain('EXCEPTION');
});

it('renders empty lists', function () {
    $data = mockHorizonData(['queues' => fn () => []]);
    $application = makeHorizonApplication($data);
    $application->boot();
    $application->handleKey(Key::char('2'));

    expect(renderPlain($application))->toContain('No resources found.')
        ->and(renderPlain($application))->toContain('0 items');
});

it('toggles and scrolls help', function () {
    $application = makeHorizonApplication();
    $application->boot();

    $application->handleKey(Key::char('?'));
    $output = renderPlain($application, 100, 30);

    expect($output)->toContain('Help')
        ->and($output)->toContain('KEYBOARD SHORTCUTS')
        ->and($output)->toContain('PAGE ACTIONS')
        ->and($output)->toContain('COMMANDS (:)')
        ->and($output)->toContain('<Esc/?> Close')
        ->and($output)->toContain('Confirm or cancel a pending action')
        ->and($output)->toContain('Clear filter or command input');

    $application->handleKey(Key::char('G'));
    expect(renderPlain($application, 100, 30))->toContain('Auto-refreshing every 5s.');

    $application->handleKey(Key::char('g'));
    $application->handleKey(Key::char('?'));
    expect(renderPlain($application))->toContain('HORIZON STATUS');

    $application->handleKey(Key::char('?'));
    $application->handleKey(Key::named('esc'));
    expect(renderPlain($application))->toContain('HORIZON STATUS');
});

it('shows k9s-style shortcut hints for the active page', function () {
    $application = makeHorizonApplication();
    $application->boot();

    expect(renderPlain($application))
        ->toContain('<j/k> Scroll')
        ->toContain('<g/G> Top/Bottom')
        ->toContain('<:> Command')
        ->toContain('<?> Help')
        ->toContain('<q> Quit');

    $application->handleKey(Key::char('4'));
    expect(renderPlain($application))
        ->toContain('<j/k> Move')
        ->toContain('<Enter> Details')
        ->toContain('<←/→> Type')
        ->toContain('</> Filter')
        ->and(renderPlain($application))->not->toContain('<R> Retry');

    $application->handleKey(Key::char('5'));
    expect(renderPlain($application))
        ->toContain('<R> Retry')
        ->toContain('<d> Forget');

    $application->handleKey(Key::char('3'));
    expect(renderPlain($application))
        ->toContain('<p> Pause/Resume');
});

it('switches shortcut hints for prompts, confirmations and details', function () {
    $application = makeHorizonApplication();
    $application->boot();
    $application->handleKey(Key::char('5'));
    $application->handleKey(Key::char('R'));

    $confirm = renderPlain($application);
    expect($confirm)
        ->toContain('<y> Confirm')
        ->toContain('<n/Esc> Cancel')
        ->and($confirm)->not->toContain('<R> Retry');

    $application->handleKey(Key::char('n'));
    expect(renderPlain($application))->toContain('<R> Retry');

    $application->handleKey(Key::named('enter'));
    $application->handleKey(Key::char('R'));
    $detailConfirm = renderPlain($application);
    expect($detailConfirm)
        ->toContain('<y> Confirm')
        ->toContain('<n/Esc> Cancel')
        ->and($detailConfirm)->not->toContain('<Esc> Back');

    $application->handleKey(Key::named('esc'));
    expect(renderPlain($application))
        ->toContain('<Esc> Back')
        ->toContain('<q> Quit');
    $application->handleKey(Key::named('esc'));

    $application->handleKey(Key::char('/'));
    $filter = renderPlain($application);
    expect($filter)
        ->toContain('<Enter> Apply')
        ->toContain('<Esc> Cancel')
        ->toContain('<Ctrl+U> Clear')
        ->and($filter)->not->toContain('<R> Retry');

    $application->handleKey(Key::named('esc'));
    $application->handleKey(Key::char(':'));
    $command = renderPlain($application);
    expect($command)
        ->toContain('<Enter> Run')
        ->toContain('<Esc> Cancel')
        ->and($command)->not->toContain('<R> Retry');
});

it('fits shortcut hints into narrow terminals without cutting them', function () {
    $application = makeHorizonApplication();
    $application->boot();
    $application->handleKey(Key::char('5'));

    $lines = $application->render(80, 20);
    $hint = Ansi::strip($lines[count($lines) - 1]);

    expect(mb_strwidth($hint, 'UTF-8'))->toBeLessThanOrEqual(80)
        ->and($hint)->toContain('<j/k> Move')
        ->and($hint)->toContain('<Enter> Details')
        ->and($hint)->toContain('<R> Retry')
        ->and($hint)->toContain('<d> Forget')
        ->and($hint)->toContain('<?> Help')
        ->and($hint)->not->toContain('…');
});

it('scrolls job details', function () {
    $application = makeHorizonApplication();
    $application->boot();
    $application->handleKey(Key::char('5'));
    $application->handleKey(Key::named('enter'));

    $top = renderPlain($application, 100, 14);
    $application->handleKey(Key::char('j'));
    $afterDown = renderPlain($application, 100, 14);

    expect($afterDown)->not->toBe($top)
        ->and($application->detail()['scroll'])->toBe(1);

    $application->handleKey(Key::char('G'));
    renderPlain($application, 100, 14);
    expect($application->detail()['scroll'])->toBeGreaterThan(1);

    $application->handleKey(Key::char('g'));
    renderPlain($application, 100, 14);
    expect($application->detail()['scroll'])->toBe(0);

    $application->handleKey(Key::named('pgdn'));
    renderPlain($application, 100, 14);
    expect($application->detail()['scroll'])->toBeGreaterThan(0);

    $application->handleKey(Key::named('esc'));
    expect($application->detail())->toBeNull();
});

it('scrolls the overview dashboard', function () {
    $application = makeHorizonApplication();
    $application->boot();

    $top = renderPlain($application, 120, 18);
    $application->handleKey(Key::char('j'));
    $application->handleKey(Key::char('G'));
    $bottom = renderPlain($application, 120, 18);

    expect($bottom)->not->toBe($top);

    $application->handleKey(Key::char('g'));
    expect(renderPlain($application, 120, 18))->toBe($top);
});

it('quits with q and ctrl+c', function () {
    $application = makeHorizonApplication();
    $application->boot();

    $application->handleKey(Key::char('q'));
    expect($application->shouldQuit())->toBeTrue();

    $application2 = makeHorizonApplication();
    $application2->boot();
    $application2->handleKey(Key::named('ctrl+c'));
    expect($application2->shouldQuit())->toBeTrue();

    $application3 = makeHorizonApplication();
    $application3->boot();
    $application3->handleKey(Key::named('esc'));
    expect($application3->shouldQuit())->toBeFalse();
});

it('shows data errors and recovers when other pages load', function () {
    $data = mockHorizonData([
        'overview' => fn () => throw new RuntimeException('redis connection refused'),
    ]);
    $application = makeHorizonApplication($data);
    $application->boot();

    $error = renderPlain($application);
    expect($error)->toContain('Error loading data')
        ->and($error)->toContain('redis connection refused')
        ->and($error)->toContain('Press r to retry.')
        ->and($error)->toContain('Error');

    $application->handleKey(Key::char('r'));
    expect(renderPlain($application))->toContain('redis connection refused');

    $application->handleKey(Key::char('2'));
    expect(renderPlain($application))->toContain('default')
        ->and(renderPlain($application))->not->toContain('Error loading data');

    $application->handleKey(Key::char('1'));
    expect(renderPlain($application))->toContain('redis connection refused');
});

it('keeps job list errors isolated by job type', function () {
    $data = mockHorizonData([
        'jobs' => function (string $type) {
            if ($type === 'recent') {
                throw new RuntimeException('recent jobs failed');
            }

            return horizonTestJobsByType()[$type];
        },
    ]);
    $application = makeHorizonApplication($data);
    $application->boot();
    $application->handleKey(Key::char('4'));

    expect(renderPlain($application))->toContain('recent jobs failed');

    $application->handleKey(Key::named('right'));
    $output = renderPlain($application);
    expect($output)->toContain('comp0001')
        ->and($output)->not->toContain('recent jobs failed');

    $application->handleKey(Key::named('left'));
    expect(renderPlain($application))->toContain('recent jobs failed');
});

it('refreshes on demand and expires flash messages', function () {
    $now = 1_700_000_000.0;
    $calls = 0;
    $data = mockHorizonData([
        'queues' => function () use (&$calls) {
            $calls++;

            return horizonTestQueues();
        },
    ]);
    $application = new Application($data, mockHorizonActions(), 5, function () use (&$now) {
        return $now;
    });
    $application->boot();
    $application->handleKey(Key::char('2'));
    expect($calls)->toBe(2);

    $application->handleKey(Key::char('r'));
    expect($calls)->toBe(3)
        ->and(renderPlain($application))->toContain('Refreshed.');

    $application->handleKey(Key::char(':'));
    typeCommand($application, 'refresh');
    expect($calls)->toBe(4);

    $now += 11;
    expect(renderPlain($application))->not->toContain('Refreshed.');
});

it('renders the refresh interval in the title bar', function () {
    $application = makeHorizonApplication(null, null, 2);
    $application->boot();

    expect(renderPlain($application))->toContain('refresh 2s')
        ->and($application->refreshInterval())->toBe(2);
});

it('clamps the refresh interval to at least one second', function () {
    $application = makeHorizonApplication(null, null, 0);

    expect($application->refreshInterval())->toBe(1);
});

it('produces frames sized to the terminal height', function () {
    $application = makeHorizonApplication();
    $application->boot();

    expect($application->render(80, 10))->toHaveCount(10)
        ->and($application->render(80, 5))->toHaveCount(5)
        ->and($application->render(80, 3))->toHaveCount(5);
});
