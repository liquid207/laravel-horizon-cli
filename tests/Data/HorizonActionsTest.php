<?php

declare(strict_types=1);

use CyanRock\LaravelHorizonCli\Data\HorizonActions;
use Illuminate\Bus\Batch;
use Illuminate\Bus\BatchRepository;
use Illuminate\Contracts\Bus\Dispatcher;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Horizon\Jobs\MonitorTag;
use Laravel\Horizon\Jobs\RetryFailedJob;
use Laravel\Horizon\Jobs\StopMonitoringTag;
use Mockery as M;

function horizonActionsMocks(array $overrides = []): array
{
    return [
        'jobs' => $overrides['jobs'] ?? M::mock(JobRepository::class),
        'supervisors' => $overrides['supervisors'] ?? M::mock(SupervisorRepository::class),
        'dispatcher' => $overrides['dispatcher'] ?? M::mock(Dispatcher::class),
    ];
}

it('retries an existing failed job through the dispatcher', function () {
    $mocks = horizonActionsMocks();
    $mocks['jobs']->shouldReceive('findFailed')->with('job-1')->andReturn((object) ['id' => 'job-1']);
    $mocks['dispatcher']->shouldReceive('dispatch')
        ->once()
        ->with(M::on(fn ($job) => $job instanceof RetryFailedJob && $job->id === 'job-1'));

    $actions = new HorizonActions($mocks['jobs'], $mocks['supervisors'], $mocks['dispatcher']);
    $actions->retryFailedJob('job-1');
});

it('throws when retrying a missing failed job', function () {
    $mocks = horizonActionsMocks();
    $mocks['jobs']->shouldReceive('findFailed')->with('missing')->andReturn(null);
    $mocks['dispatcher']->shouldReceive('dispatch')->never();

    $actions = new HorizonActions($mocks['jobs'], $mocks['supervisors'], $mocks['dispatcher']);

    expect(fn () => $actions->retryFailedJob('missing'))
        ->toThrow(RuntimeException::class, 'Failed job not found: missing');
});

it('forgets failed jobs in the repository and the queue failer', function () {
    $mocks = horizonActionsMocks();
    $mocks['jobs']->shouldReceive('deleteFailed')->with('job-1')->andReturn(1);

    $failer = new class
    {
        public array $forgotten = [];

        public function forget(string $id): bool
        {
            $this->forgotten[] = $id;

            return true;
        }
    };
    $this->app->instance('queue.failer', $failer);

    $actions = new HorizonActions($mocks['jobs'], $mocks['supervisors'], $mocks['dispatcher']);
    $actions->forgetFailedJob('job-1');

    expect($failer->forgotten)->toBe(['job-1']);
});

it('succeeds forgetting when only the failer had the job', function () {
    $mocks = horizonActionsMocks();
    $mocks['jobs']->shouldReceive('deleteFailed')->with('job-2')->andReturn(0);

    $failer = new class
    {
        public function forget(string $id): bool
        {
            return true;
        }
    };
    $this->app->instance('queue.failer', $failer);

    $actions = new HorizonActions($mocks['jobs'], $mocks['supervisors'], $mocks['dispatcher']);

    expect(fn () => $actions->forgetFailedJob('job-2'))->not->toThrow(RuntimeException::class);
});

it('ignores a failing queue failer when the repository deleted the job', function () {
    $mocks = horizonActionsMocks();
    $mocks['jobs']->shouldReceive('deleteFailed')->with('job-3')->andReturn(1);

    $failer = new class
    {
        public function forget(string $id): bool
        {
            throw new RuntimeException('failer unavailable');
        }
    };
    $this->app->instance('queue.failer', $failer);

    $actions = new HorizonActions($mocks['jobs'], $mocks['supervisors'], $mocks['dispatcher']);

    expect(fn () => $actions->forgetFailedJob('job-3'))->not->toThrow(RuntimeException::class);
});

it('throws when forgetting an unknown failed job', function () {
    $mocks = horizonActionsMocks();
    $mocks['jobs']->shouldReceive('deleteFailed')->with('missing')->andReturn(0);

    $failer = new class
    {
        public function forget(string $id): bool
        {
            return false;
        }
    };
    $this->app->instance('queue.failer', $failer);

    $actions = new HorizonActions($mocks['jobs'], $mocks['supervisors'], $mocks['dispatcher']);

    expect(fn () => $actions->forgetFailedJob('missing'))
        ->toThrow(RuntimeException::class, 'Failed job not found: missing');
});

it('signals supervisors to pause and continue', function () {
    $mocks = horizonActionsMocks();
    $mocks['supervisors']->shouldReceive('all')->andReturn([
        (object) ['name' => 'master-1:supervisor-1', 'pid' => 123],
        (object) ['name' => 'master-1:supervisor-2', 'pid' => 456],
    ]);

    $sent = [];
    $sender = function (int $pid, int $signal) use (&$sent): bool {
        $sent[] = [$pid, $signal];

        return true;
    };

    $actions = new HorizonActions($mocks['jobs'], $mocks['supervisors'], $mocks['dispatcher'], $sender);
    $actions->pauseSupervisor('master-1:supervisor-1');
    $actions->continueSupervisor('master-1:supervisor-2');

    $sigusr2 = defined('SIGUSR2') ? SIGUSR2 : 12;
    $sigcont = defined('SIGCONT') ? SIGCONT : 18;

    expect($sent)->toBe([
        [123, $sigusr2],
        [456, $sigcont],
    ]);
});

it('throws when signaling an unknown supervisor', function () {
    $mocks = horizonActionsMocks();
    $mocks['supervisors']->shouldReceive('all')->andReturn([]);

    $actions = new HorizonActions($mocks['jobs'], $mocks['supervisors'], $mocks['dispatcher'], fn () => true);

    expect(fn () => $actions->pauseSupervisor('missing'))
        ->toThrow(RuntimeException::class, 'Supervisor not found: missing');
});

it('throws when a supervisor has no running process', function () {
    $mocks = horizonActionsMocks();
    $mocks['supervisors']->shouldReceive('all')->andReturn([
        (object) ['name' => 'master-1:supervisor-1', 'pid' => 0],
    ]);

    $actions = new HorizonActions($mocks['jobs'], $mocks['supervisors'], $mocks['dispatcher'], fn () => true);

    expect(fn () => $actions->continueSupervisor('master-1:supervisor-1'))
        ->toThrow(RuntimeException::class, 'Supervisor master-1:supervisor-1 has no running process.');
});

it('throws when the signal cannot be delivered', function () {
    $mocks = horizonActionsMocks();
    $mocks['supervisors']->shouldReceive('all')->andReturn([
        (object) ['name' => 'master-1:supervisor-1', 'pid' => 123],
    ]);

    $actions = new HorizonActions($mocks['jobs'], $mocks['supervisors'], $mocks['dispatcher'], fn () => false);

    expect(fn () => $actions->pauseSupervisor('master-1:supervisor-1'))
        ->toThrow(RuntimeException::class, 'Failed to send SIGUSR2 to supervisor master-1:supervisor-1 (PID 123).');
});

it('retries failed jobs in a batch skipping existing retries', function () {
    $batch = M::mock(Batch::class);
    $batch->failedJobIds = ['fail-1', 'fail-2', 'fail-3'];

    $repository = M::mock(BatchRepository::class);
    $repository->shouldReceive('find')->with('batch-1')->andReturn($batch);
    $this->app->instance(BatchRepository::class, $repository);

    $mocks = horizonActionsMocks();
    $mocks['jobs']->shouldReceive('getJobs')->with(['fail-1', 'fail-2', 'fail-3'])->andReturn(collect([
        (object) ['id' => 'fail-1', 'payload' => json_encode(['retry_of' => null])],
        (object) ['id' => 'fail-2', 'payload' => json_encode(['retry_of' => 'fail-1'])],
        (object) ['id' => 'fail-3', 'payload' => null],
        'not-an-object',
    ]));
    $mocks['dispatcher']->shouldReceive('dispatch')->twice()
        ->with(M::on(fn ($job) => $job instanceof RetryFailedJob && in_array($job->id, ['fail-1', 'fail-3'], true)));

    $actions = new HorizonActions($mocks['jobs'], $mocks['supervisors'], $mocks['dispatcher']);

    expect($actions->retryBatch('batch-1'))->toBe(2);
});

it('throws when retrying a missing batch', function () {
    $repository = M::mock(BatchRepository::class);
    $repository->shouldReceive('find')->with('missing')->andReturn(null);
    $this->app->instance(BatchRepository::class, $repository);

    $mocks = horizonActionsMocks();
    $actions = new HorizonActions($mocks['jobs'], $mocks['supervisors'], $mocks['dispatcher']);

    expect(fn () => $actions->retryBatch('missing'))
        ->toThrow(RuntimeException::class, 'Batch not found: missing');
});

it('monitors and stops monitoring tags', function () {
    $mocks = horizonActionsMocks();
    $mocks['dispatcher']->shouldReceive('dispatch')
        ->with(M::on(fn ($job) => $job instanceof MonitorTag && $job->tag === 'orders'))
        ->once();
    $mocks['dispatcher']->shouldReceive('dispatch')
        ->with(M::on(fn ($job) => $job instanceof StopMonitoringTag && $job->tag === 'orders'))
        ->once();

    $actions = new HorizonActions($mocks['jobs'], $mocks['supervisors'], $mocks['dispatcher']);
    $actions->monitorTag(' orders ');
    $actions->stopMonitoringTag(' orders ');
});

it('requires a non-empty tag for monitoring actions', function () {
    $mocks = horizonActionsMocks();
    $mocks['dispatcher']->shouldReceive('dispatch')->never();

    $actions = new HorizonActions($mocks['jobs'], $mocks['supervisors'], $mocks['dispatcher']);

    expect(fn () => $actions->monitorTag('  '))->toThrow(RuntimeException::class, 'Tag is required.');
    expect(fn () => $actions->stopMonitoringTag(''))->toThrow(RuntimeException::class, 'Tag is required.');
});
