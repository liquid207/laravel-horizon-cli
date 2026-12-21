<?php

declare(strict_types=1);

namespace CyanRock\LaravelHorizonCli\Data;

use CyanRock\LaravelHorizonCli\Support\Payload;
use CyanRock\LaravelHorizonCli\Support\Value;
use DateTimeInterface;
use Illuminate\Bus\Batch;
use Illuminate\Bus\BatchRepository;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Horizon\Contracts\TagRepository;
use Laravel\Horizon\Contracts\WorkloadRepository;
use Laravel\Horizon\ProvisioningPlan;
use Laravel\Horizon\WaitTimeCalculator;
use RuntimeException;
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
     * @return array<string, mixed>
     */
    public function dashboard(): array
    {
        $overview = $this->overview();
        $groups = [];

        foreach ($this->supervisors() as $supervisor) {
            $masterName = Value::string($supervisor['master_name'] ?? '');

            if ($masterName === '') {
                continue;
            }

            $groups[$masterName][] = $supervisor;
        }

        $cards = [];
        $masters = isset($overview['masters']) && is_array($overview['masters']) ? $overview['masters'] : [];

        foreach ($masters as $master) {
            if (! is_array($master)) {
                continue;
            }

            $card = Value::assoc($master);
            $name = Value::string($card['name'] ?? '');
            $card['supervisor_rows'] = $groups[$name] ?? [];
            $cards[] = $card;
        }

        return [
            'stats' => $overview,
            'workload' => $this->queues(),
            'masters' => $cards,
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

        usort($rows, fn (array $left, array $right): int => $left['name'] <=> $right['name']);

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
    public function jobs(string $type, int $startingAt = -1): array
    {
        $afterIndex = $startingAt >= 0 ? (string) $startingAt : null;

        [$records, $total] = match ($type) {
            'pending' => [$this->jobs->getPending($afterIndex), $this->jobs->countPending()],
            'recent' => [$this->jobs->getRecent($afterIndex), $this->jobs->countRecent()],
            'completed' => [$this->jobs->getCompleted($afterIndex), $this->jobs->countCompleted()],
            'silenced' => [$this->jobs->getSilenced($afterIndex), $this->jobs->countSilenced()],
            'failed' => [$this->jobs->getFailed($afterIndex), $this->jobs->countFailed()],
            default => [collect(), 0],
        };

        return [
            'type' => $type,
            'total' => (int) $total,
            'jobs' => $this->normalizeJobs($records, $type),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function failedJobs(string $tag = '', int $startingAt = -1): array
    {
        $tag = trim($tag);

        if ($tag === '') {
            return $this->jobs('failed', $startingAt);
        }

        $ids = $this->tags->paginate('failed:'.$tag, $startingAt + 1, 50);
        $records = $ids === []
            ? collect()
            : $this->jobs->getJobs($ids, max(0, $startingAt));

        return [
            'type' => 'failed',
            'tag' => $tag,
            'total' => (int) $this->tags->count('failed:'.$tag),
            'jobs' => $this->normalizeJobs($records, 'failed'),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function job(string $id): ?array
    {
        foreach ($this->jobs->getJobs([$id])->all() as $record) {
            if (is_object($record)) {
                return $this->normalizeJob($record, 'job');
            }
        }

        return null;
    }

    /**
     * @return array{batches: list<array<string, mixed>>, error: string|null}
     */
    public function batches(?string $query = null, ?string $beforeId = null): array
    {
        $query = $query !== null ? trim($query) : '';
        $beforeId = $beforeId !== null && $beforeId !== '' ? $beforeId : null;

        try {
            $repository = app(BatchRepository::class);

            if ($query === '') {
                $records = $repository->get(50, $beforeId);
            } else {
                $like = str_replace(['%', '_'], ['\\%', '\\_'], $query);
                $database = config('queue.batching.database');
                $table = config('queue.batching.table', 'job_batches');

                $builder = DB::connection(is_string($database) && $database !== '' ? $database : null)
                    ->table(is_string($table) && $table !== '' ? $table : 'job_batches')
                    ->where(function (QueryBuilder $where) use ($like): void {
                        $where->where('name', 'like', '%'.$like.'%')
                            ->orWhere('id', 'like', '%'.$like.'%');
                    })
                    ->orderByDesc('id')
                    ->limit(50);

                if ($beforeId !== null) {
                    $builder->where('id', '<', $beforeId);
                }

                $ids = $builder->pluck('id');
                $records = [];

                foreach ($ids as $id) {
                    $batch = $repository->find(Value::string($id));

                    if ($batch instanceof Batch) {
                        $records[] = $batch;
                    }
                }
            }

            $rows = [];

            foreach ($records as $batch) {
                $rows[] = $this->normalizeBatch($batch);
            }

            return ['batches' => $rows, 'error' => null];
        } catch (QueryException $exception) {
            return ['batches' => [], 'error' => 'Batches table is not available: '.$exception->getMessage()];
        } catch (Throwable $exception) {
            return ['batches' => [], 'error' => $exception->getMessage()];
        }
    }

    /**
     * @return array{batch: array<string, mixed>, failed_jobs: list<array<string, mixed>>}
     */
    public function batchDetail(string $id): array
    {
        $batch = app(BatchRepository::class)->find($id);

        if (! $batch instanceof Batch) {
            throw new RuntimeException("Batch not found: {$id}");
        }

        $failedIds = $batch->failedJobIds;
        $ids = array_values(array_map(fn (mixed $failedId): string => Value::string($failedId), $failedIds));
        $records = $ids === [] ? collect() : $this->jobs->getJobs($ids);

        return [
            'batch' => $this->normalizeBatch($batch),
            'failed_jobs' => $this->normalizeJobs($records, 'failed'),
        ];
    }

    /**
     * @return array{kind: string, rows: list<array<string, mixed>>}
     */
    public function metrics(string $kind): array
    {
        $names = $kind === 'queues' ? $this->metrics->measuredQueues() : $this->metrics->measuredJobs();
        $rows = [];

        foreach ($names as $name) {
            $rows[] = ['name' => Value::string($name)];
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
                'runtime' => round(Value::float(Value::field($snapshot, 'runtime')) / 1000, 3),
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
     * @return array<string, mixed>
     */
    public function tagDetail(string $tag, string $type = 'recent', int $startingAt = 0, int $limit = 50): array
    {
        $type = $type === 'failed' ? 'failed' : 'recent';
        $recent = (int) $this->tags->count($tag);
        $failed = (int) $this->tags->count('failed:'.$tag);
        $lookup = $type === 'failed' ? 'failed:'.$tag : $tag;
        $total = $type === 'failed' ? $failed : $recent;
        $startingAt = max(0, $startingAt);
        $limit = max(1, $limit);
        $ids = $this->tags->paginate($lookup, $startingAt, $limit);
        $records = $ids === []
            ? collect()
            : $this->jobs->getJobs($ids, $startingAt);

        return [
            'tag' => $tag,
            'type' => $type,
            'recent_count' => $recent,
            'failed_count' => $failed,
            'total' => $total,
            'starting_at' => $startingAt,
            'limit' => $limit,
            'jobs' => $this->normalizeJobs($records, $type === 'failed' ? 'failed' : 'recent'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeBatch(Batch $batch): array
    {
        $failedIds = $batch->failedJobIds;
        $options = $batch->options;

        return [
            'id' => (string) $batch->id,
            'name' => (string) $batch->name,
            'total_jobs' => (int) $batch->totalJobs,
            'pending_jobs' => (int) $batch->pendingJobs,
            'failed_jobs' => (int) $batch->failedJobs,
            'failed_job_ids' => array_values(array_map(fn (mixed $id): string => Value::string($id), $failedIds)),
            'processed_jobs' => (int) $batch->processedJobs(),
            'progress' => (int) round((float) $batch->progress()),
            'created_at' => self::toTimestamp($batch->createdAt),
            'cancelled_at' => self::toTimestamp($batch->cancelledAt),
            'finished_at' => self::toTimestamp($batch->finishedAt),
            'options' => Value::assoc($options),
        ];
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
        $payload = $this->decodePayload(Value::field($job, 'payload'));
        $exceptionValue = Value::field($job, 'exception');
        $exception = $exceptionValue !== null ? Value::string($exceptionValue) : null;

        if ($exception !== null && function_exists('mb_convert_encoding')) {
            $exception = mb_convert_encoding($exception, 'UTF-8');
        }

        $failedAt = self::timestampField($job, 'failed_at');
        $completedAt = self::timestampField($job, 'completed_at');
        $reservedAt = self::timestampField($job, 'reserved_at');
        $pushedAt = isset($payload['pushedAt']) ? self::toTimestamp($payload['pushedAt']) : null;
        $runtime = null;

        if ($reservedAt !== null && $completedAt !== null) {
            $runtime = max(0.0, $completedAt - $reservedAt);
        } elseif ($reservedAt !== null && $failedAt !== null) {
            $runtime = max(0.0, $failedAt - $reservedAt);
        }

        $name = Value::field($job, 'name');
        $name = $name !== null ? Value::string($name) : Value::string($payload['displayName'] ?? 'Unknown');
        $delayValue = Value::field($job, 'delay');
        $delay = $delayValue !== null ? Value::float($delayValue) : null;
        $data = Payload::prettyData($payload['data'] ?? []);
        $delayedUntil = Payload::delayedUntil($data, $pushedAt);
        $retryOf = $payload['retry_of'] ?? null;
        $retryOf = is_scalar($retryOf) && Value::string($retryOf) !== '' ? Value::string($retryOf) : null;

        return [
            'id' => Value::string(Value::field($job, 'id')),
            'connection' => Value::string(Value::field($job, 'connection')),
            'queue' => Value::string(Value::field($job, 'queue')),
            'name' => $name,
            'status' => Value::string(Value::field($job, 'status'), $list),
            'payload' => $payload,
            'data' => $data,
            'tags' => Payload::tags($payload),
            'retry_of' => $retryOf,
            'batch_id' => Payload::batchId($data),
            'delayed' => Payload::isDelayed($data, $delay),
            'delayed_until' => $delayedUntil,
            'exception' => $exception,
            'context' => $this->decodeContext(Value::field($job, 'context')),
            'failed_at' => $failedAt,
            'completed_at' => $completedAt,
            'reserved_at' => $reservedAt,
            'pushed_at' => $pushedAt,
            'delay' => $delay,
            'retried_by' => $this->normalizeRetries(Value::field($job, 'retried_by')),
            'runtime' => $runtime,
            'attempts' => isset($payload['attempts']) ? Value::int($payload['attempts']) : null,
            'max_tries' => isset($payload['maxTries']) ? Value::int($payload['maxTries']) : null,
            'timeout' => isset($payload['timeout']) ? Value::int($payload['timeout']) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function decodePayload(mixed $rawPayload): array
    {
        if (is_string($rawPayload)) {
            $decoded = json_decode($rawPayload, true);

            return Value::assoc($decoded);
        }

        if (is_array($rawPayload)) {
            return Value::assoc($rawPayload);
        }

        if (is_object($rawPayload)) {
            $decoded = json_decode((string) json_encode($rawPayload), true);

            return is_array($decoded) ? Value::assoc($decoded) : Value::assoc(get_object_vars($rawPayload));
        }

        return [];
    }

    private function decodeContext(mixed $context): mixed
    {
        if ($context === null || $context === '') {
            return null;
        }

        if (is_string($context)) {
            $decoded = json_decode($context, true);

            return json_last_error() === JSON_ERROR_NONE ? $decoded : $context;
        }

        if (is_object($context)) {
            $decoded = json_decode((string) json_encode($context), true);

            return $decoded ?? $context;
        }

        return $context;
    }

    /**
     * @return list<array{id: string, status: string, retried_at: float|null}>
     */
    private function normalizeRetries(mixed $raw): array
    {
        if (is_string($raw) && $raw !== '') {
            $raw = json_decode($raw, true);
        } elseif (is_object($raw)) {
            $raw = json_decode((string) json_encode($raw), true);
        }

        if (! is_array($raw)) {
            return [];
        }

        $retries = [];

        foreach ($raw as $retry) {
            if (! is_array($retry)) {
                continue;
            }

            $id = Value::string($retry['id'] ?? '');

            if ($id === '') {
                continue;
            }

            $retriedAt = isset($retry['retried_at']) ? self::toTimestamp($retry['retried_at']) : null;

            $retries[] = [
                'id' => $id,
                'status' => Value::string($retry['status'] ?? 'pending', 'pending'),
                'retried_at' => $retriedAt,
            ];
        }

        usort($retries, fn (array $left, array $right): int => ($right['retried_at'] ?? 0.0) <=> ($left['retried_at'] ?? 0.0));

        return $retries;
    }

    private static function timestampField(mixed $target, string $key): ?float
    {
        $value = Value::field($target, $key);

        return $value !== null ? Value::float($value) : null;
    }

    private static function toTimestamp(mixed $value): ?float
    {
        if ($value instanceof DateTimeInterface) {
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
