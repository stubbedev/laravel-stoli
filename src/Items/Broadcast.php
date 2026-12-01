<?php

declare(strict_types=1);

namespace StubbeDev\LaravelStoli\Items;

final readonly class Broadcast
{
    /**
     * @param  list<Channel>  $channels
     * @param  list<BroadcastEvent>  $events
     */
    public function __construct(
        public array $channels,
        public array $events,
    ) {}
}
