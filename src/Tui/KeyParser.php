<?php

declare(strict_types=1);

namespace CyanRock\LaravelHorizonCli\Tui;

final class KeyParser
{
    private const ESCAPE_MAP = [
        '[A' => 'up',
        '[B' => 'down',
        '[C' => 'right',
        '[D' => 'left',
        '[H' => 'home',
        '[F' => 'end',
        '[Z' => 'shift+tab',
        '[1~' => 'home',
        '[4~' => 'end',
        '[5~' => 'pgup',
        '[6~' => 'pgdn',
        '[7~' => 'home',
        '[8~' => 'end',
        '[3~' => 'delete',
        'OA' => 'up',
        'OB' => 'down',
        'OC' => 'right',
        'OD' => 'left',
        'OH' => 'home',
        'OF' => 'end',
    ];

    private const CONTROL_MAP = [
        0x0D => 'enter',
        0x0A => 'enter',
        0x09 => 'tab',
        0x7F => 'backspace',
        0x08 => 'backspace',
        0x03 => 'ctrl+c',
        0x15 => 'ctrl+u',
        0x04 => 'ctrl+d',
        0x0C => 'ctrl+l',
    ];

    private string $buffer = '';

    /**
     * @return list<Key>
     */
    public function feed(string $bytes): array
    {
        $this->buffer .= $bytes;

        return $this->parse(false);
    }

    /**
     * @return list<Key>
     */
    public function flush(): array
    {
        if ($this->buffer === '') {
            return [];
        }

        if ($this->buffer === "\x1b") {
            $this->buffer = '';

            return [Key::named('esc')];
        }

        return $this->parse(true);
    }

    public function hasPending(): bool
    {
        return $this->buffer !== '';
    }

    /**
     * @return list<Key>
     */
    private function parse(bool $forceFlush): array
    {
        $keys = [];

        while ($this->buffer !== '') {
            $first = ord($this->buffer[0]);

            if ($first === 0x1B) {
                $result = $this->parseEscape($forceFlush);

                if ($result === null) {
                    break;
                }

                if ($result !== false) {
                    $keys[] = $result;
                }

                continue;
            }

            if (isset(self::CONTROL_MAP[$first])) {
                $keys[] = Key::named(self::CONTROL_MAP[$first]);
                $this->buffer = substr($this->buffer, 1);

                continue;
            }

            if ($first < 0x20) {
                $this->buffer = substr($this->buffer, 1);

                continue;
            }

            if ($first < 0x80) {
                $keys[] = Key::char($this->buffer[0]);
                $this->buffer = substr($this->buffer, 1);

                continue;
            }

            $expectedLength = match (true) {
                $first >= 0xF0 && $first <= 0xF7 => 4,
                $first >= 0xE0 && $first <= 0xEF => 3,
                $first >= 0xC0 && $first <= 0xDF => 2,
                default => 1,
            };

            if (strlen($this->buffer) < $expectedLength) {
                if (! $forceFlush) {
                    break;
                }

                $keys[] = Key::char($this->buffer[0]);
                $this->buffer = substr($this->buffer, 1);

                continue;
            }

            $char = substr($this->buffer, 0, $expectedLength);
            $keys[] = Key::char($char);
            $this->buffer = substr($this->buffer, $expectedLength);
        }

        return $keys;
    }

    private function parseEscape(bool $forceFlush): Key|false|null
    {
        $length = strlen($this->buffer);

        if ($length === 1) {
            if (! $forceFlush) {
                return null;
            }

            $this->buffer = '';

            return Key::named('esc');
        }

        $second = $this->buffer[1];

        if ($second !== '[' && $second !== 'O') {
            $this->buffer = substr($this->buffer, 1);

            return Key::named('esc');
        }

        $finalIndex = null;

        for ($i = 2; $i < $length; $i++) {
            $byte = ord($this->buffer[$i]);

            if (($byte >= 0x40 && $byte <= 0x5A) || ($byte >= 0x61 && $byte <= 0x7A) || $byte === 0x7E) {
                $finalIndex = $i;

                break;
            }
        }

        if ($finalIndex === null) {
            if (! $forceFlush) {
                return null;
            }

            $this->buffer = '';

            return Key::named('esc');
        }

        $sequence = substr($this->buffer, 1, $finalIndex);
        $this->buffer = substr($this->buffer, $finalIndex + 1);

        if (! isset(self::ESCAPE_MAP[$sequence])) {
            return false;
        }

        return Key::named(self::ESCAPE_MAP[$sequence]);
    }
}
