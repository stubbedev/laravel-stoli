<?php

declare(strict_types=1);

namespace StubbeDev\LaravelStoli;

use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Str;
use ReflectionClass;
use ReflectionMethod;
use StubbeDev\LaravelStoli\Attributes\StoliIgnore;
use Throwable;

final readonly class RouteAction
{
    /**
     * @param  ReflectionClass<object>  $controller
     */
    private function __construct(
        public ReflectionClass $controller,
        public ReflectionMethod $method,
    ) {}

    public static function of(LaravelRoute $route): ?self
    {
        $action = $route->getAction('uses');

        if (! is_string($action)) {
            return null;
        }

        $controller = Str::before($action, '@');

        if (! class_exists($controller)) {
            return null;
        }

        try {
            return new self(
                new ReflectionClass($controller),
                new ReflectionMethod($controller, str_contains($action, '@') ? Str::after($action, '@') : '__invoke'),
            );
        } catch (Throwable) {
            return null;
        }
    }

    public function ignored(string $environment): bool
    {
        foreach ([...$this->method->getAttributes(StoliIgnore::class), ...$this->controller->getAttributes(StoliIgnore::class)] as $attribute) {
            if ($attribute->newInstance()->ignores($environment)) {
                return true;
            }
        }

        return false;
    }
}
