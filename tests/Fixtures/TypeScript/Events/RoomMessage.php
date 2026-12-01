<?php

declare(strict_types=1);

namespace StubbeDev\LaravelStoli\Tests\Fixtures\TypeScript\Events;

use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;

final class RoomMessage implements ShouldBroadcast
{
    public function __construct(public string $room, public string $body) {}

    public function broadcastOn(): PresenceChannel
    {
        return $this->channel();
    }

    private function channel(): PresenceChannel
    {
        return new PresenceChannel('rooms.'.$this->room);
    }
}
