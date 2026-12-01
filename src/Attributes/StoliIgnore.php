<?php

declare(strict_types=1);

namespace StubbeDev\LaravelStoli\Attributes;

use Attribute;
use Illuminate\Support\Str;

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final readonly class StoliIgnore
{
    /** @var list<string>|null */
    public ?array $when;

    /** @var list<string>|null */
    public ?array $unless;

    /**
     * @param  string|list<string>|null  $when
     * @param  string|list<string>|null  $unless
     */
    public function __construct(string|array|null $when = null, string|array|null $unless = null)
    {
        $this->when = $when === null ? null : (array) $when;
        $this->unless = $unless === null ? null : (array) $unless;
    }

    public function ignores(string $environment): bool
    {
        return ($this->when === null || Str::is($this->when, $environment))
            && ($this->unless === null || ! Str::is($this->unless, $environment));
    }
}
