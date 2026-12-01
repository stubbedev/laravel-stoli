<?php

declare(strict_types=1);

namespace StubbeDev\LaravelStoli\Tests\Fixtures\Ignore;

use StubbeDev\LaravelStoli\Attributes\StoliIgnore;

final class ReportController
{
    public function index(): void {}

    #[StoliIgnore]
    public function internal(): void {}

    #[StoliIgnore(when: 'local')]
    public function debug(): void {}

    #[StoliIgnore(unless: ['local', 'stag*'])]
    public function preview(): void {}
}
