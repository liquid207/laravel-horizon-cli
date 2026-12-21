<?php

declare(strict_types=1);

namespace CyanRock\LaravelHorizonCli\Tui;

final class Renderer
{
    /**
     * @var list<string>
     */
    private array $previous = [];

    /**
     * @var array{int, int}|null
     */
    private ?array $size = null;

    /**
     * @param  list<string>  $lines
     */
    public function render(array $lines, int $height, int $width): string
    {
        if ($height <= 0 || $width <= 0) {
            return '';
        }

        $lines = array_slice($lines, 0, $height);

        while (count($lines) < $height) {
            $lines[] = '';
        }

        $lines = array_map(fn (string $line) => Ansi::truncate($line, $width), $lines);

        $fullRepaint = $this->size !== [$height, $width] || $this->previous === [];
        $output = $fullRepaint ? "\033[2J" : '';

        foreach ($lines as $index => $line) {
            if (! $fullRepaint && ($this->previous[$index] ?? null) === $line) {
                continue;
            }

            $output .= "\033[".($index + 1).';1H'.$line."\033[0m\033[K";
        }

        $this->previous = $lines;
        $this->size = [$height, $width];

        return $output;
    }

    public function reset(): void
    {
        $this->previous = [];
        $this->size = null;
    }
}
