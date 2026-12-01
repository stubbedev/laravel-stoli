<?php

declare(strict_types=1);

namespace StubbeDev\LaravelStoli\Tests\Fixtures\Ignore;

use StubbeDev\LaravelStoli\Attributes\StoliIgnore;

#[StoliIgnore]
final class HealthController
{
    public function __invoke(): void {}

    public function ping(): void {}
}
