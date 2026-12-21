<?php

declare(strict_types=1);

namespace CyanRock\LaravelHorizonCli\Tui;

use CyanRock\LaravelHorizonCli\Support\Format;

final class Theme
{
    public static function titleBar(string $left, string $right, int $width): string
    {
        $left = Format::truncate($left, $width);
        $remaining = $width - mb_strwidth($left, 'UTF-8');
        $right = $remaining > 0 ? Format::truncate($right, $remaining) : '';
        $gap = max(0, $width - mb_strwidth($left, 'UTF-8') - mb_strwidth($right, 'UTF-8'));

        $plain = $left.str_repeat(' ', $gap).$right;

        return Ansi::style($plain, foreground: 231, background: 24, bold: true);
    }

    public static function tab(string $label): string
    {
        return Ansi::style(' '.$label.' ', foreground: 252);
    }

    public static function tabActive(string $label): string
    {
        return Ansi::style(' '.$label.' ', foreground: 16, background: 39, bold: true);
    }

    public static function section(string $label): string
    {
        return Ansi::style(' '.$label, foreground: 51, bold: true);
    }

    public static function tableHeader(string $text): string
    {
        return Ansi::style($text, foreground: 51, bold: true);
    }

    public static function selectedRow(string $plainLine, int $width): string
    {
        return Ansi::style(Format::pad($plainLine, $width), foreground: 231, background: 25, bold: true);
    }

    public static function statusColor(string $status): int
    {
        return match (strtolower($status)) {
            'running', 'completed', 'active' => 42,
            'paused', 'pending', 'reserved', 'delayed' => 214,
            'failed' => 203,
            'silenced', 'inactive' => 244,
            default => 250,
        };
    }

    public static function muted(string $text): string
    {
        return Ansi::style($text, foreground: 244);
    }

    public static function info(string $text): string
    {
        return Ansi::style($text, foreground: 39);
    }

    public static function success(string $text): string
    {
        return Ansi::style($text, foreground: 42);
    }

    public static function warning(string $text): string
    {
        return Ansi::style($text, foreground: 214);
    }

    public static function error(string $text): string
    {
        return Ansi::style($text, foreground: 203);
    }

    public static function accent(string $text): string
    {
        return Ansi::style($text, foreground: 39, bold: true);
    }

    public static function keyHint(string $key, string $description): string
    {
        return Ansi::style('<'.$key.'>', foreground: 39, bold: true).' '.Ansi::style($description, foreground: 250);
    }

    public static function flash(string $type, string $message): string
    {
        return match ($type) {
            'success' => Ansi::style(' OK ', foreground: 16, background: 42, bold: true).' '.Ansi::style($message, foreground: 42),
            'error' => Ansi::style(' ERR ', foreground: 231, background: 203, bold: true).' '.Ansi::style($message, foreground: 203),
            'warning' => Ansi::style(' WARN ', foreground: 16, background: 214, bold: true).' '.Ansi::style($message, foreground: 214),
            default => Ansi::style(' INFO ', foreground: 16, background: 39, bold: true).' '.Ansi::style($message, foreground: 39),
        };
    }

    public static function prompt(string $prompt, string $value): string
    {
        return Ansi::style($prompt, foreground: 39, bold: true).$value.self::cursor();
    }

    public static function cursor(): string
    {
        return Ansi::noColor() ? '_' : "\033[7m \033[0m";
    }
}
