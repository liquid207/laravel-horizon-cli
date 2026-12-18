<?php

declare(strict_types=1);

namespace Shuai\LaravelHorizonCli\Commands;

use Illuminate\Console\Command;
use Shuai\LaravelHorizonCli\Data\HorizonActions;
use Shuai\LaravelHorizonCli\Data\HorizonData;
use Shuai\LaravelHorizonCli\Tui\Ansi;
use Shuai\LaravelHorizonCli\Tui\Application;
use Shuai\LaravelHorizonCli\Tui\KeyParser;
use Shuai\LaravelHorizonCli\Tui\Renderer;
use Shuai\LaravelHorizonCli\Tui\Terminal;
use Symfony\Component\Console\Output\OutputInterface;

final class HorizonCliCommand extends Command
{
    protected $signature = 'horizon:cli
        {--interval= : Refresh interval in seconds}
        {--once : Print a one-off plain-text overview and exit}';

    protected $description = 'k9s-style terminal UI for Laravel Horizon';

    public function handle(HorizonData $data, HorizonActions $actions): int
    {
        $interval = $this->resolveInterval();
        $application = new Application($data, $actions, $interval);
        $terminal = new Terminal;

        if ($this->option('once') || ! $terminal->isInteractive()) {
            $this->renderOnce($application);

            return self::SUCCESS;
        }

        $renderer = new Renderer;
        $parser = new KeyParser;
        $application->boot();

        $terminal->enter();

        try {
            $nextRefresh = microtime(true) + $application->refreshInterval();

            while (! $application->shouldQuit()) {
                [$rows, $columns] = $terminal->size();
                $lines = $application->render($columns, $rows);
                $terminal->write($renderer->render($lines, $rows, $columns));

                $wait = max(0.0, $nextRefresh - microtime(true));

                if ($parser->hasPending()) {
                    $wait = 0.03;
                }

                $input = $terminal->read($wait);

                if ($input !== '') {
                    foreach ($parser->feed($input) as $key) {
                        $application->handleKey($key);

                        if ($application->shouldQuit()) {
                            break;
                        }
                    }
                } elseif ($parser->hasPending()) {
                    foreach ($parser->flush() as $key) {
                        $application->handleKey($key);

                        if ($application->shouldQuit()) {
                            break;
                        }
                    }
                }

                $now = microtime(true);

                if ($now >= $nextRefresh) {
                    $application->refresh();
                    $nextRefresh = $now + $application->refreshInterval();
                }
            }
        } finally {
            $terminal->restore();
        }

        return self::SUCCESS;
    }

    private function resolveInterval(): int
    {
        $option = $this->option('interval');

        if (is_numeric($option) && (int) $option >= 1) {
            return (int) $option;
        }

        $configured = config('horizon-cli.refresh_interval', 5);

        return max(1, is_numeric($configured) ? (int) $configured : 5);
    }

    private function renderOnce(Application $application): void
    {
        $application->boot();
        $lines = $application->render(120, 500);

        if (count($lines) >= 4) {
            $body = array_slice($lines, 2, -2);

            while ($body !== [] && trim(Ansi::strip((string) end($body))) === '') {
                array_pop($body);
            }

            $lines = [
                ...array_slice($lines, 0, 2),
                ...$body,
                ...array_slice($lines, -2),
            ];
        }

        $lines = array_map(fn (string $line) => rtrim(Ansi::strip($line)), $lines);

        while ($lines !== [] && end($lines) === '') {
            array_pop($lines);
        }

        foreach ($lines as $line) {
            $this->output->writeln($line, OutputInterface::OUTPUT_RAW);
        }
    }
}
