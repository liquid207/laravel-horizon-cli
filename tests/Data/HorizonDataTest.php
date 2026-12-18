<?php

declare(strict_types=1);

use Illuminate\Bus\BatchRepository;
use Illuminate\Database\QueryException;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Horizon\Contracts\TagRepository;
use Laravel\Horizon\Contracts\WorkloadRepository;
use Laravel\Horizon\WaitTimeCalculator;
use Mockery as M;
use Shuai\LaravelHorizonCli\Data\HorizonData;

function horizonContractMocks(): array
{
    return [
        'jobs' => M::mock(JobRepository::class),
        'supervisors' => M::mock(SupervisorRepository::class),
        'masters' => M::mock(MasterSupervisorRepository::class),
        'workload' => M::mock(WorkloadRepository::class),
        'metrics' => M::mock(MetricsRepository::class),
        'tags' => M::mock(TagRepository::class),
        'waitTimes' => M::mock(WaitTimeCalculator::class),
    ];
}

function horizonDataFrom(array $mocks): HorizonData
{
    return new HorizonData(
        $mocks['jobs'],
        $mocks['supervisors'],
        $mocks['masters'],
        $mocks['workload'],
        $mocks['metrics'],
        $mocks['tags'],
        $mocks['waitTimes'],
    );
}

it('aggregates overview stats', function () {
    config()->set('horizon.trim.recent_failed', 60);
    config()->set('horizon.trim.recent', 60);

    $mocks = horizonContractMocks();
    $mocks['masters']->shouldReceive('all')->andReturn([
        (object) ['name' => 'master-b', 'environment' => 'local', 'status' => 'paused', 'pid' => 200, 'supervisors' => ['a']],
        (object) ['name' => 'master-a', 'environment' => 'local', 'status' => 'running', 'pid' => 100, 'supervisors' => ['a', 'b']],
    ]);
    $mocks['supervisors']->shouldReceive('all')->andReturn([
        (object) ['name' => 'master-a:supervisor-1', 'master' => 'master-a', 'pid' => 101, 'status' => 'running', 'processes' => ['redis:default' => 2]],
        (object) ['name' => 'master-a:supervisor-2', 'master' => 'master-a', 'pid' => 102, 'status' => 'paused', 'processes' => ['redis:mail' => 1, 'redis:default' => 1]],
    ]);
    $mocks['jobs']->shouldReceive('countRecentlyFailed')->andReturn(3);
    $mocks['jobs']->shouldReceive('countRecent')->andReturn(21);
    $mocks['jobs']->shouldReceive('totalFailed')->andReturn(5);
    $mocks['metrics']->shouldReceive('jobsProcessedPerMinute')->andReturn(14.4);
    $mocks['metrics']->shouldReceive('queueWithMaximumRuntime')->andReturn('redis:default');
    $mocks['metrics']->shouldReceive('queueWithMaximumThroughput')->andReturn('redis:mail');
    $mocks['waitTimes']->shouldReceive('calculate')->andReturn(['redis:default' => 0.25, 'redis:mail' => 1.5]);

    $overview = horizonDataFrom($mocks)->overview();

    expect($overview['status'])->toBe('running')
        ->and($overview['masters_count'])->toBe(2)
        ->and($overview['supervisors_count'])->toBe(2)
        ->and($overview['failed_jobs'])->toBe(3)
        ->and($overview['jobs_per_minute'])->toBe(14)
        ->and($overview['paused_masters'])->toBe(1)
        ->and($overview['processes'])->toBe(4)
        ->and($overview['recent_jobs'])->toBe(21)
        ->and($overview['total_failed'])->toBe(5)
        ->and($overview['queue_with_max_runtime'])->toBe('redis:default')
        ->and($overview['queue_with_max_throughput'])->toBe('redis:mail')
        ->and($overview['wait_queue'])->toBe('redis:default')
        ->and($overview['wait_seconds'])->toBe(0.25)
        ->and($overview['failed_period_minutes'])->toBe(60)
        ->and($overview['recent_period_minutes'])->toBe(60)
        ->and(array_column($overview['masters'], 'name'))->toBe(['master-a', 'master-b'])
        ->and($overview['masters'][0])->toBe([
            'name' => 'master-a',
            'environment' => 'local',
            'status' => 'running',
            'pid' => '100',
            'supervisors' => 2,
        ]);
});

it('reports paused and inactive overview statuses', function () {
    $mocks = horizonContractMocks();
    $mocks['masters']->shouldReceive('all')->andReturn([
        (object) ['name' => 'master-a', 'environment' => 'local', 'status' => 'paused', 'pid' => 100, 'supervisors' => []],
    ]);
    $mocks['supervisors']->shouldReceive('all')->andReturn([]);
    $mocks['jobs']->shouldReceive('countRecentlyFailed')->andReturn(0);
    $mocks['jobs']->shouldReceive('countRecent')->andReturn(0);
    $mocks['jobs']->shouldReceive('totalFailed')->andReturn(0);
    $mocks['metrics']->shouldReceive('jobsProcessedPerMinute')->andReturn(0);
    $mocks['metrics']->shouldReceive('queueWithMaximumRuntime')->andReturn(null);
    $mocks['metrics']->shouldReceive('queueWithMaximumThroughput')->andReturn(null);
    $mocks['waitTimes']->shouldReceive('calculate')->andReturn([]);

    $overview = horizonDataFrom($mocks)->overview();

    expect($overview['status'])->toBe('paused')
        ->and($overview['paused_masters'])->toBe(1)
        ->and($overview['wait_queue'])->toBeNull()
        ->and($overview['wait_seconds'])->toBeNull()
        ->and($overview['queue_with_max_runtime'])->toBe('-')
        ->and($overview['queue_with_max_throughput'])->toBe('-');

    $empty = horizonContractMocks();
    $empty['masters']->shouldReceive('all')->andReturn([]);
    $empty['supervisors']->shouldReceive('all')->andReturn([]);
    $empty['jobs']->shouldReceive('countRecentlyFailed')->andReturn(0);
    $empty['jobs']->shouldReceive('countRecent')->andReturn(0);
    $empty['jobs']->shouldReceive('totalFailed')->andReturn(0);
    $empty['metrics']->shouldReceive('jobsProcessedPerMinute')->andReturn(0);
    $empty['metrics']->shouldReceive('queueWithMaximumRuntime')->andReturn(null);
    $empty['metrics']->shouldReceive('queueWithMaximumThroughput')->andReturn(null);
    $empty['waitTimes']->shouldReceive('calculate')->andReturn([]);

    expect(horizonDataFrom($empty)->overview()['status'])->toBe('inactive');
});

it('normalizes queue workload rows', function () {
    $mocks = horizonContractMocks();
    $mocks['workload']->shouldReceive('get')->andReturn([
        [
            'name' => 'default',
            'processes' => 2,
            'length' => 3,
            'wait' => 0.5,
            'split_queues' => [
                ['name' => 'high', 'length' => 1, 'wait' => 0.2],
            ],
        ],
        ['name' => 'mail', 'processes' => 1, 'length' => 0, 'wait' => 0, 'split_queues' => null],
    ]);

    $queues = horizonDataFrom($mocks)->queues();

    expect($queues)->toHaveCount(2)
        ->and($queues[0])->toBe([
            'name' => 'default',
            'processes' => 2,
            'length' => 3,
            'wait' => 0.5,
            'split_queues' => [
                ['name' => 'high', 'length' => 1, 'wait' => 0.2],
            ],
        ])
        ->and($queues[1]['split_queues'])->toBe([])
        ->and($queues[1]['wait'])->toBe(0.0);
});

it('merges active supervisors with inactive provisioning plan supervisors', function () {
    config()->set('horizon.defaults', []);
    config()->set('horizon.environments', [
        'local' => [
            'supervisor-1' => ['connection' => 'redis', 'queue' => ['default'], 'balance' => 'auto'],
            'supervisor-2' => ['connection' => 'redis', 'queue' => 'mail', 'balance' => 'simple'],
            'supervisor-3' => ['connection' => 'redis', 'queue' => ['default', 'mail'], 'balance' => 'auto'],
        ],
    ]);

    $mocks = horizonContractMocks();
    $mocks['masters']->shouldReceive('all')->andReturn([
        (object) ['name' => 'master-1', 'environment' => 'local', 'status' => 'running', 'pid' => 100, 'supervisors' => ['supervisor-1']],
    ]);
    $mocks['supervisors']->shouldReceive('all')->andReturn([
        (object) [
            'name' => 'master-1:supervisor-1',
            'master' => 'master-1',
            'pid' => 101,
            'status' => 'running',
            'processes' => ['redis:default' => 2],
            'options' => ['queue' => 'default', 'balance' => 'auto'],
        ],
        (object) [
            'name' => 'master-1:supervisor-2',
            'master' => 'master-1',
            'pid' => 102,
            'status' => 'paused',
            'processes' => ['redis:mail' => 1],
            'options' => ['queue' => 'mail', 'balance' => 'simple'],
        ],
    ]);

    $rows = horizonDataFrom($mocks)->supervisors();

    expect($rows)->toHaveCount(3)
        ->and(array_column($rows, 'name'))->toBe([
            'master-1:supervisor-1',
            'master-1:supervisor-2',
            'master-1:supervisor-3',
        ])
        ->and($rows[0]['pid'])->toBe('101')
        ->and($rows[0]['master_pid'])->toBe('100')
        ->and($rows[0]['status'])->toBe('running')
        ->and($rows[1]['status'])->toBe('paused')
        ->and($rows[2]['status'])->toBe('inactive')
        ->and($rows[2]['pid'])->toBeNull()
        ->and($rows[2]['processes'])->toBe([])
        ->and($rows[2]['options'])->toBe(['queue' => 'default,mail', 'balance' => 'auto'])
        ->and($rows[2]['master_status'])->toBe('running')
        ->and($rows[2]['environment'])->toBe('local');
});

it('normalizes a job record', function () {
    $mocks = horizonContractMocks();
    $record = (object) [
        'id' => 'abc12345',
        'connection' => 'redis',
        'queue' => 'default',
        'status' => 'failed',
        'payload' => json_encode([
            'displayName' => 'App\\Jobs\\ProcessOrder',
            'attempts' => 2,
            'maxTries' => 3,
            'timeout' => 60,
            'pushedAt' => 1_699_999_900.0,
        ]),
        'exception' => "RuntimeException: boom\nStack trace",
        'failed_at' => 1_700_000_000.0,
        'reserved_at' => 1_699_999_995.0,
        'delay' => null,
        'retried_by' => null,
    ];
    $mocks['jobs']->shouldReceive('getFailed')->andReturn(collect([$record]));
    $mocks['jobs']->shouldReceive('countFailed')->andReturn(1);

    $result = horizonDataFrom($mocks)->jobs('failed');

    expect($result['type'])->toBe('failed')
        ->and($result['total'])->toBe(1)
        ->and($result['jobs'][0])->toMatchArray([
            'id' => 'abc12345',
            'connection' => 'redis',
            'queue' => 'default',
            'name' => 'App\\Jobs\\ProcessOrder',
            'status' => 'failed',
            'exception' => "RuntimeException: boom\nStack trace",
            'failed_at' => 1_700_000_000.0,
            'reserved_at' => 1_699_999_995.0,
            'runtime' => 5.0,
            'attempts' => 2,
            'max_tries' => 3,
            'timeout' => 60,
            'pushed_at' => 1_699_999_900.0,
            'context' => null,
            'retried_by' => null,
        ])
        ->and($result['jobs'][0]['payload']['displayName'])->toBe('App\\Jobs\\ProcessOrder');
});

it('dispatches job list types to the repository', function (string $type, string $getter, string $counter) {
    $mocks = horizonContractMocks();
    $mocks['jobs']->shouldReceive($getter)->andReturn(collect([
        (object) [
            'id' => 'id-1',
            'connection' => 'redis',
            'queue' => 'default',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\Example']),
            'completed_at' => 1_700_000_010.0,
            'reserved_at' => 1_700_000_000.0,
        ],
    ]));
    $mocks['jobs']->shouldReceive($counter)->andReturn(5);

    $result = horizonDataFrom($mocks)->jobs($type);

    expect($result['type'])->toBe($type)
        ->and($result['total'])->toBe(5)
        ->and($result['jobs'][0]['name'])->toBe('App\\Jobs\\Example')
        ->and($result['jobs'][0]['status'])->toBe($type === 'recent' ? 'recent' : $type)
        ->and($result['jobs'][0]['runtime'])->toBe(10.0);
})->with([
    ['pending', 'getPending', 'countPending'],
    ['recent', 'getRecent', 'countRecent'],
    ['completed', 'getCompleted', 'countCompleted'],
    ['silenced', 'getSilenced', 'countSilenced'],
]);

it('returns an empty result for an unknown job list type', function () {
    $result = horizonDataFrom(horizonContractMocks())->jobs('nope');

    expect($result)->toBe(['type' => 'nope', 'total' => 0, 'jobs' => []]);
});

it('normalizes batches', function () {
    $batch = new class
    {
        public string $id = 'batch-1';

        public string $name = 'Import orders';

        public int $totalJobs = 10;

        public int $pendingJobs = 2;

        public int $failedJobs = 1;

        public array $failedJobIds = ['f1'];

        public array $options = ['allowFailures' => true];

        public DateTimeImmutable $createdAt;

        public ?DateTimeImmutable $finishedAt = null;

        public ?DateTimeImmutable $cancelledAt = null;

        public function __construct()
        {
            $this->createdAt = new DateTimeImmutable('@1700000000');
        }

        public function processedJobs(): int
        {
            return 7;
        }

        public function progress(): int
        {
            return 70;
        }
    };

    $repository = M::mock(BatchRepository::class);
    $repository->shouldReceive('get')->with(50, null)->andReturn([$batch]);
    $this->app->instance(BatchRepository::class, $repository);

    $result = horizonDataFrom(horizonContractMocks())->batches();

    expect($result['error'])->toBeNull()
        ->and($result['batches'])->toHaveCount(1)
        ->and($result['batches'][0])->toBe([
            'id' => 'batch-1',
            'name' => 'Import orders',
            'total_jobs' => 10,
            'pending_jobs' => 2,
            'failed_jobs' => 1,
            'failed_job_ids' => ['f1'],
            'processed_jobs' => 7,
            'progress' => 70,
            'created_at' => 1_700_000_000.0,
            'cancelled_at' => null,
            'finished_at' => null,
            'options' => ['allowFailures' => true],
        ]);
});

it('reports batch repository errors', function () {
    $queryRepository = M::mock(BatchRepository::class);
    $queryRepository->shouldReceive('get')->andThrow(new QueryException('testing', 'select * from job_batches', [], new RuntimeException('no such table')));
    $this->app->instance(BatchRepository::class, $queryRepository);

    $result = horizonDataFrom(horizonContractMocks())->batches();

    expect($result['batches'])->toBe([])
        ->and($result['error'])->toContain('Batches table is not available');

    $failingRepository = M::mock(BatchRepository::class);
    $failingRepository->shouldReceive('get')->andThrow(new RuntimeException('redis down'));
    $this->app->instance(BatchRepository::class, $failingRepository);

    $result = horizonDataFrom(horizonContractMocks())->batches();

    expect($result['batches'])->toBe([])
        ->and($result['error'])->toBe('redis down');
});

it('loads job and queue metrics with snapshots', function () {
    $mocks = horizonContractMocks();
    $mocks['metrics']->shouldReceive('measuredJobs')->andReturn(['App\\Jobs\\ProcessOrder']);
    $mocks['metrics']->shouldReceive('throughputForJob')->with('App\\Jobs\\ProcessOrder')->andReturn(120);
    $mocks['metrics']->shouldReceive('runtimeForJob')->with('App\\Jobs\\ProcessOrder')->andReturn(250.0);
    $mocks['metrics']->shouldReceive('measuredQueues')->andReturn(['default', 'mail']);
    $mocks['metrics']->shouldReceive('throughputForQueue')->with('default')->andReturn(80);
    $mocks['metrics']->shouldReceive('runtimeForQueue')->with('default')->andReturn(400.0);
    $mocks['metrics']->shouldReceive('throughputForQueue')->with('mail')->andReturn(5);
    $mocks['metrics']->shouldReceive('runtimeForQueue')->with('mail')->andReturn(50.0);
    $mocks['metrics']->shouldReceive('snapshotsForJob')->with('App\\Jobs\\ProcessOrder')->andReturn([
        (object) ['time' => 1_700_000_000, 'throughput' => 100, 'runtime' => 200.0],
    ]);
    $mocks['metrics']->shouldReceive('snapshotsForQueue')->with('default')->andReturn([
        (object) ['time' => new DateTimeImmutable('@1700000000'), 'throughput' => 90, 'runtime' => 300.0, 'wait' => 0.5],
    ]);

    $data = horizonDataFrom($mocks);

    expect($data->metrics('jobs'))->toBe([
        'kind' => 'jobs',
        'rows' => [
            ['name' => 'App\\Jobs\\ProcessOrder', 'throughput' => 120, 'runtime_ms' => 250.0],
        ],
    ])
        ->and($data->metrics('queues'))->toBe([
            'kind' => 'queues',
            'rows' => [
                ['name' => 'default', 'throughput' => 80, 'runtime_ms' => 400.0],
                ['name' => 'mail', 'throughput' => 5, 'runtime_ms' => 50.0],
            ],
        ])
        ->and($data->metricSnapshots('jobs', 'App\\Jobs\\ProcessOrder'))->toBe([
            ['time' => 1_700_000_000.0, 'throughput' => 100, 'runtime_ms' => 200.0, 'wait' => null],
        ])
        ->and($data->metricSnapshots('queues', 'default'))->toBe([
            ['time' => 1_700_000_000.0, 'throughput' => 90, 'runtime_ms' => 300.0, 'wait' => 0.5],
        ]);
});

it('loads monitored tags and tag details', function () {
    $mocks = horizonContractMocks();
    $mocks['tags']->shouldReceive('monitoring')->andReturn(['orders', 'billing']);
    $mocks['tags']->shouldReceive('count')->with('orders')->andReturn(2);
    $mocks['tags']->shouldReceive('count')->with('failed:orders')->andReturn(1);
    $mocks['tags']->shouldReceive('count')->with('billing')->andReturn(0);
    $mocks['tags']->shouldReceive('count')->with('failed:billing')->andReturn(0);
    $mocks['tags']->shouldReceive('paginate')->with('orders', 0, 50)->andReturn(['id-1']);
    $mocks['tags']->shouldReceive('count')->with('failed:orders')->andReturn(1);
    $mocks['jobs']->shouldReceive('getJobs')->with(['id-1'], 0)->andReturn(collect([
        (object) [
            'id' => 'id-1',
            'connection' => 'redis',
            'queue' => 'default',
            'status' => 'completed',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\ProcessOrder']),
            'completed_at' => 1_700_000_000.0,
            'reserved_at' => 1_699_999_990.0,
        ],
    ]));

    $data = horizonDataFrom($mocks);

    expect($data->tags())->toBe([
        ['tag' => 'billing', 'count' => 0],
        ['tag' => 'orders', 'count' => 3],
    ]);

    $detail = $data->tagDetail('orders');

    expect($detail['recent'])->toBe(2)
        ->and($detail['failed'])->toBe(1)
        ->and($detail['jobs'])->toHaveCount(1)
        ->and($detail['jobs'][0]['name'])->toBe('App\\Jobs\\ProcessOrder')
        ->and($detail['jobs'][0]['runtime'])->toBe(10.0);
});

it('returns empty tag detail when no jobs are tagged', function () {
    $mocks = horizonContractMocks();
    $mocks['tags']->shouldReceive('count')->with('empty')->andReturn(0);
    $mocks['tags']->shouldReceive('count')->with('failed:empty')->andReturn(0);
    $mocks['tags']->shouldReceive('paginate')->with('empty', 0, 50)->andReturn([]);

    expect(horizonDataFrom($mocks)->tagDetail('empty'))->toBe([
        'recent' => 0,
        'failed' => 0,
        'jobs' => [],
    ]);
});
