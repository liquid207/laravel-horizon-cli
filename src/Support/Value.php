<?php

declare(strict_types=1);

namespace CyanRock\LaravelHorizonCli\Support;

final class Value
{
    public static function string(mixed $value, string $default = ''): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value) || is_bool($value)) {
            return (string) $value;
        }

        if ($value instanceof \Stringable) {
            return (string) $value;
        }

        return $default;
    }

    public static function int(mixed $value, int $default = 0): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            return (int) $value;
        }

        if (is_bool($value)) {
            return (int) $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }

        return $default;
    }

    public static function float(mixed $value, float $default = 0.0): float
    {
        if (is_float($value) || is_int($value)) {
            return (float) $value;
        }

        if (is_bool($value)) {
            return (float) $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return (float) $value;
        }

        return $default;
    }

    public static function field(mixed $target, string $key, mixed $default = null): mixed
    {
        if (is_array($target)) {
            return $target[$key] ?? $default;
        }

        if (is_object($target)) {
            $fields = get_object_vars($target);

            return $fields[$key] ?? $default;
        }

        return $default;
    }

    /**
     * @return array<string, mixed>
     */
    public static function assoc(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $result = [];

        foreach ($value as $key => $item) {
            $result[(string) $key] = $item;
        }

        return $result;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function rows(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $rows = [];

        foreach ($value as $row) {
            if (is_array($row)) {
                $rows[] = self::assoc($row);
            }
        }

        return $rows;
    }

    /**
     * @return list<object>
     */
    public static function objects(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $objects = [];

        foreach ($value as $item) {
            if (is_object($item)) {
                $objects[] = $item;
            }
        }

        return $objects;
    }

    public static function dash(mixed $value): string
    {
        $string = self::string($value);

        return $string === '' ? '-' : $string;
    }

    public static function sumInts(mixed $value): int
    {
        if (! is_array($value)) {
            return 0;
        }

        $sum = 0;

        foreach ($value as $item) {
            $sum += self::int($item);
        }

        return $sum;
    }
}
