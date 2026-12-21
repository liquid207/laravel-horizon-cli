<?php

declare(strict_types=1);

use CyanRock\LaravelHorizonCli\Data\HorizonActions;
use CyanRock\LaravelHorizonCli\Data\HorizonData;
use CyanRock\LaravelHorizonCli\Support\Format;
use CyanRock\LaravelHorizonCli\Tui\Application;
use CyanRock\LaravelHorizonCli\Tui\Key;

function bootedHorizonApp(
    ?HorizonData $data = null,
    ?HorizonActions $actions = null,
    int $refreshInterval = 5,
    ?callable $clock = null,
): Application {
    $application = makeHorizonApplication($data, $actions, $refreshInterval, $clock);
    $application->boot();

    return $application;
}

it('renders the dashboard with overview stats, workload and masters', function () {
    $application = bootedHorizonApp();
    $output = renderPlain($application);

    expect($output)
        ->toContain('Horizon > workbench > Dashboard')
        ->toContain('refresh 5s')
        ->toContain('1 Dashboard')
        ->toContain('8 Failed Jobs')
        ->toContain('OVERVIEW')
        ->toContain('Jobs Per Minute')
        ->toContain('14')
        ->toContain('Jobs Past Hour')
        ->toContain('Failed Jobs Past 7 Days')
        ->toContain('Active')
        ->toContain('Total Processes')
        ->toContain('Max Wait Time')
        ->toContain('250ms (default)')
        ->toContain('Max Runtime')
        ->toContain('Max Throughput')
        ->toContain('CURRENT WORKLOAD')
        ->toContain('QUEUE')
        ->toContain('JOBS')
        ->toContain('PROCESSES')
        ->toContain('WAIT')
        ->toContain('default')
        ->toContain('500ms')
        ->toContain('> default:high')
        ->toContain('MASTER master-1')
        ->toContain('SUPERVISOR')
        ->toContain('CONNECTION')
        ->toContain('QUEUES')
        ->toContain('BALANCING')
        ->toContain('supervisor-1')
        ->toContain('supervisor-2 [paused]')
        ->toContain('supervisor-3 [inactive]')
        ->toContain('Disabled')
        ->toContain('Updated '.Format::time(1_700_000_000.0));
});

it('shows paused master count in dashboard status', function () {
    $dashboard = horizonTestDashboard();
    $dashboard['stats']['paused_masters'] = 1;

    $application = bootedHorizonApp(mockHorizonData([
        'dashboard' => fn () => $dashboard,
    ]));

    expect(renderPlain($application))->toContain('Active (1 paused)');
});

it('shows inactive dashboard state when there are no masters', function () {
    $dashboard = horizonTestDashboard();
    $dashboard['stats']['status'] = 'inactive';
    $dashboard['stats']['paused_masters'] = 0;
    $dashboard['masters'] = [];
    $dashboard['workload'] = [];

    $application = bootedHorizonApp(mockHorizonData([
        'dashboard' => fn () => $dashboard,
    ]));
    $output = renderPlain($application);

    expect($output)->toContain('Inactive')
        ->and($output)->not->toContain('CURRENT WORKLOAD')
        ->and($output)->not->toContain('MASTER ');
});

it('shows dashboard errors and rejects filtering on dashboard', function () {
    $application = bootedHorizonApp(mockHorizonData([
        'dashboard' => fn () => throw new RuntimeException('horizon redis down'),
    ]));

    $output = renderPlain($application);

    expect($output)->toContain('Horizon > workbench > Dashboard')
        ->toContain('Error:')
        ->toContain('horizon redis down')
        ->toContain('Error');

    $application->handleKey(Key::char('/'));
    expect(renderPlain($application))->toContain('Filter is not available on Dashboard.');
});

it('cycles pages with tab, numbers and arrows', function () {
    $application = bootedHorizonApp();

    $application->handleKey(Key::named('tab'));
    expect(renderPlain($application))->toContain('Horizon > workbench > Monitoring');

    $application->handleKey(Key::named('tab'));
    expect(renderPlain($application))->toContain('Horizon > workbench > Metrics > Jobs');

    $application->handleKey(Key::named('shift+tab'));
    expect(renderPlain($application))->toContain('Horizon > workbench > Monitoring');

    $application->handleKey(Key::named('right'));
    expect(renderPlain($application))->toContain('Horizon > workbench > Metrics > Jobs');

    $application->handleKey(Key::named('left'));
    expect(renderPlain($application))->toContain('Horizon > workbench > Metrics > Queues');

    foreach (range(1, 8) as $number) {
        $application->handleKey(Key::char((string) $number));
        expect(renderPlain($application))->toContain(Application::PAGE_TITLES[Application::PAGES[$number - 1]]);
    }
});

it('toggles metrics type with left and right arrows', function () {
    $application = bootedHorizonApp();
    $application->handleKey(Key::char('3'));

    expect(renderPlain($application))
        ->toContain('Horizon > workbench > Metrics > Jobs')
        ->toContain('Jobs')
        ->toContain('Queues')
        ->toContain('←/→ Switch')
        ->toContain('<←/→> Jobs/Queues')
        ->toContain('JOB')
        ->toContain('ProcessOrder');

    $application->handleKey(Key::named('right'));

    expect(renderPlain($application))
        ->toContain('Horizon > workbench > Metrics > Queues')
        ->toContain('Jobs')
        ->toContain('Queues')
        ->toContain('←/→ Switch')
        ->toContain('QUEUE')
        ->toContain('default');

    $application->handleKey(Key::named('left'));

    expect(renderPlain($application))->toContain('Horizon > workbench > Metrics > Jobs');
});

it('renders and paginates monitored tags', function () {
    $application = bootedHorizonApp();
    $application->handleKey(Key::char('2'));

    expect(renderPlain($application))
        ->toContain('Horizon > workbench > Monitoring')
        ->toContain('TAG')
        ->toContain('JOBS')
        ->toContain('billing')
        ->toContain('orders')
        ->toContain('2 items');

    $application->handleKey(Key::char('/'));
    typeInto($application, 'ord');

    $output = renderPlain($application);
    expect($output)->toContain('Filter: ord')
        ->and($output)->toContain('orders')
        ->and($output)->not->toContain('billing');

    $application->handleKey(Key::named('enter'));
    $committed = renderPlain($application);

    expect($committed)->toContain('filter: ord')
        ->and($committed)->toContain('1 item');

    $application->handleKey(Key::named('esc'));
    expect(renderPlain($application))->toContain('billing');
});

it('monitors a tag from the monitoring page', function () {
    $monitored = [];
    $actions = mockHorizonActions([
        'monitorTag' => function (string $tag) use (&$monitored): void {
            $monitored[] = $tag;
        },
    ]);
    $application = bootedHorizonApp(null, $actions);
    $application->handleKey(Key::char('2'));

    $application->handleKey(Key::char('a'));
    expect(renderPlain($application))->toContain('Monitor Tag:');

    typeInto($application, 'reports');
    $application->handleKey(Key::named('enter'));

    expect($monitored)->toBe(['reports']);
    expect(renderPlain($application))->toContain('Monitoring tag reports.');
});

it('validates an empty monitor tag prompt', function () {
    $application = bootedHorizonApp();
    $application->handleKey(Key::char('2'));
    $application->handleKey(Key::char('a'));
    $application->handleKey(Key::named('enter'));

    expect(renderPlain($application))->toContain('Tag is required.');
});

it('stops monitoring a selected tag with confirmation', function () {
    $stopped = [];
    $actions = mockHorizonActions([
        'stopMonitoringTag' => function (string $tag) use (&$stopped): void {
            $stopped[] = $tag;
        },
    ]);
    $application = bootedHorizonApp(null, $actions);
    $application->handleKey(Key::char('2'));

    $application->handleKey(Key::char('x'));
    expect(renderPlain($application))->toContain('Confirm: Stop monitoring tag orders? [y/N]');

    $application->handleKey(Key::char('n'));
    expect($stopped)->toBe([]);

    $application->handleKey(Key::char('j'));
    $application->handleKey(Key::char('x'));
    expect(renderPlain($application))->toContain('Confirm: Stop monitoring tag billing? [y/N]');

    $application->handleKey(Key::char('y'));
    expect($stopped)->toBe(['billing']);
    expect(renderPlain($application))->toContain('Stopped monitoring tag billing.');
});

it('opens monitoring tag detail with recent and failed tabs', function () {
    $application = bootedHorizonApp();
    $application->handleKey(Key::char('2'));
    $application->handleKey(Key::named('enter'));

    $output = renderPlain($application, 140, 60);
    expect($output)
        ->toContain('Horizon > workbench > Monitoring > orders')
        ->toContain('Recent Jobs (2)')
        ->toContain('Failed Jobs (1)')
        ->toContain('Recent Jobs for "orders" · Page 1/1 · 2 jobs')
        ->toContain('JOB')
        ->toContain('QUEUE')
        ->toContain('TAGS')
        ->toContain('COMPLETED')
        ->toContain('RUNTIME')
        ->toContain('ProcessOrder')
        ->toContain('10.00s');

    $application->handleKey(Key::named('right'));
    $failed = renderPlain($application, 140, 60);

    expect($failed)
        ->toContain('Recent Failed Jobs for "orders" · Page 1/1 · 1 failed jobs')
        ->toContain('ChargeCard')
        ->toContain('FAILED')
        ->not->toContain('ProcessOrder');

    $application->handleKey(Key::named('enter'));
    expect(renderPlain($application, 140, 60))
        ->toContain('Horizon > workbench > Monitoring > orders > Failed Job Preview > ChargeCard');

    $application->handleKey(Key::named('esc'));
    expect(renderPlain($application, 140, 60))->toContain('Recent Failed Jobs for "orders"');

    $application->handleKey(Key::named('left'));
    expect(renderPlain($application, 140, 60))->toContain('Recent Jobs for "orders"');

    $application->handleKey(Key::named('enter'));
    expect(renderPlain($application, 140, 60))->toContain('Job Preview > ProcessOrder');

    $application->handleKey(Key::named('esc'));
    $application->handleKey(Key::named('esc'));
    expect(renderPlain($application))->toContain('Horizon > workbench > Monitoring');
});

it('paginates jobs inside monitoring tag detail', function () {
    $calls = [];
    $data = mockHorizonData([
        'tagDetail' => function (string $tag, string $type = 'recent', int $startingAt = 0, int $limit = 50) use (&$calls): array {
            $calls[] = [$tag, $type, $startingAt, $limit];
            $detail = horizonTestTagDetail($tag, $type, $startingAt, $limit);
            $detail['total'] = 120;
            $detail['recent_count'] = 120;
            $detail['failed_count'] = 120;

            return $detail;
        },
    ]);
    $application = bootedHorizonApp($data);
    $application->handleKey(Key::char('2'));
    $application->handleKey(Key::named('enter'));

    expect($calls)->toBe([['orders', 'recent', 0, 50]]);

    $application->handleKey(Key::char(']'));
    expect($calls[1])->toBe(['orders', 'recent', 50, 50])
        ->and(renderPlain($application, 140, 60))->toContain('Page 2/3');

    $application->handleKey(Key::char(']'));
    expect($calls[2])->toBe(['orders', 'recent', 100, 50])
        ->and(renderPlain($application, 140, 60))->toContain('Page 3/3');

    $application->handleKey(Key::char(']'));
    expect($calls)->toHaveCount(3);

    $application->handleKey(Key::char('['));
    expect($calls[3])->toBe(['orders', 'recent', 50, 50]);

    $application->handleKey(Key::named('right'));
    expect($calls[4])->toBe(['orders', 'failed', 0, 50]);
});

it('handles empty and failing monitoring tag details', function () {
    $empty = mockHorizonData([
        'tagDetail' => fn (string $tag, string $type = 'recent', int $startingAt = 0, int $limit = 50) => [
            'tag' => $tag,
            'type' => $type,
            'recent_count' => 0,
            'failed_count' => 0,
            'total' => 0,
            'starting_at' => $startingAt,
            'limit' => $limit,
            'jobs' => [],
        ],
    ]);
    $application = bootedHorizonApp($empty);
    $application->handleKey(Key::char('2'));
    $application->handleKey(Key::named('enter'));

    expect(renderPlain($application))->toContain("There aren't any jobs for this tag.");

    $application->handleKey(Key::named('right'));
    expect(renderPlain($application))->toContain("There aren't any failed jobs for this tag.");

    $failing = bootedHorizonApp(mockHorizonData([
        'tagDetail' => fn () => throw new RuntimeException('tag redis down'),
    ]));
    $failing->handleKey(Key::char('2'));
    $failing->handleKey(Key::named('enter'));

    expect(renderPlain($failing))
        ->toContain('Monitoring > orders')
        ->toContain('tag redis down')
        ->toContain("There aren't any jobs for this tag.");
});

it('stops monitoring from tag detail and closes it', function () {
    $stopped = [];
    $actions = mockHorizonActions([
        'stopMonitoringTag' => function (string $tag) use (&$stopped): void {
            $stopped[] = $tag;
        },
    ]);
    $application = bootedHorizonApp(null, $actions);
    $application->handleKey(Key::char('2'));
    $application->handleKey(Key::named('enter'));

    expect(renderPlain($application))->toContain('Monitoring > orders');

    $application->handleKey(Key::char('x'));
    expect(renderPlain($application))->toContain('Stop monitoring tag orders?');

    $application->handleKey(Key::char('y'));

    expect($stopped)->toBe(['orders']);
    expect(renderPlain($application))
        ->toContain('Horizon > workbench > Monitoring')
        ->toContain('Stopped monitoring tag orders.');
});

it('renders metrics lists and opens metric preview charts', function () {
    $application = bootedHorizonApp();
    $application->handleKey(Key::char('3'));
    $application->handleKey(Key::named('enter'));

    $output = renderPlain($application, 140, 80);
    expect($output)
        ->toContain('Horizon > workbench > Metrics > Jobs > App\\Jobs\\ProcessOrder')
        ->toContain('THROUGHPUT - App\\Jobs\\ProcessOrder')
        ->toContain('RUNTIME - App\\Jobs\\ProcessOrder')
        ->toContain('100')
        ->toContain('150')
        ->toContain('0.20s')
        ->toContain('0.30s')
        ->toContain('#');

    $application->handleKey(Key::named('esc'));
    $application->handleKey(Key::named('right'));
    $application->handleKey(Key::named('enter'));

    $queueOutput = renderPlain($application, 140, 80);
    expect($queueOutput)
        ->toContain('Metrics > Queues > default')
        ->toContain('THROUGHPUT - default')
        ->toContain('RUNTIME - default');
});

it('groups metric snapshots and shows not enough data', function () {
    $grouped = bootedHorizonApp(mockHorizonData([
        'metricSnapshots' => fn () => [
            ['time' => 1_699_999_860.0, 'throughput' => 100, 'runtime' => 0.2, 'wait' => null],
            ['time' => 1_699_999_880.0, 'throughput' => 150, 'runtime' => 0.3, 'wait' => null],
        ],
    ]));
    $grouped->handleKey(Key::char('3'));
    $grouped->handleKey(Key::named('enter'));

    $output = renderPlain($grouped, 140, 80);
    expect($output)
        ->toContain(date('M-j g:iA', 1_699_999_860))
        ->toContain('250')
        ->toContain('0.50s');

    $empty = bootedHorizonApp(mockHorizonData([
        'metricSnapshots' => fn () => [],
    ]));
    $empty->handleKey(Key::char('3'));
    $empty->handleKey(Key::named('enter'));

    expect(renderPlain($empty, 140, 80))->toContain('Not Enough Data');
});

it('shows empty messages for monitoring and metrics', function () {
    $data = mockHorizonData([
        'tags' => fn () => [],
        'metrics' => fn (string $kind) => ['kind' => $kind, 'rows' => []],
    ]);
    $application = bootedHorizonApp($data);

    $application->handleKey(Key::char('2'));
    expect(renderPlain($application))->toContain("You're not monitoring any tags.");

    $application->handleKey(Key::char('3'));
    expect(renderPlain($application))
        ->toContain('Jobs')
        ->toContain('Queues')
        ->toContain('←/→ Switch')
        ->toContain("There aren't any jobs.");

    $application->handleKey(Key::named('right'));
    expect(renderPlain($application))
        ->toContain('Jobs')
        ->toContain('Queues')
        ->toContain('←/→ Switch')
        ->toContain("There aren't any queues.");
});

it('renders batches with statuses and supports server-side search', function () {
    $calls = [];
    $batches = [
        ['id' => 'b-cancel', 'name' => 'Cancelled batch', 'total_jobs' => 1, 'pending_jobs' => 0, 'failed_jobs' => 0, 'progress' => 0, 'created_at' => 1_700_000_000.0, 'cancelled_at' => 1_700_000_100.0, 'finished_at' => null, 'options' => []],
        ['id' => 'b-finish', 'name' => 'Finished batch', 'total_jobs' => 2, 'pending_jobs' => 0, 'failed_jobs' => 0, 'progress' => 100, 'created_at' => 1_700_000_000.0, 'cancelled_at' => null, 'finished_at' => 1_700_000_100.0, 'options' => []],
        ['id' => 'b-pending', 'name' => 'Pending batch', 'total_jobs' => 3, 'pending_jobs' => 2, 'failed_jobs' => 0, 'progress' => 33, 'created_at' => 1_700_000_000.0, 'cancelled_at' => null, 'finished_at' => null, 'options' => []],
        ['id' => 'b-noname', 'name' => '', 'total_jobs' => 1, 'pending_jobs' => 0, 'failed_jobs' => 0, 'progress' => 100, 'created_at' => 1_700_000_000.0, 'cancelled_at' => null, 'finished_at' => 1_700_000_100.0, 'options' => []],
        ['id' => 'b-fail', 'name' => 'Failing batch', 'total_jobs' => 2, 'pending_jobs' => 1, 'failed_jobs' => 1, 'progress' => 50, 'created_at' => 1_700_000_000.0, 'cancelled_at' => null, 'finished_at' => null, 'options' => []],
    ];
    $data = mockHorizonData([
        'batches' => function (?string $query = null, ?string $beforeId = null) use (&$calls, $batches): array {
            $calls[] = [$query, $beforeId];

            return ['batches' => $batches, 'error' => null];
        },
    ]);
    $application = bootedHorizonApp($data);
    $application->handleKey(Key::char('4'));

    $output = renderPlain($application, 140, 60);
    expect($output)
        ->toContain('Horizon > workbench > Batches')
        ->toContain('BATCH')
        ->toContain('STATUS')
        ->toContain('SIZE')
        ->toContain('COMPLETION')
        ->toContain('CREATED')
        ->toContain('Cancelled batch')
        ->toContain('Cancelled')
        ->toContain('Finished batch')
        ->toContain('Finished')
        ->toContain('Pending batch')
        ->toContain('Pending')
        ->toContain('b-noname')
        ->toContain('Failing batch')
        ->toContain('Failures')
        ->toContain('5 batches · Page 1');

    expect($calls)->toBe([[null, null]]);

    $application->handleKey(Key::char('/'));
    typeInto($application, 'Import');
    expect($calls)->toHaveCount(1);

    $application->handleKey(Key::named('enter'));
    expect($calls[1])->toBe(['Import', null]);
    expect(renderPlain($application))->toContain('filter: Import');

    $application->handleKey(Key::named('esc'));
    expect($calls[2])->toBe([null, null]);
});

it('paginates batches with before_id cursors', function () {
    $calls = [];
    $rows = array_map(fn (int $index): array => [
        'id' => 'batch-'.$index,
        'name' => 'Batch '.$index,
        'total_jobs' => 1,
        'pending_jobs' => 0,
        'failed_jobs' => 0,
        'progress' => 100,
        'created_at' => 1_700_000_000.0,
        'cancelled_at' => null,
        'finished_at' => 1_700_000_100.0,
        'options' => [],
    ], range(49, 0));

    $data = mockHorizonData([
        'batches' => function (?string $query = null, ?string $beforeId = null) use (&$calls, $rows): array {
            $calls[] = [$query, $beforeId];

            return ['batches' => $rows, 'error' => null];
        },
    ]);
    $application = bootedHorizonApp($data);
    $application->handleKey(Key::char('4'));

    $application->handleKey(Key::char(']'));
    expect($calls[1])->toBe([null, 'batch-0'])
        ->and(renderPlain($application))->toContain('Page 2');

    $application->handleKey(Key::char('['));
    expect($calls[2])->toBe([null, null])
        ->and(renderPlain($application))->toContain('Page 1');

    $application->handleKey(Key::char('['));
    expect($calls)->toHaveCount(3);
});

it('shows batch repository errors and empty batches', function () {
    $application = bootedHorizonApp(mockHorizonData([
        'batches' => fn () => ['batches' => [], 'error' => 'Batches table is not available: no such table'],
    ]));
    $application->handleKey(Key::char('4'));

    expect(renderPlain($application))
        ->toContain('Batches table is not available: no such table')
        ->toContain('Error');

    $empty = bootedHorizonApp(mockHorizonData([
        'batches' => fn () => ['batches' => [], 'error' => null],
    ]));
    $empty->handleKey(Key::char('4'));

    expect(renderPlain($empty))->toContain("There aren't any batches.");
});

it('renders batch detail and retries failed batch jobs', function () {
    $retried = [];
    $actions = mockHorizonActions([
        'retryBatch' => function (string $id) use (&$retried): int {
            $retried[] = $id;

            return 1;
        },
    ]);
    $application = bootedHorizonApp(null, $actions);
    $application->handleKey(Key::char('4'));
    $application->handleKey(Key::named('enter'));

    $output = renderPlain($application, 140, 80);
    expect($output)
        ->toContain('Horizon > workbench > Batches > Import orders')
        ->toContain('batch-1234567890')
        ->toContain('Failures')
        ->toContain('Name')
        ->toContain('Import orders')
        ->toContain('Queue')
        ->toContain('imports')
        ->toContain('Connection')
        ->toContain('redis')
        ->toContain('Created')
        ->toContain('Total Jobs')
        ->toContain('10')
        ->toContain('Pending Jobs')
        ->toContain('Failed Jobs')
        ->toContain('Processed Jobs (Including Failed)')
        ->toContain('7 (70%)')
        ->toContain('FAILED JOBS (1)')
        ->toContain('ChargeCard');

    $application->handleKey(Key::char('R'));
    expect(renderPlain($application, 140, 80))->toContain('Retry 1 failed job in batch #batch-12?');

    $application->handleKey(Key::char('n'));
    expect($retried)->toBe([]);

    $application->handleKey(Key::char('R'));
    $application->handleKey(Key::char('y'));

    expect($retried)->toBe(['batch-1234567890']);
    expect(renderPlain($application, 140, 80))
        ->toContain('Retried 1 failed job in batch #batch-12.')
        ->toContain('Batches > Import orders');
});

it('reports when a batch has no failed jobs to retry', function () {
    $data = mockHorizonData([
        'batchDetail' => fn (string $id): array => [
            'batch' => horizonTestBatches()['batches'][0],
            'failed_jobs' => [],
        ],
    ]);
    $application = bootedHorizonApp($data);
    $application->handleKey(Key::char('4'));
    $application->handleKey(Key::named('enter'));

    $output = renderPlain($application, 140, 80);
    expect($output)->not->toContain('FAILED JOBS (');

    $application->handleKey(Key::char('R'));
    expect(renderPlain($application, 140, 80))->toContain('Batch has no failed jobs to retry.');
});

it('flashes info when batch retry finds no jobs', function () {
    $actions = mockHorizonActions(['retryBatch' => fn (): int => 0]);
    $application = bootedHorizonApp(null, $actions);
    $application->handleKey(Key::char('4'));
    $application->handleKey(Key::named('enter'));
    $application->handleKey(Key::char('R'));
    $application->handleKey(Key::char('y'));

    expect(renderPlain($application, 140, 80))->toContain('No failed jobs to retry in batch #batch-12.');
});

it('opens a failed job from batch detail and returns back', function () {
    $application = bootedHorizonApp();
    $application->handleKey(Key::char('4'));
    $application->handleKey(Key::named('enter'));
    $application->handleKey(Key::named('enter'));

    expect(renderPlain($application, 140, 80))
        ->toContain('Horizon > workbench > Batches > Import orders > Failed Job Preview > ChargeCard');

    $application->handleKey(Key::named('esc'));
    expect(renderPlain($application, 140, 80))->toContain('Horizon > workbench > Batches > Import orders');

    $application->handleKey(Key::named('esc'));
    expect(renderPlain($application))->toContain('Horizon > workbench > Batches');
});

it('reports batch detail loading errors', function () {
    $application = bootedHorizonApp(mockHorizonData([
        'batchDetail' => fn () => throw new RuntimeException('Batch not found: batch-1234567890'),
    ]));
    $application->handleKey(Key::char('4'));
    $application->handleKey(Key::named('enter'));

    expect(renderPlain($application))
        ->toContain('Horizon > workbench > Batches')
        ->toContain('Batch not found: batch-1234567890');
});

it('renders pending jobs with delayed badges and pagination', function () {
    $calls = [];
    $data = mockHorizonData([
        'jobs' => function (string $type, int $startingAt = -1) use (&$calls): array {
            $calls[] = [$type, $startingAt];
            $list = horizonTestJobsByType()[$type] ?? ['type' => $type, 'total' => 0, 'jobs' => []];
            $list['total'] = 120;

            return $list;
        },
    ]);
    $application = bootedHorizonApp($data);
    $application->handleKey(Key::char('5'));

    $output = renderPlain($application, 140, 60);
    expect($output)
        ->toContain('Horizon > workbench > Pending Jobs')
        ->toContain('SendMail [Delayed]')
        ->toContain('mail')
        ->toContain('mail, priority')
        ->toContain('1 of 120 pending jobs · Page 1/3');

    expect($calls)->toBe([['pending', -1]]);

    $application->handleKey(Key::char(']'));
    expect($calls[1])->toBe(['pending', 49])
        ->and(renderPlain($application, 140, 60))->toContain('Page 2/3');

    $application->handleKey(Key::char(']'));
    expect($calls[2])->toBe(['pending', 99])
        ->and(renderPlain($application, 140, 60))->toContain('Page 3/3');

    $application->handleKey(Key::char(']'));
    expect($calls)->toHaveCount(3);

    $application->handleKey(Key::char('['));
    expect($calls[3])->toBe(['pending', 49]);

    $application->handleKey(Key::char('['));
    expect($calls[4])->toBe(['pending', -1]);

    $application->handleKey(Key::char('['));
    expect($calls)->toHaveCount(5);
});

it('renders completed and silenced job columns', function () {
    $application = bootedHorizonApp();

    $application->handleKey(Key::char('6'));
    $completed = renderPlain($application, 140, 60);
    expect($completed)
        ->toContain('Horizon > workbench > Completed Jobs')
        ->toContain('ProcessOrder')
        ->toContain('orders, billing, import +1 more')
        ->toContain('10.00s')
        ->toContain('1 of 1 completed jobs · Page 1/1');

    $application->handleKey(Key::char('7'));
    $silenced = renderPlain($application, 140, 60);
    expect($silenced)
        ->toContain('Horizon > workbench > Silenced Jobs')
        ->toContain('LegacySync')
        ->toContain('sync')
        ->toContain('legacy')
        ->toContain('1 of 1 silenced jobs · Page 1/1');
});

it('shows empty job lists and errors', function () {
    $application = bootedHorizonApp(mockHorizonData([
        'jobs' => fn (string $type) => ['type' => $type, 'total' => 0, 'jobs' => []],
    ]));

    foreach (['5' => "There aren't any pending jobs.", '6' => "There aren't any completed jobs.", '7' => "There aren't any silenced jobs."] as $key => $message) {
        $application->handleKey(Key::char((string) $key));
        expect(renderPlain($application))->toContain($message);
    }

    $failing = bootedHorizonApp(mockHorizonData([
        'jobs' => fn () => throw new RuntimeException('jobs redis down'),
    ]));
    $failing->handleKey(Key::char('5'));

    expect(renderPlain($failing))
        ->toContain('Pending Jobs')
        ->toContain('jobs redis down');
});

it('filters local job lists live while typing', function () {
    $application = bootedHorizonApp();
    $application->handleKey(Key::char('5'));
    $application->handleKey(Key::char('/'));

    typeInto($application, 'send');
    expect(renderPlain($application))
        ->toContain('Filter: send')
        ->toContain('SendMail');

    typeInto($application, 'zzz');
    expect(renderPlain($application))->toContain('No resources match filter "sendzzz".');

    $application->handleKey(Key::named('esc'));
    expect(renderPlain($application))
        ->toContain('SendMail')
        ->not->toContain('No resources match filter');
});

it('opens pending, completed and silenced job previews', function () {
    $application = bootedHorizonApp();

    $application->handleKey(Key::char('5'));
    $application->handleKey(Key::named('enter'));

    $pending = renderPlain($application, 140, 80);
    expect($pending)
        ->toContain('Job Preview > SendMail')
        ->toContain('Delayed Until')
        ->toContain('2023-11-15 03:00:00')
        ->toContain('DATA')
        ->toContain('TAGS')
        ->toContain('priority');

    $application->handleKey(Key::named('esc'));
    $application->handleKey(Key::char('6'));
    $application->handleKey(Key::named('enter'));

    $completed = renderPlain($application, 140, 80);
    expect($completed)
        ->toContain('Job Preview > ProcessOrder')
        ->toContain('batch-1234567890')
        ->toContain('orderId')
        ->not->toContain('Delayed Until');

    $application->handleKey(Key::named('esc'));
    $application->handleKey(Key::char('7'));
    $application->handleKey(Key::named('enter'));

    expect(renderPlain($application, 140, 80))->toContain('Job Preview > LegacySync');
});

it('falls back to the list row when refreshing a job preview fails', function () {
    $application = bootedHorizonApp(mockHorizonData([
        'job' => fn () => throw new RuntimeException('job redis down'),
    ]));
    $application->handleKey(Key::char('6'));
    $application->handleKey(Key::named('enter'));

    $output = renderPlain($application, 140, 80);
    expect($output)
        ->toContain('Job Preview > ProcessOrder')
        ->toContain('job redis down');
});

it('renders failed jobs with retry state, retry-of and tags', function () {
    $application = bootedHorizonApp();
    $application->handleKey(Key::char('8'));

    $output = renderPlain($application, 160, 80);
    expect($output)
        ->toContain('Horizon > workbench > Failed Jobs')
        ->toContain('JOB')
        ->toContain('ATTEMPTS')
        ->toContain('RETRY OF')
        ->toContain('FAILED')
        ->toContain('RETRY')
        ->toContain('ChargeCard [Retried]')
        ->toContain('billing, orders')
        ->toContain('5.00s')
        ->toContain('SendMail')
        ->toContain('fail0001')
        ->toContain('2.00s')
        ->toContain('2 of 2 failed jobs · Page 1/1');

    $done = bootedHorizonApp(mockHorizonData([
        'failedJobs' => function (): array {
            $failed = horizonTestJobsByType()['failed'];
            $failed['jobs'][0]['retried_by'][] = ['id' => 'retry0002', 'status' => 'completed', 'retried_at' => 1_700_000_020.0];
            $failed['jobs'] = [$failed['jobs'][0]];
            $failed['total'] = 1;

            return $failed;
        },
    ]));
    $done->handleKey(Key::char('8'));

    expect(renderPlain($done, 160, 80))->toContain('Done');
});

it('searches failed jobs by tag on the server', function () {
    $calls = [];
    $data = mockHorizonData([
        'failedJobs' => function (string $tag = '', int $startingAt = -1) use (&$calls): array {
            $calls[] = [$tag, $startingAt];
            $failed = horizonTestJobsByType()['failed'];
            $failed['type'] = 'failed';
            $failed['tag'] = $tag;

            return $failed;
        },
    ]);
    $application = bootedHorizonApp($data);
    $application->handleKey(Key::char('8'));

    expect($calls)->toBe([['', -1]]);

    $application->handleKey(Key::char('/'));
    typeInto($application, 'orders');
    expect($calls)->toHaveCount(1);

    $application->handleKey(Key::named('enter'));
    expect($calls[1])->toBe(['orders', -1])
        ->and(renderPlain($application))->toContain('tag: orders');

    $application->handleKey(Key::named('esc'));
    expect($calls[2])->toBe(['', -1]);
});

it('retries and forgets failed jobs from the list with confirmation', function () {
    $retried = [];
    $forgotten = [];
    $actions = mockHorizonActions([
        'retryFailedJob' => function (string $id) use (&$retried): void {
            $retried[] = $id;
        },
        'forgetFailedJob' => function (string $id) use (&$forgotten): void {
            $forgotten[] = $id;
        },
    ]);
    $application = bootedHorizonApp(null, $actions);
    $application->handleKey(Key::char('8'));

    $application->handleKey(Key::char('R'));
    expect(renderPlain($application))->toContain('Confirm: Retry failed job #fail0001? [y/N]');

    $application->handleKey(Key::char('n'));
    expect($retried)->toBe([]);

    $application->handleKey(Key::char('R'));
    $application->handleKey(Key::char('y'));
    expect($retried)->toBe(['fail0001']);
    expect(renderPlain($application))->toContain('Retried failed job #fail0001.');

    $application->handleKey(Key::char('d'));
    expect(renderPlain($application))->toContain('Confirm: Forget failed job #fail0001? [y/N]');

    $application->handleKey(Key::char('y'));
    expect($forgotten)->toBe(['fail0001']);
    expect(renderPlain($application))->toContain('Forgot failed job #fail0001.');
});

it('warns when retrying with no failed job selected', function () {
    $application = bootedHorizonApp(mockHorizonData([
        'failedJobs' => fn () => ['type' => 'failed', 'total' => 0, 'jobs' => []],
    ]));
    $application->handleKey(Key::char('8'));
    $application->handleKey(Key::char('R'));

    expect(renderPlain($application))->toContain('No failed job selected.');
});

it('renders failed job preview details, exception, context, data and retries', function () {
    $application = bootedHorizonApp();
    $application->handleKey(Key::char('8'));
    $application->handleKey(Key::named('enter'));

    $output = renderPlain($application, 160, 100);
    expect($output)
        ->toContain('Failed Job Preview > ChargeCard')
        ->toContain('fail0001')
        ->toContain('App\\Jobs\\ChargeCard')
        ->toContain('Attempts')
        ->toContain('Retries')
        ->toContain('billing, orders')
        ->toContain('EXCEPTION')
        ->toContain('RuntimeException: Card declined')
        ->toContain('EXCEPTION CONTEXT')
        ->toContain('order_id')
        ->toContain('DATA')
        ->toContain('orderId')
        ->toContain('RECENT RETRIES (1)')
        ->toContain('Pending')
        ->toContain('retry0001')
        ->toContain(Format::date(1_700_000_010.0))
        ->not->toContain('Retry of ID');
});

it('retries and forgets a failed job from its preview', function () {
    $retried = [];
    $forgotten = [];
    $actions = mockHorizonActions([
        'retryFailedJob' => function (string $id) use (&$retried): void {
            $retried[] = $id;
        },
        'forgetFailedJob' => function (string $id) use (&$forgotten): void {
            $forgotten[] = $id;
        },
    ]);
    $application = bootedHorizonApp(null, $actions);
    $application->handleKey(Key::char('8'));
    $application->handleKey(Key::named('enter'));

    $application->handleKey(Key::char('R'));
    expect(renderPlain($application, 160, 100))->toContain('Retry failed job #fail0001?');

    $application->handleKey(Key::char('y'));
    expect($retried)->toBe(['fail0001'])
        ->and(renderPlain($application, 160, 100))->toContain('Failed Job Preview > ChargeCard');

    $application->handleKey(Key::char('d'));
    expect(renderPlain($application, 160, 100))->toContain('Forget failed job #fail0001?');

    $application->handleKey(Key::char('y'));
    expect($forgotten)->toBe(['fail0001'])
        ->and(renderPlain($application, 160, 100))->toContain('Horizon > workbench > Failed Jobs');
});

it('follows retry-of and batch links from failed job previews', function () {
    $row = horizonTestFailedJob([
        'id' => 'fail0002',
        'name' => 'App\\Jobs\\ChargeCard',
        'retry_of' => 'fail0001',
        'batch_id' => 'batch-1234567890',
        'data' => ['orderId' => 42, 'batchId' => 'batch-1234567890'],
    ]);
    $original = horizonTestFailedJob(['id' => 'fail0001', 'name' => 'App\\Jobs\\SendMail']);
    $data = mockHorizonData([
        'failedJobs' => fn () => ['type' => 'failed', 'tag' => '', 'total' => 1, 'jobs' => [$row]],
        'job' => function (string $id) use ($row, $original): ?array {
            return match ($id) {
                'fail0002' => $row,
                'fail0001' => $original,
                default => null,
            };
        },
    ]);
    $application = bootedHorizonApp($data);
    $application->handleKey(Key::char('8'));
    $application->handleKey(Key::named('enter'));

    $detail = renderPlain($application, 160, 100);
    expect($detail)
        ->toContain('Failed Job Preview > ChargeCard')
        ->toContain('Retry of ID')
        ->toContain('fail0001')
        ->toContain('Batch')
        ->toContain('batch-1234567890');

    $application->handleKey(Key::char('o'));
    expect(renderPlain($application, 160, 100))
        ->toContain('Failed Job Preview > SendMail')
        ->toContain('fail0001');

    $application->handleKey(Key::named('esc'));
    $application->handleKey(Key::char('b'));
    expect(renderPlain($application, 160, 100))
        ->toContain('Batches > Import orders')
        ->toContain('batch-1234567890');

    $application->handleKey(Key::named('esc'));
    expect(renderPlain($application, 160, 100))->toContain('Failed Job Preview > ChargeCard');

    $application->handleKey(Key::named('esc'));
    expect(renderPlain($application))->toContain('Horizon > workbench > Failed Jobs');
});

it('warns when a failed job has no batch or original failed job', function () {
    $application = bootedHorizonApp();
    $application->handleKey(Key::char('8'));
    $application->handleKey(Key::named('enter'));

    $application->handleKey(Key::char('b'));
    expect(renderPlain($application, 160, 100))->toContain('This job does not belong to a batch.');

    $application->handleKey(Key::char('o'));
    expect(renderPlain($application, 160, 100))->toContain('This job has no original failed job.');
});

it('flashes and handles failed job preview loading failures', function () {
    $application = bootedHorizonApp(mockHorizonData([
        'failedJobs' => fn () => throw new RuntimeException('failed redis down'),
    ]));
    $application->handleKey(Key::char('8'));

    expect(renderPlain($application))
        ->toContain('Horizon > workbench > Failed Jobs')
        ->toContain('failed redis down');
});

it('shows empty failed jobs with tag context', function () {
    $application = bootedHorizonApp(mockHorizonData([
        'failedJobs' => fn () => ['type' => 'failed', 'tag' => '', 'total' => 0, 'jobs' => []],
    ]));
    $application->handleKey(Key::char('8'));

    expect(renderPlain($application))->toContain("There aren't any failed jobs.");
});

it('runs navigation and action commands', function () {
    $application = bootedHorizonApp();

    typeCommand($application, 'metrics queues');
    expect(renderPlain($application))->toContain('Horizon > workbench > Metrics > Queues');

    typeCommand($application, 'jobs completed');
    expect(renderPlain($application))->toContain('Horizon > workbench > Completed Jobs');

    typeCommand($application, 'tags');
    expect(renderPlain($application))->toContain('Horizon > workbench > Monitoring');

    typeCommand($application, 'batch');
    expect(renderPlain($application))->toContain('Horizon > workbench > Batches');

    typeCommand($application, 'failed-jobs');
    expect(renderPlain($application))->toContain('Horizon > workbench > Failed Jobs');

    typeCommand($application, 'home');
    expect(renderPlain($application))->toContain('Horizon > workbench > Dashboard');

    typeCommand($application, 'refresh');
    expect(renderPlain($application))->toContain('Refreshed.');

    typeCommand($application, 'help');
    expect(renderPlain($application))->toContain('Horizon > workbench > Help');

    $application->handleKey(Key::named('esc'));
    typeCommand($application, 'quit');
    expect($application->shouldQuit())->toBeTrue();
});

it('reports unknown commands and arguments', function () {
    $application = bootedHorizonApp();

    typeCommand($application, 'nope');
    expect(renderPlain($application))->toContain('Unknown command: nope');

    typeCommand($application, 'metrics bad');
    expect(renderPlain($application))->toContain('Unknown metrics type: bad (jobs|queues)');

    typeCommand($application, 'jobs bad');
    expect(renderPlain($application))->toContain('Unknown job type: bad (pending|completed|silenced|failed)');
});

it('shows help and scrolls it', function () {
    $application = bootedHorizonApp();
    $application->handleKey(Key::char('?'));

    $output = renderPlain($application, 120, 80);
    expect($output)
        ->toContain('Horizon > workbench > Help')
        ->toContain('PAGES')
        ->toContain('Dashboard')
        ->toContain('Monitor a tag (Monitoring)')
        ->toContain('COMMANDS')
        ->toContain('Close');

    $application->handleKey(Key::char('G'));
    expect(renderPlain($application, 120, 80))->toContain('Global commands');

    $application->handleKey(Key::char('g'));
    expect(renderPlain($application, 120, 80))->toContain('Overview stats, current workload and masters');

    $application->handleKey(Key::named('esc'));
    expect(renderPlain($application))->toContain('Horizon > workbench > Dashboard');
});

it('quits or closes help from keyboard shortcuts', function () {
    $application = bootedHorizonApp();
    $application->handleKey(Key::char('q'));
    expect($application->shouldQuit())->toBeTrue();

    $help = bootedHorizonApp();
    $help->handleKey(Key::char('?'));
    $help->handleKey(Key::named('ctrl+c'));
    expect($help->shouldQuit())->toBeTrue();

    $input = bootedHorizonApp();
    $input->handleKey(Key::char(':'));
    $input->handleKey(Key::named('ctrl+c'));
    expect($input->shouldQuit())->toBeTrue();

    $detail = bootedHorizonApp();
    $detail->handleKey(Key::char('8'));
    $detail->handleKey(Key::named('enter'));
    $detail->handleKey(Key::char('q'));
    expect($detail->shouldQuit())->toBeTrue();
});

it('refreshes data and expires flash messages', function () {
    $now = 1_700_000_000.0;
    $calls = 0;
    $data = mockHorizonData([
        'dashboard' => function () use (&$calls): array {
            $calls++;

            return horizonTestDashboard();
        },
    ]);
    $application = bootedHorizonApp($data, null, 5, function () use (&$now): float {
        return $now;
    });

    expect($calls)->toBe(1);

    $application->handleKey(Key::char('r'));
    expect($calls)->toBe(2)
        ->and(renderPlain($application))->toContain('Refreshed.');

    $now += 11;
    $output = renderPlain($application);
    expect($output)
        ->not->toContain('Refreshed.')
        ->toContain('Updated '.Format::time(1_700_000_000.0));
});

it('keeps detail snapshots refreshed when data refreshes', function () {
    $jobCalls = 0;
    $data = mockHorizonData([
        'job' => function (string $id) use (&$jobCalls): ?array {
            $jobCalls++;

            return horizonTestJob([
                'id' => $id,
                'name' => 'App\\Jobs\\ProcessOrder',
                'data' => ['orderId' => 42],
            ]);
        },
    ]);
    $application = bootedHorizonApp($data);
    $application->handleKey(Key::char('6'));
    $application->handleKey(Key::named('enter'));
    expect($jobCalls)->toBe(1);

    $application->refresh();
    expect($jobCalls)->toBe(2)
        ->and(renderPlain($application, 140, 80))->toContain('Job Preview > ProcessOrder');
});

it('clamps the refresh interval to at least one second', function () {
    $application = bootedHorizonApp(null, null, 0);

    expect($application->refreshInterval())->toBe(1)
        ->and(renderPlain($application))->toContain('refresh 1s');
});

it('renders compact tabs and hints on narrow widths', function () {
    $application = bootedHorizonApp();
    $lines = array_map('trim', explode("\n", renderPlain($application, 50, 20)));

    expect(implode("\n", $lines))
        ->toContain('Horizon > workbench > Dashboard')
        ->toContain('Dashboard')
        ->toContain('Status');
});
