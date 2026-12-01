<?php

declare(strict_types=1);

namespace StubbeDev\LaravelStoli\Tests\Fixtures\Broadcasting;

use StubbeDev\LaravelStoli\Tests\Fixtures\Models\Article;

final class ArticleChannel
{
    public function join(mixed $user, Article $article): bool
    {
        return true;
    }
}
