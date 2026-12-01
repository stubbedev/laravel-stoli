<?php

declare(strict_types=1);

namespace StubbeDev\LaravelStoli\Tests\Fixtures\TypeScript\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use StubbeDev\LaravelStoli\Tests\Fixtures\TypeScript\Data\Status;

final class OrderStatusChanged implements ShouldBroadcastNow
{
    public function __construct(public int $order, public Status $status) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel("orders.{$this->order}");
    }

    public function broadcastAs(): string
    {
        return 'order.status';
    }

    /**
     * @return array{status: Status, changed_at: string}
     */
    public function broadcastWith(): array
    {
        return ['status' => $this->status, 'changed_at' => 'now'];
    }
}
