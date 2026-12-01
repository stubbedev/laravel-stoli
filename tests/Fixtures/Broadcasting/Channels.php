<?php

declare(strict_types=1);

namespace StubbeDev\LaravelStoli\Tests\Fixtures\Broadcasting;

use Illuminate\Support\Facades\Broadcast;
use StubbeDev\LaravelStoli\Tests\Fixtures\Models\Post;

final class Channels
{
    public static function register(): void
    {
        Broadcast::channel('orders.{order}', static fn (mixed $user, Post $order): bool => true);
        Broadcast::channel('rooms.{room}', static fn (mixed $user, string $room): array => []);
        Broadcast::channel('articles.{article}', ArticleChannel::class);
        Broadcast::channel('users.{id}.{tab}', static fn (mixed $user, int $id, $tab) => true);
    }
}
