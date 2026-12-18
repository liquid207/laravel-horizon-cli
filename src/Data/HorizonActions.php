<?php

declare(strict_types=1);

namespace Shuai\LaravelHorizonCli\Data;

use Illuminate\Contracts\Bus\Dispatcher;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Horizon\Jobs\RetryFailedJob;
use RuntimeException;
use Shuai\LaravelHorizonCli\Support\Value;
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
