<?php

declare(strict_types=1);

namespace CyanRock\LaravelHorizonCli\Tui;

final class Ansi
{
    public static function noColor(): bool
    {
        return getenv('NO_COLOR') !== false || getenv('TERM') === 'dumb';
    }

    public static function strip(string $text): string
    {
        $stripped = preg_replace('/\x1b\[[0-9;?]*[ -\/]*[@-~]/', '', $text);

        return $stripped ?? $text;
    }

    public static function width(string $text): int
    {
        return mb_strwidth(self::strip($text), 'UTF-8');
    }

    public static function truncate(string $text, int $width): string
    {
        if ($width <= 0) {
            return '';
        }

        if (self::width($text) <= $width) {
            return $text;
        }

        $tokens = preg_split('/(\x1b\[[0-9;?]*[ -\/]*[@-~])/', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
        $result = '';
        $used = 0;
        $hasStyle = false;

        foreach ($tokens as $token) {
            if ($token[0] === "\x1b") {
                $result .= $token;
                $hasStyle = true;

                continue;
            }

            foreach (mb_str_split($token, 1, 'UTF-8') as $char) {
                $charWidth = mb_strwidth($char, 'UTF-8');

                if ($used + $charWidth > $width - 1) {
                    $result .= '…';
                    break 2;
                }

                $result .= $char;
                $used += $charWidth;
            }
        }

        return $result.($hasStyle ? "\033[0m" : '');
    }

    public static function pad(string $text, int $width): string
    {
        if ($width <= 0) {
            return '';
        }

        $text = self::truncate($text, $width);
        $remaining = $width - self::width($text);

        return $remaining > 0 ? $text.str_repeat(' ', $remaining) : $text;
    }

    public static function style(
        string $text,
        ?int $foreground = null,
        ?int $background = null,
        bool $bold = false,
        bool $dim = false,
        bool $reverse = false,
    ): string {
        if (self::noColor()) {
            return self::strip($text);
        }

        $codes = [];

        if ($bold) {
            $codes[] = '1';
        }

        if ($dim) {
            $codes[] = '2';
        }

        if ($reverse) {
            $codes[] = '7';
        }

        if ($foreground !== null) {
            $codes[] = '38;5;'.$foreground;
        }

        if ($background !== null) {
            $codes[] = '48;5;'.$background;
        }

        if ($codes === []) {
            return $text;
        }

        return "\033[".implode(';', $codes).'m'.$text."\033[0m";
    }
}
