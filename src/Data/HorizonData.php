<?php

namespace Shuai\LaravelHorizonCli\Data;

use Illuminate\Bus\BatchRepository;
use Illuminate\Database\QueryException;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Horizon\Contracts\TagRepository;
use Laravel\Horizon\Contracts\WorkloadRepository;
use Laravel\Horizon\ProvisioningPlan;
use Laravel\Horizon\WaitTimeCalculator;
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
        $masters = collect($this->masters->all());
        $supervisors = collect($this->supervisors->all());

        $status = 'inactive';

        if ($masters->isNotEmpty()) {
            $status = $masters->every(fn ($master) => ($master->status ?? null) === 'paused') ? 'paused' : 'running';
        }

        $waitTimes = $this->waitTimes->calculate();
        $waitQueue = $waitTimes !== [] ? (string) array_key_first($waitTimes) : null;
        $waitSeconds = $waitQueue !== null ? (float) $waitTimes[$waitQueue] : null;

        return [
            'status' => $status,
            'masters_count' => $masters->count(),
            'supervisors_count' => $supervisors->count(),
            'failed_jobs' => (int) $this->jobs->countRecentlyFailed(),
            'jobs_per_minute' => (int) round((float) $this->metrics->jobsProcessedPerMinute()),
            'paused_masters' => $masters->filter(fn ($master) => ($master->status ?? null) === 'paused')->count(),
            'processes' => (int) $supervisors->sum(fn ($supervisor) => collect($supervisor->processes ?? [])->sum()),
            'recent_jobs' => (int) $this->jobs->countRecent(),
            'total_failed' => (int) $this->jobs->totalFailed(),
            'queue_with_max_runtime' => $this->metrics->queueWithMaximumRuntime() ?: '-',
            'queue_with_max_throughput' => $this->metrics->queueWithMaximumThroughput() ?: '-',
            'masters' => $masters
                ->sortBy('name')
                ->map(fn ($master) => [
                    'name' => (string) ($master->name ?? ''),
                    'environment' => (string) ($master->environment ?? config('app.env', 'local')),
                    'status' => (string) ($master->status ?? 'inactive'),
                    'pid' => isset($master->pid) ? (string) $master->pid : null,
                    'supervisors' => is_array($master->supervisors ?? null) ? count($master->supervisors) : 0,
                ])
                ->values()
                ->all(),
            'wait_queue' => $waitQueue,
            'wait_seconds' => $waitSeconds,
            'failed_period_minutes' => (int) config('horizon.trim.recent_failed', config('horizon.trim.failed', 0)),
            'recent_period_minutes' => (int) config('horizon.trim.recent', 0),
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
        $masters = collect($this->masters->all())->keyBy('name')->sortBy('name');
        $supervisors = collect($this->supervisors->all())->sortBy('name')->groupBy('master');
        $rows = [];

        foreach ($masters as $name => $master) {
            $name = (string) $name;
            $environment = (string) ($master->environment ?? config('horizon.env') ?? config('app.env', 'local'));
            $active = $supervisors->get($name) ?? collect();

            try {
                $plan = ProvisioningPlan::get($name)->plan[$environment] ?? [];
            } catch (Throwable) {
                $plan = [];
            }

            $inactive = collect(is_array($plan) ? $plan : [])->map(function ($value, $key) use ($name) {
                $options = is_array($value) ? $value : [];
                $queue = $options['queue'] ?? '';

                return (object) [
                    'name' => $name.':'.$key,
                    'master' => $name,
                    'status' => 'inactive',
                    'processes' => [],
                    'options' => [
                        'queue' => is_array($queue) ? implode(',', $queue) : $queue,
                        'balance' => $options['balance'] ?? null,
                    ],
                ];
            });

            $merged = $active->merge($inactive)->unique('name')->values();

            foreach ($merged as $supervisor) {
                $rows[] = [
                    'name' => (string) ($supervisor->name ?? ''),
                    'master' => (string) ($supervisor->master ?? $name),
                    'master_name' => $name,
                    'environment' => $environment,
                    'master_status' => (string) ($master->status ?? 'inactive'),
                    'master_pid' => isset($master->pid) ? (string) $master->pid : null,
                    'pid' => isset($supervisor->pid) ? (string) $supervisor->pid : null,
                    'status' => (string) ($supervisor->status ?? 'inactive'),
                    'processes' => is_array($supervisor->processes ?? null) ? $supervisor->processes : [],
                    'options' => is_array($supervisor->options ?? null) ? $supervisor->options : [],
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
            'jobs' => collect($records)
                ->map(fn ($job) => $this->normalizeJob($job, $type))
                ->values()
                ->all(),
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
                'failed_job_ids' => array_values(array_map('strval', $batch->failedJobIds)),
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
            $rows[] = [
                'name' => (string) $name,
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

        return array_values(array_map(fn ($snapshot) => [
            'time' => self::toTimestamp($snapshot->time ?? null),
            'throughput' => (int) ($snapshot->throughput ?? 0),
            'runtime_ms' => (float) ($snapshot->runtime ?? 0),
            'wait' => isset($snapshot->wait) ? (float) $snapshot->wait : null,
        ], $snapshots));
    }

    /**
     * @return list<array{tag: string, count: int}>
     */
    public function tags(): array
    {
        $tags = collect($this->tags->monitoring())
            ->map(fn ($tag) => [
                'tag' => (string) $tag,
                'count' => (int) $this->tags->count($tag) + (int) $this->tags->count('failed:'.$tag),
            ])
            ->sortBy('tag')
            ->values()
            ->all();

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
            : collect($this->jobs->getJobs($ids, 0))
                ->map(fn ($job) => $this->normalizeJob($job, 'tag'))
                ->values()
                ->all();

        return ['recent' => $recent, 'failed' => $failed, 'jobs' => $jobs];
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeJob(object $job, string $list): array
    {
        $rawPayload = $job->payload ?? null;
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

        $exception = isset($job->exception) ? (string) $job->exception : null;

        if ($exception !== null && function_exists('mb_convert_encoding')) {
            $exception = (string) mb_convert_encoding($exception, 'UTF-8');
        }

        $failedAt = isset($job->failed_at) ? (float) $job->failed_at : null;
        $completedAt = isset($job->completed_at) ? (float) $job->completed_at : null;
        $reservedAt = isset($job->reserved_at) ? (float) $job->reserved_at : null;
        $pushedAt = isset($payload['pushedAt']) ? (float) $payload['pushedAt'] : null;

        $runtime = null;

        if ($reservedAt !== null && $completedAt !== null) {
            $runtime = max(0.0, $completedAt - $reservedAt);
        } elseif ($reservedAt !== null && $failedAt !== null) {
            $runtime = max(0.0, $failedAt - $reservedAt);
        }

        return [
            'id' => (string) ($job->id ?? ''),
            'connection' => (string) ($job->connection ?? ''),
            'queue' => (string) ($job->queue ?? ''),
            'name' => (string) ($job->name ?? ($payload['displayName'] ?? 'Unknown')),
            'status' => (string) ($job->status ?? $list),
            'payload' => $payload,
            'exception' => $exception,
            'context' => is_string($job->context ?? null) ? $job->context : null,
            'failed_at' => $failedAt,
            'completed_at' => $completedAt,
            'reserved_at' => $reservedAt,
            'pushed_at' => $pushedAt,
            'delay' => isset($job->delay) ? (float) $job->delay : null,
            'retried_by' => $job->retried_by ?? null,
            'runtime' => $runtime,
            'attempts' => isset($payload['attempts']) ? (int) $payload['attempts'] : null,
            'max_tries' => isset($payload['maxTries']) ? (int) $payload['maxTries'] : null,
            'timeout' => isset($payload['timeout']) ? (int) $payload['timeout'] : null,
        ];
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
