<?php

declare(strict_types=1);

use Mockery as M;
use Shuai\LaravelHorizonCli\Data\HorizonActions;
use Shuai\LaravelHorizonCli\Data\HorizonData;
use Shuai\LaravelHorizonCli\Tests\TestCase;
use Shuai\LaravelHorizonCli\Tui\Ansi;
use Shuai\LaravelHorizonCli\Tui\Application;
use Shuai\LaravelHorizonCli\Tui\Key;

uses(TestCase::class)->in(__DIR__);

function horizonTestOverview(): array
{
    return [
        'status' => 'running',
        'masters_count' => 1,
        'supervisors_count' => 2,
        'failed_jobs' => 2,
        'jobs_per_minute' => 14,
        'paused_masters' => 0,
        'processes' => 4,
        'recent_jobs' => 21,
        'total_failed' => 5,
        'queue_with_max_runtime' => 'redis:default',
        'queue_with_max_throughput' => 'redis:default',
        'masters' => [
            [
                'name' => 'master-1',
                'environment' => 'local',
                'status' => 'running',
                'pid' => '100',
                'supervisors' => 2,
            ],
        ],
        'wait_queue' => 'redis:default',
        'wait_seconds' => 0.25,
        'failed_period_minutes' => 60,
        'recent_period_minutes' => 60,
    ];
}

function horizonTestQueues(): array
{
    return [
        [
            'name' => 'default',
            'processes' => 2,
            'length' => 3,
            'wait' => 0.5,
            'split_queues' => [
                ['name' => 'default:high', 'length' => 1, 'wait' => 0.2],
            ],
        ],
        [
            'name' => 'mail',
            'processes' => 1,
            'length' => 0,
            'wait' => 0.0,
            'split_queues' => [],
        ],
    ];
}

function horizonTestSupervisors(): array
{
    return [
        [
            'name' => 'master-1:supervisor-1',
            'master' => 'master-1',
            'master_name' => 'master-1',
            'environment' => 'local',
            'master_status' => 'running',
            'master_pid' => '100',
            'pid' => '101',
            'status' => 'running',
            'processes' => ['redis:default' => 2],
            'options' => ['queue' => 'default', 'balance' => 'auto'],
        ],
        [
            'name' => 'master-1:supervisor-2',
            'master' => 'master-1',
            'master_name' => 'master-1',
            'environment' => 'local',
            'master_status' => 'running',
            'master_pid' => '100',
            'pid' => '102',
            'status' => 'paused',
            'processes' => ['redis:mail' => 1],
            'options' => ['queue' => 'mail', 'balance' => 'simple'],
        ],
        [
            'name' => 'master-1:supervisor-3',
            'master' => 'master-1',
            'master_name' => 'master-1',
            'environment' => 'local',
            'master_status' => 'running',
            'master_pid' => '100',
            'pid' => null,
            'status' => 'inactive',
            'processes' => [],
            'options' => ['queue' => 'default', 'balance' => 'auto'],
        ],
    ];
}

function horizonTestJob(array $overrides = []): array
{
    return array_merge([
        'id' => 'job-abc12345',
        'connection' => 'redis',
        'queue' => 'default',
        'name' => 'App\\Jobs\\ProcessOrder',
        'status' => 'completed',
        'payload' => [
            'uuid' => 'uuid-1',
            'displayName' => 'App\\Jobs\\ProcessOrder',
            'attempts' => 1,
            'maxTries' => 3,
            'timeout' => 60,
            'pushedAt' => 1_699_999_900.0,
        ],
        'exception' => null,
        'context' => null,
        'failed_at' => null,
        'completed_at' => 1_700_000_000.0,
        'reserved_at' => 1_699_999_990.0,
        'pushed_at' => 1_699_999_980.0,
        'delay' => null,
        'retried_by' => null,
        'runtime' => 10.0,
        'attempts' => 1,
        'max_tries' => 3,
        'timeout' => 60,
    ], $overrides);
}

function horizonTestJobsByType(): array
{
    $pending = horizonTestJob([
        'id' => 'pend0001',
        'status' => 'pending',
        'completed_at' => null,
        'reserved_at' => null,
        'runtime' => null,
        'queue' => 'mail',
        'name' => 'App\\Jobs\\SendMail',
    ]);

    $recent = horizonTestJob(['id' => 'rec00001']);

    $completed = horizonTestJob(['id' => 'comp0001']);

    $silenced = horizonTestJob([
        'id' => 'sil00001',
        'status' => 'silenced',
        'completed_at' => null,
        'runtime' => null,
    ]);

    $failed = [
        horizonTestJob([
            'id' => 'fail0001',
            'status' => 'failed',
            'name' => 'App\\Jobs\\ChargeCard',
            'queue' => 'default',
            'exception' => "RuntimeException: Card declined\nStack trace:\n#0 {main}",
            'failed_at' => 1_700_000_000.0,
            'completed_at' => null,
            'runtime' => 5.0,
            'payload' => ['uuid' => 'uuid-f', 'displayName' => 'App\\Jobs\\ChargeCard', 'attempts' => 3, 'maxTries' => 3],
        ]),
        horizonTestJob([
            'id' => 'fail0002',
            'status' => 'failed',
            'name' => 'App\\Jobs\\SendMail',
            'queue' => 'mail',
            'exception' => 'Illuminate\\Exception: SMTP timeout',
            'failed_at' => 1_699_999_900.0,
            'completed_at' => null,
            'runtime' => 2.0,
        ]),
    ];

    return [
        'pending' => ['type' => 'pending', 'total' => 1, 'jobs' => [$pending]],
        'recent' => ['type' => 'recent', 'total' => 1, 'jobs' => [$recent]],
        'completed' => ['type' => 'completed', 'total' => 1, 'jobs' => [$completed]],
        'silenced' => ['type' => 'silenced', 'total' => 1, 'jobs' => [$silenced]],
        'failed' => ['type' => 'failed', 'total' => 2, 'jobs' => $failed],
    ];
}

function horizonTestBatches(): array
{
    return [
        'batches' => [
            [
                'id' => 'batch-1234567890',
                'name' => 'Import orders',
                'total_jobs' => 10,
                'pending_jobs' => 2,
                'failed_jobs' => 1,
                'failed_job_ids' => ['fail0001'],
                'processed_jobs' => 7,
                'progress' => 70,
                'created_at' => 1_699_999_000.0,
                'cancelled_at' => null,
                'finished_at' => null,
                'options' => ['allowFailures' => true],
            ],
        ],
        'error' => null,
    ];
}

function horizonTestMetricsByKind(): array
{
    return [
        'jobs' => [
            'kind' => 'jobs',
            'rows' => [
                ['name' => 'App\\Jobs\\ProcessOrder', 'throughput' => 120, 'runtime_ms' => 250.0],
            ],
        ],
        'queues' => [
            'kind' => 'queues',
            'rows' => [
                ['name' => 'default', 'throughput' => 80, 'runtime_ms' => 400.0],
            ],
        ],
    ];
}

function horizonTestMetricSnapshots(string $kind): array
{
    return [
        [
            'time' => 1_699_999_900.0,
            'throughput' => 100,
            'runtime_ms' => 200.0,
            'wait' => $kind === 'queues' ? 0.2 : null,
        ],
        [
            'time' => 1_699_999_950.0,
            'throughput' => 150,
            'runtime_ms' => 300.0,
            'wait' => $kind === 'queues' ? 0.1 : null,
        ],
    ];
}

function horizonTestTags(): array
{
    return [
        ['tag' => 'orders', 'count' => 2],
        ['tag' => 'billing', 'count' => 0],
    ];
}

function horizonTestTagDetail(): array
{
    return [
        'recent' => 2,
        'failed' => 1,
        'jobs' => [
            horizonTestJob(['id' => 'tagjob01']),
        ],
    ];
}

/**
 * @param  array<string, callable>  $overrides
 */
function mockHorizonData(array $overrides = []): HorizonData
{
    $data = M::mock(HorizonData::class);
    $data->shouldReceive('overview')
        ->andReturnUsing($overrides['overview'] ?? fn () => horizonTestOverview())
        ->byDefault();
    $data->shouldReceive('queues')
        ->andReturnUsing($overrides['queues'] ?? fn () => horizonTestQueues())
        ->byDefault();
    $data->shouldReceive('supervisors')
        ->andReturnUsing($overrides['supervisors'] ?? fn () => horizonTestSupervisors())
        ->byDefault();
    $data->shouldReceive('jobs')
        ->andReturnUsing($overrides['jobs'] ?? fn (string $type) => horizonTestJobsByType()[$type] ?? ['type' => $type, 'total' => 0, 'jobs' => []])
        ->byDefault();
    $data->shouldReceive('batches')
        ->andReturnUsing($overrides['batches'] ?? fn () => horizonTestBatches())
        ->byDefault();
    $data->shouldReceive('metrics')
        ->andReturnUsing($overrides['metrics'] ?? fn (string $kind) => horizonTestMetricsByKind()[$kind] ?? ['kind' => $kind, 'rows' => []])
        ->byDefault();
    $data->shouldReceive('metricSnapshots')
        ->andReturnUsing($overrides['metricSnapshots'] ?? fn (string $kind, string $name) => horizonTestMetricSnapshots($kind))
        ->byDefault();
    $data->shouldReceive('tags')
        ->andReturnUsing($overrides['tags'] ?? fn () => horizonTestTags())
        ->byDefault();
    $data->shouldReceive('tagDetail')
        ->andReturnUsing($overrides['tagDetail'] ?? fn (string $tag) => horizonTestTagDetail())
        ->byDefault();

    return $data;
}

/**
 * @param  array<string, callable>  $overrides
 */
function mockHorizonActions(array $overrides = []): HorizonActions
{
    $actions = M::mock(HorizonActions::class);

    foreach (['retryFailedJob', 'forgetFailedJob', 'pauseSupervisor', 'continueSupervisor'] as $method) {
        $actions->shouldReceive($method)
            ->andReturnUsing($overrides[$method] ?? fn () => null)
            ->byDefault();
    }

    return $actions;
}

function makeHorizonApplication(
    ?HorizonData $data = null,
    ?HorizonActions $actions = null,
    int $refreshInterval = 5,
    ?callable $clock = null,
): Application {
    return new Application(
        $data ?? mockHorizonData(),
        $actions ?? mockHorizonActions(),
        $refreshInterval,
        $clock ?? fn () => 1_700_000_000.0,
    );
}

function typeInto(Application $application, string $text): void
{
    foreach (mb_str_split($text, 1, 'UTF-8') as $char) {
        $application->handleKey(Key::char($char));
    }
}

function typeCommand(Application $application, string $command): void
{
    typeInto($application, $command);
    $application->handleKey(Key::named('enter'));
}

function renderPlain(Application $application, int $width = 120, int $height = 40): string
{
    return implode("\n", array_map(
        fn (string $line) => Ansi::strip($line),
        $application->render($width, $height),
    ));
}
