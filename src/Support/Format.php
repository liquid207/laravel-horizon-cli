<?php

declare(strict_types=1);

namespace CyanRock\LaravelHorizonCli\Support;

final class Format
{
    public static function truncate(string $text, int $width): string
    {
        if ($width <= 0) {
            return '';
        }

        if (mb_strwidth($text, 'UTF-8') <= $width) {
            return $text;
        }

        $result = '';
        $used = 0;

        foreach (mb_str_split($text, 1, 'UTF-8') as $char) {
            $charWidth = mb_strwidth($char, 'UTF-8');

            if ($used + $charWidth > $width - 1) {
                break;
            }

            $result .= $char;
            $used += $charWidth;
        }

        return $result.'…';
    }

    public static function pad(string $text, int $width): string
    {
        if ($width <= 0) {
            return '';
        }

        $text = self::truncate($text, $width);
        $remaining = $width - mb_strwidth($text, 'UTF-8');

        return $remaining > 0 ? $text.str_repeat(' ', $remaining) : $text;
    }

    /**
     * @return list<string>
     */
    public static function wrap(string $text, int $width): array
    {
        $width = max(1, $width);
        $lines = [];

        $normalized = str_replace(["\r\n", "\r"], "\n", $text);

        foreach (explode("\n", $normalized) as $paragraph) {
            if ($paragraph === '') {
                $lines[] = '';

                continue;
            }

            $current = '';
            $used = 0;

            foreach (mb_str_split($paragraph, 1, 'UTF-8') as $char) {
                $charWidth = mb_strwidth($char, 'UTF-8');

                if ($used > 0 && $used + $charWidth > $width) {
                    $lines[] = $current;
                    $current = '';
                    $used = 0;
                }

                $current .= $char;
                $used += $charWidth;
            }

            $lines[] = $current;
        }

        return $lines;
    }

    public static function duration(?float $seconds): string
    {
        if ($seconds === null) {
            return '-';
        }

        return self::formatSeconds(max(0.0, $seconds));
    }

    public static function seconds(?float $seconds): string
    {
        if ($seconds === null) {
            return '-';
        }

        return number_format(max(0.0, $seconds), 2, '.', '').'s';
    }

    public static function milliseconds(?float $milliseconds): string
    {
        if ($milliseconds === null) {
            return '-';
        }

        return self::formatSeconds(max(0.0, $milliseconds / 1000));
    }

    private static function formatSeconds(float $seconds): string
    {
        if ($seconds < 1.0) {
            $milliseconds = (int) round($seconds * 1000);

            if ($milliseconds < 1000) {
                return $milliseconds.'ms';
            }
        }

        if ($seconds < 60) {
            $formatted = number_format($seconds, 1, '.', '');

            return rtrim(rtrim($formatted, '0'), '.').'s';
        }

        $total = (int) floor($seconds);

        if ($total < 3600) {
            $minutes = intdiv($total, 60);
            $remainingSeconds = $total % 60;

            return $remainingSeconds > 0 ? "{$minutes}m {$remainingSeconds}s" : "{$minutes}m";
        }

        if ($total < 86400) {
            $hours = intdiv($total, 3600);
            $minutes = intdiv($total % 3600, 60);

            return $minutes > 0 ? "{$hours}h {$minutes}m" : "{$hours}h";
        }

        $days = intdiv($total, 86400);
        $hours = intdiv($total % 86400, 3600);

        return $hours > 0 ? "{$days}d {$hours}h" : "{$days}d";
    }

    public static function age(?float $timestamp, float $now): string
    {
        if ($timestamp === null || $timestamp <= 0) {
            return '-';
        }

        $difference = max(0.0, $now - $timestamp);

        if ($difference < 1) {
            return '<1s';
        }

        if ($difference < 60) {
            return (int) floor($difference).'s';
        }

        if ($difference < 3600) {
            return intdiv((int) $difference, 60).'m';
        }

        if ($difference < 86400) {
            return intdiv((int) $difference, 3600).'h';
        }

        return intdiv((int) $difference, 86400).'d';
    }

    public static function date(?float $timestamp): string
    {
        if ($timestamp === null || $timestamp <= 0) {
            return '-';
        }

        return date('Y-m-d H:i:s', (int) $timestamp);
    }

    public static function time(?float $timestamp): string
    {
        if ($timestamp === null || $timestamp <= 0) {
            return '-';
        }

        return date('H:i:s', (int) $timestamp);
    }

    public static function shortClass(string $class): string
    {
        $class = ltrim($class, '\\');
        $position = strrpos($class, '\\');

        return $position === false ? $class : substr($class, $position + 1);
    }

    public static function shortId(string $id): string
    {
        return strlen($id) > 8 ? substr($id, 0, 8) : $id;
    }

    public static function json(mixed $value): string
    {
        $encoded = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $encoded === false ? '' : $encoded;
    }
}
