<?php

declare(strict_types=1);

namespace StubbeDev\LaravelStoli\Items;

final readonly class Channel
{
    /**
     * @param  list<Parameter>  $parameters
     */
    public function __construct(
        public string $pattern,
        public ChannelType $type,
        public array $parameters = [],
    ) {}
}
