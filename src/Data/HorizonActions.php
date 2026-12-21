<?php

declare(strict_types=1);

namespace CyanRock\LaravelHorizonCli\Data;

use CyanRock\LaravelHorizonCli\Support\Value;
use Illuminate\Bus\Batch;
use Illuminate\Bus\BatchRepository;
use Illuminate\Contracts\Bus\Dispatcher;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Horizon\Jobs\MonitorTag;
use Laravel\Horizon\Jobs\RetryFailedJob;
use Laravel\Horizon\Jobs\StopMonitoringTag;
use RuntimeException;
use Throwable;

class HorizonActions
{
    /**
     * @var callable(int, int): bool
     */
    private $signalSender;

    public function __construct(
        private JobRepository $jobs,
        private SupervisorRepository $supervisors,
        private Dispatcher $dispatcher,
        ?callable $signalSender = null,
    ) {
        $this->signalSender = $signalSender ?? static fn (int $pid, int $signal): bool => @posix_kill($pid, $signal);
    }

    public function retryFailedJob(string $id): void
    {
        if ($this->jobs->findFailed($id) === null) {
            throw new RuntimeException("Failed job not found: {$id}");
        }

        $this->dispatcher->dispatch(new RetryFailedJob($id));
    }

    public function forgetFailedJob(string $id): void
    {
        $deleted = (int) $this->jobs->deleteFailed($id) > 0;
        $forgotten = false;

        try {
            $forgotten = (bool) app('queue.failer')->forget($id);
        } catch (Throwable $exception) {
            if (! $deleted) {
                throw $exception;
            }
        }

        if (! $deleted && ! $forgotten) {
            throw new RuntimeException("Failed job not found: {$id}");
        }
    }

    public function retryBatch(string $id): int
    {
        $batch = app(BatchRepository::class)->find($id);

        if (! $batch instanceof Batch) {
            throw new RuntimeException("Batch not found: {$id}");
        }

        $failedIds = $batch->failedJobIds;
        $ids = array_values(array_map(fn (mixed $failedId): string => Value::string($failedId), $failedIds));
        $records = $ids === [] ? collect() : $this->jobs->getJobs($ids);
        $items = $records->all();
        $retried = 0;

        foreach ($items as $job) {
            if (! is_object($job)) {
                continue;
            }

            $payload = Value::field($job, 'payload');

            if (is_string($payload)) {
                $decoded = json_decode($payload, true);
                $payload = is_array($decoded) ? $decoded : [];
            }

            if (Value::field($payload, 'retry_of') !== null && Value::string(Value::field($payload, 'retry_of')) !== '') {
                continue;
            }

            $jobId = Value::string(Value::field($job, 'id'));

            if ($jobId === '') {
                continue;
            }

            $this->dispatcher->dispatch(new RetryFailedJob($jobId));
            $retried++;
        }

        return $retried;
    }

    public function monitorTag(string $tag): void
    {
        $tag = trim($tag);

        if ($tag === '') {
            throw new RuntimeException('Tag is required.');
        }

        $this->dispatcher->dispatch(new MonitorTag($tag));
    }

    public function stopMonitoringTag(string $tag): void
    {
        $tag = trim($tag);

        if ($tag === '') {
            throw new RuntimeException('Tag is required.');
        }

        $this->dispatcher->dispatch(new StopMonitoringTag($tag));
    }

    public function pauseSupervisor(string $name): void
    {
        $this->signalSupervisor($name, self::signal('SIGUSR2', 12), 'SIGUSR2');
    }

    public function continueSupervisor(string $name): void
    {
        $this->signalSupervisor($name, self::signal('SIGCONT', 18), 'SIGCONT');
    }

    private function signalSupervisor(string $name, int $signal, string $signalName): void
    {
        $supervisor = null;

        foreach (Value::objects($this->supervisors->all()) as $candidate) {
            if (Value::field($candidate, 'name') === $name) {
                $supervisor = $candidate;

                break;
            }
        }

        if ($supervisor === null) {
            throw new RuntimeException("Supervisor not found: {$name}");
        }

        $pid = Value::int(Value::field($supervisor, 'pid'));

        if ($pid <= 0) {
            throw new RuntimeException("Supervisor {$name} has no running process.");
        }

        if (! ($this->signalSender)($pid, $signal)) {
            throw new RuntimeException("Failed to send {$signalName} to supervisor {$name} (PID {$pid}).");
        }
    }

    private static function signal(string $name, int $fallback): int
    {
        $value = defined($name) ? constant($name) : $fallback;

        return is_int($value) ? $value : $fallback;
    }
}
