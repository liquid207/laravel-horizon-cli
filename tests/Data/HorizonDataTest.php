<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use CyanRock\LaravelHorizonCli\Data\HorizonData;
use Illuminate\Bus\Batch;
use Illuminate\Bus\BatchRepository;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Horizon\Contracts\TagRepository;
use Laravel\Horizon\Contracts\WorkloadRepository;
use Laravel\Horizon\WaitTimeCalculator;
use Mockery as M;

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

function horizonBatchFixture(array $overrides = []): Batch
{
    $batch = new Batch(
        M::mock(QueueFactory::class),
        M::mock(BatchRepository::class),
        'batch-1',
        'Import orders',
        10,
        2,
        1,
        ['f1'],
        ['allowFailures' => true],
        CarbonImmutable::createFromTimestamp(1_700_000_000),
    );

    foreach ($overrides as $key => $value) {
        $batch->{$key} = $value;
    }

    return $batch;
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

it('builds dashboard data with workload and master supervisors', function () {
    config()->set('horizon.trim.recent_failed', 10080);
    config()->set('horizon.trim.recent', 60);

    $mocks = horizonContractMocks();
    $mocks['masters']->shouldReceive('all')->andReturn([
        (object) ['name' => 'master-a', 'environment' => 'local', 'status' => 'running', 'pid' => 100, 'supervisors' => ['supervisor-1']],
    ]);
    $mocks['supervisors']->shouldReceive('all')->andReturn([
        (object) [
            'name' => 'master-a:supervisor-1',
            'master' => 'master-a',
            'pid' => 101,
            'status' => 'running',
            'processes' => ['redis:default' => 2],
            'options' => ['connection' => 'redis', 'queue' => 'default', 'balance' => 'auto'],
        ],
    ]);
    $mocks['workload']->shouldReceive('get')->andReturn([
        ['name' => 'default', 'processes' => 2, 'length' => 3, 'wait' => 0.5, 'split_queues' => []],
    ]);
    $mocks['jobs']->shouldReceive('countRecentlyFailed')->andReturn(1);
    $mocks['jobs']->shouldReceive('countRecent')->andReturn(10);
    $mocks['jobs']->shouldReceive('totalFailed')->andReturn(2);
    $mocks['metrics']->shouldReceive('jobsProcessedPerMinute')->andReturn(12);
    $mocks['metrics']->shouldReceive('queueWithMaximumRuntime')->andReturn('redis:default');
    $mocks['metrics']->shouldReceive('queueWithMaximumThroughput')->andReturn('redis:default');
    $mocks['waitTimes']->shouldReceive('calculate')->andReturn(['redis:default' => 0.25]);

    $dashboard = horizonDataFrom($mocks)->dashboard();

    expect($dashboard['stats']['status'])->toBe('running')
        ->and($dashboard['workload'])->toHaveCount(1)
        ->and($dashboard['masters'])->toHaveCount(1)
        ->and($dashboard['masters'][0]['name'])->toBe('master-a')
        ->and($dashboard['masters'][0]['supervisor_rows'])->toHaveCount(1)
        ->and($dashboard['masters'][0]['supervisor_rows'][0]['name'])->toBe('master-a:supervisor-1');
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
            'retried_by' => [],
            'tags' => [],
            'retry_of' => null,
            'batch_id' => null,
            'delayed' => false,
            'delayed_until' => null,
        ])
        ->and($result['jobs'][0]['payload']['displayName'])->toBe('App\\Jobs\\ProcessOrder');
});

it('normalizes job metadata from payload, context and retry history', function () {
    $pushedAt = 1_700_000_000.0;
    $mocks = horizonContractMocks();
    $record = (object) [
        'id' => 'meta0001',
        'connection' => 'redis',
        'queue' => 'default',
        'status' => 'failed',
        'payload' => json_encode([
            'displayName' => 'App\\Jobs\\ProcessOrder',
            'attempts' => 2,
            'pushedAt' => $pushedAt,
            'tags' => ['orders', 'billing', 'orders'],
            'retry_of' => 'original-1',
            'data' => [
                'batchId' => 'batch-1',
                'delay' => ['h' => 2],
                'orderId' => 42,
            ],
        ]),
        'context' => json_encode(['order_id' => 42]),
        'retried_by' => json_encode([
            ['id' => 'retry-a', 'status' => 'pending', 'retried_at' => 1_700_000_010.0],
            ['id' => 'retry-b', 'status' => 'completed', 'retried_at' => 1_700_000_020.0],
        ]),
        'failed_at' => $pushedAt + 20,
        'reserved_at' => $pushedAt + 10,
    ];
    $mocks['jobs']->shouldReceive('getFailed')->andReturn(collect([$record]));
    $mocks['jobs']->shouldReceive('countFailed')->andReturn(1);

    $job = horizonDataFrom($mocks)->jobs('failed')['jobs'][0];

    expect($job['tags'])->toBe(['orders', 'billing'])
        ->and($job['retry_of'])->toBe('original-1')
        ->and($job['batch_id'])->toBe('batch-1')
        ->and($job['delayed'])->toBeTrue()
        ->and($job['delayed_until'])->toBe(date('Y-m-d H:i:s', (int) ($pushedAt + 7200)))
        ->and($job['context'])->toBe(['order_id' => 42])
        ->and($job['data']['orderId'])->toBe(42)
        ->and($job['retried_by'])->toBe([
            ['id' => 'retry-b', 'status' => 'completed', 'retried_at' => 1_700_000_020.0],
            ['id' => 'retry-a', 'status' => 'pending', 'retried_at' => 1_700_000_010.0],
        ]);
});

it('dispatches job list types to the repository with pagination offset', function (string $type, string $getter, string $counter) {
    $mocks = horizonContractMocks();
    $mocks['jobs']->shouldReceive($getter)->with('49')->once()->andReturn(collect([
        (object) [
            'id' => 'id-1',
            'connection' => 'redis',
            'queue' => 'default',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\Example']),
            'completed_at' => 1_700_000_010.0,
            'reserved_at' => 1_700_000_000.0,
        ],
    ]));
    $mocks['jobs']->shouldReceive($counter)->andReturn(120);

    $result = horizonDataFrom($mocks)->jobs($type, 49);

    expect($result['type'])->toBe($type)
        ->and($result['total'])->toBe(120)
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

it('searches failed jobs by monitoring tag', function () {
    $mocks = horizonContractMocks();
    $mocks['tags']->shouldReceive('paginate')->with('failed:orders', 0, 50)->andReturn(['fail-1']);
    $mocks['tags']->shouldReceive('count')->with('failed:orders')->andReturn(1);
    $mocks['jobs']->shouldReceive('getJobs')->with(['fail-1'], 0)->andReturn(collect([
        (object) [
            'id' => 'fail-1',
            'connection' => 'redis',
            'queue' => 'default',
            'status' => 'failed',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\ChargeCard', 'tags' => ['orders']]),
            'failed_at' => 1_700_000_000.0,
        ],
    ]));

    $result = horizonDataFrom($mocks)->failedJobs('orders');

    expect($result['tag'])->toBe('orders')
        ->and($result['total'])->toBe(1)
        ->and($result['jobs'][0]['id'])->toBe('fail-1')
        ->and($result['jobs'][0]['tags'])->toBe(['orders']);

    $mocks = horizonContractMocks();
    $mocks['tags']->shouldReceive('paginate')->with('failed:orders', 50, 50)->andReturn([]);
    $mocks['tags']->shouldReceive('count')->with('failed:orders')->andReturn(80);

    $next = horizonDataFrom($mocks)->failedJobs('orders', 49);

    expect($next['jobs'])->toBe([])
        ->and($next['total'])->toBe(80);
});

it('loads a single job by id', function () {
    $mocks = horizonContractMocks();
    $mocks['jobs']->shouldReceive('getJobs')->with(['job-1'])->andReturn(collect([
        (object) [
            'id' => 'job-1',
            'connection' => 'redis',
            'queue' => 'default',
            'status' => 'failed',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\Example', 'tags' => ['orders']]),
            'failed_at' => 1_700_000_000.0,
            'reserved_at' => 1_699_999_990.0,
        ],
    ]));

    $job = horizonDataFrom($mocks)->job('job-1');

    expect($job)->not->toBeNull()
        ->and($job['id'])->toBe('job-1')
        ->and($job['tags'])->toBe(['orders']);

    $mocks = horizonContractMocks();
    $mocks['jobs']->shouldReceive('getJobs')->with(['missing'])->andReturn(collect());

    expect(horizonDataFrom($mocks)->job('missing'))->toBeNull();
});

it('normalizes batches', function () {
    $batch = horizonBatchFixture();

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
            'processed_jobs' => 8,
            'progress' => 80,
            'created_at' => 1_700_000_000.0,
            'cancelled_at' => null,
            'finished_at' => null,
            'options' => ['allowFailures' => true],
        ]);
});

it('passes the before id cursor when paginating batches', function () {
    $repository = M::mock(BatchRepository::class);
    $repository->shouldReceive('get')->with(50, 'batch-10')->once()->andReturn([]);
    $this->app->instance(BatchRepository::class, $repository);

    $result = horizonDataFrom(horizonContractMocks())->batches(null, 'batch-10');

    expect($result['batches'])->toBe([])
        ->and($result['error'])->toBeNull();
});

it('searches batches by name or id and loads batch details', function () {
    config()->set('database.connections.testing', [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
    ]);
    config()->set('queue.batching.database', 'testing');
    DB::purge('testing');
    Schema::dropIfExists('job_batches');
    Schema::create('job_batches', function (Blueprint $table): void {
        $table->string('id')->primary();
        $table->string('name')->nullable();
        $table->integer('total_jobs');
        $table->integer('pending_jobs');
        $table->integer('failed_jobs');
        $table->longText('failed_job_ids');
        $table->longText('options')->nullable();
        $table->integer('cancelled_at')->nullable();
        $table->integer('created_at');
        $table->integer('finished_at')->nullable();
    });

    DB::table('job_batches')->insert([
        ['id' => 'batch-1', 'name' => 'Import orders', 'total_jobs' => 2, 'pending_jobs' => 1, 'failed_jobs' => 1, 'failed_job_ids' => '["fail-1"]', 'options' => '{}', 'cancelled_at' => null, 'created_at' => 1_700_000_000, 'finished_at' => null],
        ['id' => 'batch-2', 'name' => 'Send invoices', 'total_jobs' => 1, 'pending_jobs' => 0, 'failed_jobs' => 0, 'failed_job_ids' => '[]', 'options' => '{}', 'cancelled_at' => null, 'created_at' => 1_700_000_100, 'finished_at' => 1_700_000_200],
    ]);

    $batch = horizonBatchFixture(['id' => 'batch-1', 'failedJobIds' => ['fail-1']]);
    $repository = M::mock(BatchRepository::class);
    $repository->shouldReceive('find')->with('batch-1')->andReturn($batch);
    $repository->shouldReceive('find')->with('missing')->andReturnNull();
    $this->app->instance(BatchRepository::class, $repository);

    $mocks = horizonContractMocks();
    $mocks['jobs']->shouldReceive('getJobs')->with(['fail-1'])->andReturn(collect([
        (object) [
            'id' => 'fail-1',
            'connection' => 'redis',
            'queue' => 'default',
            'status' => 'failed',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\ImportRow']),
            'failed_at' => 1_700_000_050.0,
            'reserved_at' => 1_700_000_045.0,
        ],
    ]));

    $data = horizonDataFrom($mocks);
    $search = $data->batches('Import');

    expect($search['error'])->toBeNull()
        ->and($search['batches'])->toHaveCount(1)
        ->and($search['batches'][0]['id'])->toBe('batch-1');

    $detail = $data->batchDetail('batch-1');

    expect($detail['batch']['id'])->toBe('batch-1')
        ->and($detail['failed_jobs'])->toHaveCount(1)
        ->and($detail['failed_jobs'][0]['name'])->toBe('App\\Jobs\\ImportRow')
        ->and($detail['failed_jobs'][0]['runtime'])->toBe(5.0);

    expect(fn () => $data->batchDetail('missing'))->toThrow(RuntimeException::class, 'Batch not found: missing');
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
    $mocks['metrics']->shouldReceive('measuredQueues')->andReturn(['default', 'mail']);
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
            ['name' => 'App\\Jobs\\ProcessOrder'],
        ],
    ])
        ->and($data->metrics('queues'))->toBe([
            'kind' => 'queues',
            'rows' => [
                ['name' => 'default'],
                ['name' => 'mail'],
            ],
        ])
        ->and($data->metricSnapshots('jobs', 'App\\Jobs\\ProcessOrder'))->toBe([
            ['time' => 1_700_000_000.0, 'throughput' => 100, 'runtime' => 0.2, 'wait' => null],
        ])
        ->and($data->metricSnapshots('queues', 'default'))->toBe([
            ['time' => 1_700_000_000.0, 'throughput' => 90, 'runtime' => 0.3, 'wait' => 0.5],
        ]);
});

it('loads monitored tags and tag details', function () {
    $mocks = horizonContractMocks();
    $mocks['tags']->shouldReceive('monitoring')->andReturn(['orders', 'billing']);
    $mocks['tags']->shouldReceive('count')->with('orders')->andReturn(2);
    $mocks['tags']->shouldReceive('count')->with('failed:orders')->times(3)->andReturn(1);
    $mocks['tags']->shouldReceive('count')->with('billing')->andReturn(0);
    $mocks['tags']->shouldReceive('count')->with('failed:billing')->andReturn(0);
    $mocks['tags']->shouldReceive('paginate')->with('orders', 0, 50)->once()->andReturn(['id-1']);
    $mocks['tags']->shouldReceive('paginate')->with('failed:orders', 0, 50)->once()->andReturn(['fail-1']);
    $mocks['jobs']->shouldReceive('getJobs')->with(['id-1'], 0)->once()->andReturn(collect([
        (object) [
            'id' => 'id-1',
            'connection' => 'redis',
            'queue' => 'default',
            'status' => 'completed',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\ProcessOrder', 'tags' => ['orders']]),
            'completed_at' => 1_700_000_000.0,
            'reserved_at' => 1_699_999_990.0,
        ],
    ]));
    $mocks['jobs']->shouldReceive('getJobs')->with(['fail-1'], 0)->once()->andReturn(collect([
        (object) [
            'id' => 'fail-1',
            'connection' => 'redis',
            'queue' => 'default',
            'status' => 'failed',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\ChargeCard', 'tags' => ['orders']]),
            'failed_at' => 1_700_000_000.0,
            'reserved_at' => 1_699_999_995.0,
        ],
    ]));

    $data = horizonDataFrom($mocks);

    expect($data->tags())->toBe([
        ['tag' => 'billing', 'count' => 0],
        ['tag' => 'orders', 'count' => 3],
    ]);

    $recent = $data->tagDetail('orders');

    expect($recent['type'])->toBe('recent')
        ->and($recent['recent_count'])->toBe(2)
        ->and($recent['failed_count'])->toBe(1)
        ->and($recent['total'])->toBe(2)
        ->and($recent['starting_at'])->toBe(0)
        ->and($recent['jobs'])->toHaveCount(1)
        ->and($recent['jobs'][0]['name'])->toBe('App\\Jobs\\ProcessOrder')
        ->and($recent['jobs'][0]['runtime'])->toBe(10.0)
        ->and($recent['jobs'][0]['tags'])->toBe(['orders']);

    $failed = $data->tagDetail('orders', 'failed');

    expect($failed['type'])->toBe('failed')
        ->and($failed['total'])->toBe(1)
        ->and($failed['jobs'][0]['id'])->toBe('fail-1');
});

it('returns empty tag detail when no jobs are tagged', function () {
    $mocks = horizonContractMocks();
    $mocks['tags']->shouldReceive('count')->with('empty')->andReturn(0);
    $mocks['tags']->shouldReceive('count')->with('failed:empty')->andReturn(0);
    $mocks['tags']->shouldReceive('paginate')->with('empty', 0, 50)->andReturn([]);

    expect(horizonDataFrom($mocks)->tagDetail('empty'))->toBe([
        'tag' => 'empty',
        'type' => 'recent',
        'recent_count' => 0,
        'failed_count' => 0,
        'total' => 0,
        'starting_at' => 0,
        'limit' => 50,
        'jobs' => [],
    ]);
});
