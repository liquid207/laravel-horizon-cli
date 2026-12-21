<?php

declare(strict_types=1);

namespace CyanRock\LaravelHorizonCli\Support;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

final class Payload
{
    public static function prettyData(mixed $data): mixed
    {
        if (! is_array($data)) {
            return $data;
        }

        $command = $data['command'] ?? null;

        if (! is_string($command) || $command === '' || str_contains($command, 'CallQueuedClosure')) {
            return $data;
        }

        $parsed = @unserialize($command, ['allowed_classes' => false]);

        if ($parsed === false && $command !== 'b:0;') {
            return $data;
        }

        return self::normalizeSerialized($parsed);
    }

    public static function batchId(mixed $prettyData): ?string
    {
        if (! is_array($prettyData)) {
            return null;
        }

        $value = $prettyData['batchId'] ?? null;

        if (is_string($value) && $value !== '') {
            return $value;
        }

        if (is_int($value)) {
            return (string) $value;
        }

        return null;
    }

    public static function delayedUntil(mixed $prettyData, mixed $pushedAt): ?string
    {
        if (! is_array($prettyData) || ! array_key_exists('delay', $prettyData)) {
            return null;
        }

        $delay = $prettyData['delay'];

        if ($delay === null || $delay === '' || $delay === false) {
            return null;
        }

        $pushed = Value::float($pushedAt);

        if ($pushed <= 0.0) {
            return null;
        }

        $localTimezone = new DateTimeZone(date_default_timezone_get());

        try {
            $base = (new DateTimeImmutable('@'.(int) $pushed))->setTimezone($localTimezone);

            if (is_array($delay)) {
                if (isset($delay['date']) && is_string($delay['date']) && $delay['date'] !== '') {
                    $timezoneName = isset($delay['timezone']) && is_string($delay['timezone']) && $delay['timezone'] !== ''
                        ? $delay['timezone']
                        : date_default_timezone_get();

                    return (new DateTimeImmutable($delay['date'], new DateTimeZone($timezoneName)))
                        ->setTimezone($localTimezone)
                        ->format('Y-m-d H:i:s');
                }

                $modifiers = [
                    'y' => 'years',
                    'm' => 'months',
                    'd' => 'days',
                    'h' => 'hours',
                    'i' => 'minutes',
                    's' => 'seconds',
                ];

                $target = $base;
                $hasInterval = false;

                foreach ($modifiers as $key => $modifier) {
                    if (isset($delay[$key]) && is_numeric($delay[$key])) {
                        $target = $target->modify('+'.((int) $delay[$key]).' '.$modifier);
                        $hasInterval = true;
                    }
                }

                return $hasInterval ? $target->format('Y-m-d H:i:s') : null;
            }

            if (is_numeric($delay)) {
                return $base->modify('+'.((int) $delay).' seconds')->format('Y-m-d H:i:s');
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    public static function isDelayed(mixed $prettyData, mixed $jobDelay = null): bool
    {
        if (is_array($prettyData)) {
            $delay = $prettyData['delay'] ?? null;

            if ($delay !== null && $delay !== '' && $delay !== false) {
                return true;
            }
        }

        return is_numeric($jobDelay) && (float) $jobDelay > 0.0;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    public static function tags(array $payload): array
    {
        $raw = $payload['tags'] ?? null;

        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : null;
        }

        if (! is_array($raw)) {
            return [];
        }

        $tags = [];

        foreach ($raw as $tag) {
            $name = Value::string($tag);

            if ($name !== '') {
                $tags[] = $name;
            }
        }

        return array_values(array_unique($tags));
    }

    private static function normalizeSerialized(mixed $value): mixed
    {
        if ($value instanceof \__PHP_Incomplete_Class) {
            $properties = (array) $value;
            unset($properties['__PHP_Incomplete_Class_Name']);

            $result = [];

            foreach ($properties as $key => $property) {
                $name = (string) $key;
                $position = strrpos($name, "\0");

                if ($position !== false) {
                    $name = substr($name, $position + 1);
                }

                $result[$name] = self::normalizeSerialized($property);
            }

            return $result;
        }

        if (is_array($value)) {
            $result = [];

            foreach ($value as $key => $item) {
                $result[$key] = self::normalizeSerialized($item);
            }

            return $result;
        }

        if ($value instanceof \stdClass) {
            $result = [];

            foreach (get_object_vars($value) as $key => $item) {
                $result[$key] = self::normalizeSerialized($item);
            }

            return $result;
        }

        return $value;
    }
}
