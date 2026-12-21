<?php

declare(strict_types=1);

namespace CyanRock\LaravelHorizonCli\Tui;

final readonly class Key
{
    public function __construct(
        public string $name,
        public string $text = '',
    ) {}

    public static function char(string $char): self
    {
        return new self('char', $char);
    }

    public static function named(string $name): self
    {
        return new self($name);
    }

    public function is(string $char): bool
    {
        return $this->name === 'char' && $this->text === $char;
    }
}
