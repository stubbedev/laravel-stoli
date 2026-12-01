<?php

declare(strict_types=1);

namespace StubbeDev\LaravelStoli\Tests\Fixtures\TypeScript\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use StubbeDev\LaravelStoli\Tests\Fixtures\TypeScript\Data\UserData;

final class OrderShipped implements ShouldBroadcast
{
    use InteractsWithSockets;

    public string $broadcastQueue = 'broadcasts';

    /**
     * @param  list<string>  $parcels
     */
    public function __construct(
        public int $order,
        public UserData $customer,
        public string $trackingNumber,
        public ?int $weight,
        public array $parcels,
        private string $secret,
    ) {}

    public function secret(): string
    {
        return $this->secret;
    }

    /**
     * @return list<PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('orders.'.$this->order),
        ];
    }
}
