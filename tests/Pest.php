<?php

declare(strict_types=1);

use CyanRock\LaravelHorizonCli\Data\HorizonActions;
use CyanRock\LaravelHorizonCli\Data\HorizonData;
use CyanRock\LaravelHorizonCli\Tests\TestCase;
use CyanRock\LaravelHorizonCli\Tui\Ansi;
use CyanRock\LaravelHorizonCli\Tui\Application;
use CyanRock\LaravelHorizonCli\Tui\Key;
use Mockery as M;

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
        'failed_period_minutes' => 10080,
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
            'options' => ['connection' => 'redis', 'queue' => 'default', 'balance' => 'auto'],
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
            'options' => ['connection' => 'redis', 'queue' => 'mail', 'balance' => 'simple'],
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
            'options' => ['queue' => 'default', 'balance' => null],
        ],
    ];
}

function horizonTestDashboard(): array
{
    return [
        'stats' => horizonTestOverview(),
        'workload' => horizonTestQueues(),
        'masters' => [
            [
                ...horizonTestOverview()['masters'][0],
                'supervisor_rows' => horizonTestSupervisors(),
            ],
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
        'data' => [],
        'tags' => [],
        'retry_of' => null,
        'batch_id' => null,
        'delayed' => false,
        'delayed_until' => null,
        'exception' => null,
        'context' => null,
        'failed_at' => null,
        'completed_at' => 1_700_000_000.0,
        'reserved_at' => 1_699_999_990.0,
        'pushed_at' => 1_699_999_980.0,
        'delay' => null,
        'retried_by' => [],
        'runtime' => 10.0,
        'attempts' => 1,
        'max_tries' => 3,
        'timeout' => 60,
    ], $overrides);
}

function horizonTestFailedJob(array $overrides = []): array
{
    return horizonTestJob(array_merge([
        'id' => 'fail0001',
        'status' => 'failed',
        'name' => 'App\\Jobs\\ChargeCard',
        'queue' => 'default',
        'exception' => "RuntimeException: Card declined\nStack trace:\n#0 {main}",
        'context' => ['order_id' => 42],
        'data' => ['orderId' => 42],
        'tags' => ['billing', 'orders'],
        'failed_at' => 1_700_000_000.0,
        'completed_at' => null,
        'reserved_at' => 1_699_999_995.0,
        'pushed_at' => 1_699_999_980.0,
        'runtime' => 5.0,
        'attempts' => 3,
        'retried_by' => [
            ['id' => 'retry0001', 'status' => 'pending', 'retried_at' => 1_700_000_010.0],
        ],
        'payload' => ['uuid' => 'uuid-f', 'displayName' => 'App\\Jobs\\ChargeCard', 'attempts' => 3, 'maxTries' => 3],
    ], $overrides));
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
        'tags' => ['mail', 'priority'],
        'delayed' => true,
        'delayed_until' => '2023-11-15 03:00:00',
    ]);

    $recent = horizonTestJob(['id' => 'rec00001']);

    $completed = horizonTestJob([
        'id' => 'comp0001',
        'name' => 'App\\Jobs\\ProcessOrder',
        'queue' => 'default',
        'tags' => ['orders', 'billing', 'import', 'slow'],
        'batch_id' => 'batch-1234567890',
        'data' => ['orderId' => 42, 'batchId' => 'batch-1234567890'],
        'completed_at' => 1_700_000_000.0,
        'runtime' => 10.0,
    ]);

    $silenced = horizonTestJob([
        'id' => 'sil00001',
        'name' => 'App\\Jobs\\LegacySync',
        'status' => 'silenced',
        'queue' => 'sync',
        'completed_at' => null,
        'runtime' => null,
        'tags' => ['legacy'],
    ]);

    $failed = [
        horizonTestFailedJob(),
        horizonTestFailedJob([
            'id' => 'fail0002',
            'name' => 'App\\Jobs\\SendMail',
            'queue' => 'mail',
            'exception' => 'Illuminate\\Exception: SMTP timeout',
            'context' => null,
            'data' => ['retry_of' => 'fail0001'],
            'tags' => [],
            'retry_of' => 'fail0001',
            'failed_at' => 1_699_999_900.0,
            'reserved_at' => 1_699_999_898.0,
            'runtime' => 2.0,
            'attempts' => 1,
            'retried_by' => [],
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
                'options' => ['allowFailures' => true, 'queue' => 'imports', 'connection' => 'redis'],
            ],
        ],
        'error' => null,
    ];
}

function horizonTestBatchDetail(): array
{
    return [
        'batch' => horizonTestBatches()['batches'][0],
        'failed_jobs' => [horizonTestFailedJob()],
    ];
}

function horizonTestMetricsByKind(): array
{
    return [
        'jobs' => [
            'kind' => 'jobs',
            'rows' => [
                ['name' => 'App\\Jobs\\ProcessOrder'],
            ],
        ],
        'queues' => [
            'kind' => 'queues',
            'rows' => [
                ['name' => 'default'],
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
            'runtime' => 0.2,
            'wait' => $kind === 'queues' ? 0.2 : null,
        ],
        [
            'time' => 1_699_999_950.0,
            'throughput' => 150,
            'runtime' => 0.3,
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

function horizonTestTagDetail(string $tag = 'orders', string $type = 'recent', int $startingAt = 0, int $limit = 50): array
{
    $jobs = $type === 'failed'
        ? [horizonTestFailedJob()]
        : [horizonTestJob([
            'id' => 'tagjob01',
            'name' => 'App\\Jobs\\ProcessOrder',
            'queue' => 'default',
            'tags' => [$tag],
            'batch_id' => 'batch-1234567890',
            'data' => ['orderId' => 42, 'batchId' => 'batch-1234567890'],
            'completed_at' => 1_700_000_000.0,
            'runtime' => 10.0,
        ])];

    return [
        'tag' => $tag,
        'type' => $type,
        'recent_count' => 2,
        'failed_count' => 1,
        'total' => $type === 'failed' ? 1 : 2,
        'starting_at' => $startingAt,
        'limit' => $limit,
        'jobs' => $jobs,
    ];
}

/**
 * @param  array<string, callable>  $overrides
 */
function mockHorizonData(array $overrides = []): HorizonData
{
    $data = M::mock(HorizonData::class);
    $data->shouldReceive('dashboard')
        ->andReturnUsing($overrides['dashboard'] ?? fn () => horizonTestDashboard())
        ->byDefault();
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
        ->andReturnUsing($overrides['jobs'] ?? fn (string $type, int $startingAt = -1) => horizonTestJobsByType()[$type] ?? ['type' => $type, 'total' => 0, 'jobs' => []])
        ->byDefault();
    $data->shouldReceive('failedJobs')
        ->andReturnUsing($overrides['failedJobs'] ?? function (string $tag = '', int $startingAt = -1): array {
            $failed = horizonTestJobsByType()['failed'];

            if ($tag !== '') {
                $failed['tag'] = $tag;
                $failed['jobs'] = array_values(array_filter(
                    $failed['jobs'],
                    fn (array $job): bool => in_array($tag, $job['tags'], true),
                ));
                $failed['total'] = count($failed['jobs']);
            }

            return $failed;
        })
        ->byDefault();
    $data->shouldReceive('job')
        ->andReturnUsing($overrides['job'] ?? function (string $id): ?array {
            foreach (horizonTestJobsByType() as $list) {
                foreach ($list['jobs'] as $job) {
                    if ($job['id'] === $id) {
                        return $job;
                    }
                }
            }

            return null;
        })
        ->byDefault();
    $data->shouldReceive('batches')
        ->andReturnUsing($overrides['batches'] ?? fn (?string $query = null, ?string $beforeId = null) => horizonTestBatches())
        ->byDefault();
    $data->shouldReceive('batchDetail')
        ->andReturnUsing($overrides['batchDetail'] ?? fn (string $id) => horizonTestBatchDetail())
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
        ->andReturnUsing($overrides['tagDetail'] ?? fn (string $tag, string $type = 'recent', int $startingAt = 0, int $limit = 50) => horizonTestTagDetail($tag, $type, $startingAt, $limit))
        ->byDefault();

    return $data;
}

/**
 * @param  array<string, callable>  $overrides
 */
function mockHorizonActions(array $overrides = []): HorizonActions
{
    $actions = M::mock(HorizonActions::class);

    foreach (['retryFailedJob', 'forgetFailedJob', 'pauseSupervisor', 'continueSupervisor', 'monitorTag', 'stopMonitoringTag'] as $method) {
        $actions->shouldReceive($method)
            ->andReturnUsing($overrides[$method] ?? fn () => null)
            ->byDefault();
    }

    $actions->shouldReceive('retryBatch')
        ->andReturnUsing($overrides['retryBatch'] ?? fn () => 1)
        ->byDefault();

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
    $application->handleKey(Key::char(':'));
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
