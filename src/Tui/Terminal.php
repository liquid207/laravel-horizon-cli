<?php

declare(strict_types=1);

namespace CyanRock\LaravelHorizonCli\Tui;

final class Terminal
{
    private string $originalMode = '';

    private bool $active = false;

    public function isInteractive(): bool
    {
        return defined('STDIN')
            && defined('STDOUT')
            && @stream_isatty(STDIN)
            && @stream_isatty(STDOUT);
    }

    public function enter(): void
    {
        if ($this->active) {
            return;
        }

        $mode = @shell_exec('stty -g < /dev/tty 2>/dev/null');
        $this->originalMode = is_string($mode) ? trim($mode) : '';

        @shell_exec('stty -icanon -echo -isig -ixon -ixoff min 1 time 0 < /dev/tty 2>/dev/null');

        if (defined('STDIN')) {
            @stream_set_blocking(STDIN, false);
        }

        $this->write("\033[?1049h\033[?25l\033[2J\033[H");
        $this->active = true;
    }

    public function restore(): void
    {
        if (! $this->active) {
            return;
        }

        $this->write("\033[0m\033[?25h\033[?1049l");

        if ($this->originalMode !== '') {
            @shell_exec('stty '.escapeshellarg($this->originalMode).' < /dev/tty 2>/dev/null');
        }

        if (defined('STDIN')) {
            @stream_set_blocking(STDIN, true);
        }

        $this->active = false;
    }

    /**
     * @return array{int, int}
     */
    public function size(): array
    {
        $output = @shell_exec('stty size < /dev/tty 2>/dev/null');

        if (is_string($output) && preg_match('/^(\d+)\s+(\d+)/', trim($output), $matches) === 1) {
            return [max(5, (int) $matches[1]), max(20, (int) $matches[2])];
        }

        $rows = (int) (getenv('LINES') ?: 0);
        $columns = (int) (getenv('COLUMNS') ?: 0);

        if ($rows > 0 && $columns > 0) {
            return [max(5, $rows), max(20, $columns)];
        }

        return [40, 120];
    }

    public function read(float $timeout): string
    {
        $read = [STDIN];
        $write = null;
        $except = null;

        $seconds = max(0, (int) floor($timeout));
        $microseconds = max(0, (int) round(($timeout - $seconds) * 1_000_000));

        $ready = @stream_select($read, $write, $except, $seconds, $microseconds);

        if ($ready === false || $ready === 0) {
            return '';
        }

        $data = @fread(STDIN, 8192);

        return is_string($data) ? $data : '';
    }

    public function write(string $data): void
    {
        @fwrite(STDOUT, $data);
        @fflush(STDOUT);
    }
}
