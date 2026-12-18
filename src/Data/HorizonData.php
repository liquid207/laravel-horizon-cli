<?php

declare(strict_types=1);

namespace Shuai\LaravelHorizonCli\Data;

use Illuminate\Bus\BatchRepository;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Horizon\Contracts\TagRepository;
use Laravel\Horizon\Contracts\WorkloadRepository;
use Laravel\Horizon\ProvisioningPlan;
use Laravel\Horizon\WaitTimeCalculator;
use Shuai\LaravelHorizonCli\Support\Value;
use Throwable;

class HorizonData
{
    public function __construct(
        private JobRepository $jobs,
        private SupervisorRepository $supervisors,
        private MasterSupervisorRepository $masters,
        private WorkloadRepository $workload,
        private MetricsRepository $metrics,
        private TagRepository $tags,
        private WaitTimeCalculator $waitTimes,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function overview(): array
    {
        $masters = collect(Value::objects($this->masters->all()));
        $supervisors = collect(Value::objects($this->supervisors->all()));

        $status = 'inactive';

        if ($masters->isNotEmpty()) {
            $status = $masters->every(fn (object $master): bool => Value::field($master, 'status') === 'paused')
                ? 'paused'
                : 'running';
        }

        $waitTimes = $this->waitTimes->calculate();
        $waitQueue = null;
        $waitSeconds = null;

        if ($waitTimes !== []) {
            $firstKey = array_key_first($waitTimes);
            $waitQueue = (string) $firstKey;
            $waitSeconds = Value::float($waitTimes[$firstKey]);
        }

        $mastersList = $masters
            ->sortBy(fn (object $master): string => Value::string(Value::field($master, 'name')))
            ->map(function (object $master): array {
                $pid = Value::field($master, 'pid');
                $supervisors = Value::field($master, 'supervisors');

                return [
                    'name' => Value::string(Value::field($master, 'name')),
                    'environment' => Value::string(Value::field($master, 'environment', config('app.env', 'local'))),
                    'status' => Value::string(Value::field($master, 'status'), 'inactive'),
                    'pid' => $pid !== null ? Value::string($pid) : null,
                    'supervisors' => is_array($supervisors) ? count($supervisors) : 0,
                ];
            })
            ->values()
            ->all();

        return [
            'status' => $status,
            'masters_count' => $masters->count(),
            'supervisors_count' => $supervisors->count(),
            'failed_jobs' => (int) $this->jobs->countRecentlyFailed(),
            'jobs_per_minute' => (int) round((float) $this->metrics->jobsProcessedPerMinute()),
            'paused_masters' => $masters->filter(fn (object $master): bool => Value::field($master, 'status') === 'paused')->count(),
            'processes' => (int) $supervisors->sum(fn (object $supervisor): int => Value::sumInts(Value::field($supervisor, 'processes'))),
            'recent_jobs' => (int) $this->jobs->countRecent(),
            'total_failed' => (int) $this->jobs->totalFailed(),
            'queue_with_max_runtime' => $this->metrics->queueWithMaximumRuntime() ?: '-',
            'queue_with_max_throughput' => $this->metrics->queueWithMaximumThroughput() ?: '-',
            'masters' => $mastersList,
            'wait_queue' => $waitQueue,
            'wait_seconds' => $waitSeconds,
            'failed_period_minutes' => Value::int(config('horizon.trim.recent_failed', config('horizon.trim.failed', 0))),
            'recent_period_minutes' => Value::int(config('horizon.trim.recent', 0)),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function queues(): array
    {
        $rows = [];

        foreach ($this->workload->get() as $queue) {
            $splitQueues = is_array($queue['split_queues'] ?? null) ? $queue['split_queues'] : [];

            $rows[] = [
                'name' => (string) $queue['name'],
                'processes' => (int) $queue['processes'],
                'length' => (int) $queue['length'],
                'wait' => (float) $queue['wait'],
                'split_queues' => array_map(fn ($split) => [
                    'name' => (string) $split['name'],
                    'length' => (int) $split['length'],
                    'wait' => (float) $split['wait'],
                ], $splitQueues),
            ];
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function supervisors(): array
    {
        $masters = collect(Value::objects($this->masters->all()))
            ->keyBy(fn (object $master): string => Value::string(Value::field($master, 'name')))
            ->sortBy(fn (object $master): string => Value::string(Value::field($master, 'name')));

        $supervisors = collect(Value::objects($this->supervisors->all()))
            ->sortBy(fn (object $supervisor): string => Value::string(Value::field($supervisor, 'name')))
            ->groupBy(fn (object $supervisor): string => Value::string(Value::field($supervisor, 'master')));

        $rows = [];

        foreach ($masters as $name => $master) {
            $name = Value::string($name);
            $environment = Value::string(
                Value::field($master, 'environment', config('horizon.env') ?? config('app.env', 'local'))
            );
            $active = $supervisors->get($name);

            if (! $active instanceof Collection) {
                $active = collect();
            }

            $plan = [];

            try {
                $masterPlan = ProvisioningPlan::get($name)->plan;
                $environmentPlan = $masterPlan[$environment] ?? null;

                if (is_array($environmentPlan)) {
                    $plan = $environmentPlan;
                }
            } catch (Throwable) {
                $plan = [];
            }

            $inactive = [];

            foreach ($plan as $key => $value) {
                $options = is_array($value) ? $value : [];
                $queue = $options['queue'] ?? '';
                $queueText = is_array($queue)
                    ? implode(',', array_map(fn (mixed $item): string => Value::string($item), $queue))
                    : Value::string($queue);

                $inactive[] = (object) [
                    'name' => $name.':'.Value::string($key),
                    'master' => $name,
                    'status' => 'inactive',
                    'processes' => [],
                    'options' => [
                        'queue' => $queueText,
                        'balance' => $options['balance'] ?? null,
                    ],
                ];
            }

            $merged = $active
                ->merge($inactive)
                ->unique(fn (mixed $supervisor): string => Value::string(Value::field($supervisor, 'name')))
                ->values();

            foreach ($merged as $supervisor) {
                $pid = Value::field($supervisor, 'pid');
                $masterPid = Value::field($master, 'pid');
                $processes = Value::field($supervisor, 'processes');
                $options = Value::field($supervisor, 'options');

                $rows[] = [
                    'name' => Value::string(Value::field($supervisor, 'name')),
                    'master' => Value::string(Value::field($supervisor, 'master', $name)),
                    'master_name' => $name,
                    'environment' => $environment,
                    'master_status' => Value::string(Value::field($master, 'status'), 'inactive'),
                    'master_pid' => $masterPid !== null ? Value::string($masterPid) : null,
                    'pid' => $pid !== null ? Value::string($pid) : null,
                    'status' => Value::string(Value::field($supervisor, 'status'), 'inactive'),
                    'processes' => is_array($processes) ? $processes : [],
                    'options' => is_array($options) ? $options : [],
                ];
            }
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    public function jobs(string $type): array
    {
        [$records, $total] = match ($type) {
            'pending' => [$this->jobs->getPending(), $this->jobs->countPending()],
            'recent' => [$this->jobs->getRecent(), $this->jobs->countRecent()],
            'completed' => [$this->jobs->getCompleted(), $this->jobs->countCompleted()],
            'silenced' => [$this->jobs->getSilenced(), $this->jobs->countSilenced()],
            'failed' => [$this->jobs->getFailed(), $this->jobs->countFailed()],
            default => [collect(), 0],
        };

        return [
            'type' => $type,
            'total' => (int) $total,
            'jobs' => $this->normalizeJobs($records, $type),
        ];
    }

    /**
     * @return array{batches: list<array<string, mixed>>, error: string|null}
     */
    public function batches(): array
    {
        try {
            $batches = app(BatchRepository::class)->get(50, null);
        } catch (QueryException $exception) {
            return ['batches' => [], 'error' => 'Batches table is not available: '.$exception->getMessage()];
        } catch (Throwable $exception) {
            return ['batches' => [], 'error' => $exception->getMessage()];
        }

        return [
            'batches' => array_values(array_map(fn ($batch) => [
                'id' => (string) $batch->id,
                'name' => (string) $batch->name,
                'total_jobs' => (int) $batch->totalJobs,
                'pending_jobs' => (int) $batch->pendingJobs,
                'failed_jobs' => (int) $batch->failedJobs,
                'failed_job_ids' => array_values(array_map(fn (mixed $id): string => Value::string($id), $batch->failedJobIds)),
                'processed_jobs' => (int) $batch->processedJobs(),
                'progress' => (int) round((float) $batch->progress()),
                'created_at' => self::toTimestamp($batch->createdAt),
                'cancelled_at' => self::toTimestamp($batch->cancelledAt),
                'finished_at' => self::toTimestamp($batch->finishedAt),
                'options' => $batch->options,
            ], $batches)),
            'error' => null,
        ];
    }

    /**
     * @return array{kind: string, rows: list<array<string, mixed>>}
     */
    public function metrics(string $kind): array
    {
        $isQueue = $kind === 'queues';
        $names = $isQueue ? $this->metrics->measuredQueues() : $this->metrics->measuredJobs();

        $rows = [];

        foreach ($names as $name) {
            $name = Value::string($name);

            $rows[] = [
                'name' => $name,
                'throughput' => $isQueue
                    ? (int) $this->metrics->throughputForQueue($name)
                    : (int) $this->metrics->throughputForJob($name),
                'runtime_ms' => $isQueue
                    ? (float) $this->metrics->runtimeForQueue($name)
                    : (float) $this->metrics->runtimeForJob($name),
            ];
        }

        return ['kind' => $kind, 'rows' => $rows];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function metricSnapshots(string $kind, string $name): array
    {
        $snapshots = $kind === 'queues'
            ? $this->metrics->snapshotsForQueue($name)
            : $this->metrics->snapshotsForJob($name);

        return array_values(array_map(function (mixed $snapshot): array {
            $wait = Value::field($snapshot, 'wait');

            return [
                'time' => self::toTimestamp(Value::field($snapshot, 'time')),
                'throughput' => Value::int(Value::field($snapshot, 'throughput')),
                'runtime_ms' => Value::float(Value::field($snapshot, 'runtime')),
                'wait' => $wait !== null ? Value::float($wait) : null,
            ];
        }, $snapshots));
    }

    /**
     * @return list<array{tag: string, count: int}>
     */
    public function tags(): array
    {
        $tags = [];

        foreach ($this->tags->monitoring() as $tag) {
            $name = Value::string($tag);

            $tags[] = [
                'tag' => $name,
                'count' => (int) $this->tags->count($name) + (int) $this->tags->count('failed:'.$name),
            ];
        }

        usort($tags, fn (array $left, array $right): int => $left['tag'] <=> $right['tag']);

        return $tags;
    }

    /**
     * @return array{recent: int, failed: int, jobs: list<array<string, mixed>>}
     */
    public function tagDetail(string $tag): array
    {
        $recent = (int) $this->tags->count($tag);
        $failed = (int) $this->tags->count('failed:'.$tag);
        $ids = $this->tags->paginate($tag, 0, 50);
        $jobs = $ids === []
            ? []
            : $this->normalizeJobs($this->jobs->getJobs($ids, 0), 'tag');

        return ['recent' => $recent, 'failed' => $failed, 'jobs' => $jobs];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function normalizeJobs(mixed $records, string $list): array
    {
        if ($records instanceof Collection) {
            $records = $records->all();
        }

        if (! is_array($records)) {
            return [];
        }

        $jobs = [];

        foreach ($records as $job) {
            if (is_object($job)) {
                $jobs[] = $this->normalizeJob($job, $list);
            }
        }

        return $jobs;
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeJob(object $job, string $list): array
    {
        $rawPayload = Value::field($job, 'payload');
        $payload = [];

        if (is_string($rawPayload)) {
            $decoded = json_decode($rawPayload, true);
            $payload = is_array($decoded) ? $decoded : [];
        } elseif (is_object($rawPayload)) {
            $decoded = json_decode((string) json_encode($rawPayload), true);
            $payload = is_array($decoded) ? $decoded : get_object_vars($rawPayload);
        } elseif (is_array($rawPayload)) {
            $payload = $rawPayload;
        }

        $exceptionValue = Value::field($job, 'exception');
        $exception = $exceptionValue !== null ? Value::string($exceptionValue) : null;

        if ($exception !== null && function_exists('mb_convert_encoding')) {
            $exception = mb_convert_encoding($exception, 'UTF-8');
        }

        $failedAt = self::timestampField($job, 'failed_at');
        $completedAt = self::timestampField($job, 'completed_at');
        $reservedAt = self::timestampField($job, 'reserved_at');
        $pushedAt = self::timestampField($payload, 'pushedAt');

        $runtime = null;

        if ($reservedAt !== null && $completedAt !== null) {
            $runtime = max(0.0, $completedAt - $reservedAt);
        } elseif ($reservedAt !== null && $failedAt !== null) {
            $runtime = max(0.0, $failedAt - $reservedAt);
        }

        $name = Value::field($job, 'name');
        $name = $name !== null ? Value::string($name) : Value::string($payload['displayName'] ?? 'Unknown');
        $context = Value::field($job, 'context');
        $delay = Value::field($job, 'delay');

        return [
            'id' => Value::string(Value::field($job, 'id')),
            'connection' => Value::string(Value::field($job, 'connection')),
            'queue' => Value::string(Value::field($job, 'queue')),
            'name' => $name,
            'status' => Value::string(Value::field($job, 'status'), $list),
            'payload' => $payload,
            'exception' => $exception,
            'context' => is_string($context) ? $context : null,
            'failed_at' => $failedAt,
            'completed_at' => $completedAt,
            'reserved_at' => $reservedAt,
            'pushed_at' => $pushedAt,
            'delay' => $delay !== null ? Value::float($delay) : null,
            'retried_by' => Value::field($job, 'retried_by'),
            'runtime' => $runtime,
            'attempts' => isset($payload['attempts']) ? Value::int($payload['attempts']) : null,
            'max_tries' => isset($payload['maxTries']) ? Value::int($payload['maxTries']) : null,
            'timeout' => isset($payload['timeout']) ? Value::int($payload['timeout']) : null,
        ];
    }

    private static function timestampField(mixed $target, string $key): ?float
    {
        $value = Value::field($target, $key);

        return $value !== null ? Value::float($value) : null;
    }

    private static function toTimestamp(mixed $value): ?float
    {
        if ($value instanceof \DateTimeInterface) {
            return (float) $value->getTimestamp();
        }

        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        if (is_string($value) && $value !== '') {
            if (is_numeric($value)) {
                return (float) $value;
            }

            $timestamp = strtotime($value);

            return $timestamp === false ? null : (float) $timestamp;
        }

        return null;
    }
}
