<?php

declare(strict_types=1);

namespace StubbeDev\LaravelStoli\Items;

final readonly class BroadcastEvent
{
    /**
     * @param  class-string  $class
     * @param  list<string>|null  $channels
     */
    public function __construct(
        public string $class,
        public string $name,
        public DataType $payload,
        public ?array $channels,
    ) {}
}
