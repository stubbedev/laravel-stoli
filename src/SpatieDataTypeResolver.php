<?php

declare(strict_types=1);

namespace StubbeDev\LaravelStoli;

use BackedEnum;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Enumerable;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use StubbeDev\LaravelStoli\Compilers\TypeScript;
use StubbeDev\LaravelStoli\Items\DataType;
use StubbeDev\LaravelStoli\Requests\RequestTypes;
use Throwable;

/**
 * Resolves the TypeScript types a controller action takes and responds with, from its
 * signature and PHPDoc @return tag, using the types the typescript-transformer
 * generated for Spatie Data classes (and any other class it transformed). The types
 * themselves are converted by PhpTypes.
 */
final class SpatieDataTypeResolver
{
    private const DATA_CLASSES = [
        'Spatie\\LaravelData\\Data',
        'Spatie\\LaravelData\\Resource',
    ];

    public function __construct(
        private readonly RequestTypes $requests,
        private readonly PhpTypes $php,
    ) {}

    /**
     * What the action takes in: its first Data or FormRequest parameter, as a request
     * takes it.
     */
    public function request(LaravelRoute $route): ?DataType
    {
        foreach (RouteAction::of($route)?->method->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();
            $class = $type instanceof ReflectionNamedType && ! $type->isBuiltin() ? $type->getName() : null;

            if ($class !== null && self::isData($class)) {
                return $this->requests->data($class);
            }

            if ($class !== null && RequestTypes::isFormRequest($class)) {
                return $this->requests->formRequest($class);
            }
        }

        return null;
    }

    /**
     * The types the action's signature gives its route parameters: a backed enum takes
     * its values, an int or float a number, a string a string, and a model the type of
     * the key it is bound by. Laravel binds a route parameter to the action parameter
     * of the same name.
     *
     * @return array<string, string> route parameter => TypeScript type
     */
    public function parameters(LaravelRoute $route): array
    {
        return $this->bound(RouteAction::of($route)?->method->getParameters() ?? [], $route->bindingFieldFor(...));
    }

    /**
     * @param  list<ReflectionParameter>  $parameters
     * @param  (Closure(string): ?string)|null  $field
     * @return array<string, string> parameter => TypeScript type
     */
    public function bound(array $parameters, ?Closure $field = null): array
    {
        $types = [];

        foreach ($parameters as $parameter) {
            $type = $parameter->getType();

            if (! $type instanceof ReflectionNamedType) {
                continue;
            }

            $name = $type->getName();
            $mapped = match (true) {
                $name === 'int', $name === 'float' => 'number',
                $name === 'string' => 'string',
                is_subclass_of($name, BackedEnum::class) => self::enumValues($name),
                is_subclass_of($name, Model::class) => self::modelKey($name, $field === null ? null : $field($parameter->getName())),
                default => null,
            };

            if ($mapped !== null) {
                $types[$parameter->getName()] = $mapped;
            }
        }

        return $types;
    }

    /**
     * The type of the key a model is bound by: its integer primary key is a number, any
     * other key, such as a slug, text.
     *
     * @param  class-string<Model>  $model
     */
    private static function modelKey(string $model, ?string $field): ?string
    {
        try {
            $instance = (new ReflectionClass($model))->newInstanceWithoutConstructor();
            $key = $field ?? $instance->getRouteKeyName();
        } catch (Throwable) {
            return null;
        }

        return $key === $instance->getKeyName() && in_array($instance->getKeyType(), ['int', 'integer'], true) ? 'number' : 'string';
    }

    /**
     * The values of a backed enum, an integer one also as the text a URL carries it as.
     *
     * @param  class-string<BackedEnum>  $enum
     */
    private static function enumValues(string $enum): ?string
    {
        $values = [];

        foreach ($enum::cases() as $case) {
            $values[] = TypeScript::string((string) $case->value);

            if (is_int($case->value)) {
                $values[] = (string) $case->value;
            }
        }

        return $values === [] ? null : TypeScript::union($values);
    }

    /**
     * What the action responds with: its @return tag, or its return type without one.
     *
     * laravel-data wraps what a controller returns the way the response does: a Data
     * object under its defaultWrap() key or the `data.wrap` config key, a DataCollection
     * under the config key, and a paginated one renames its `data` key to it. A plain
     * array or Collection is serialized by Laravel and never wrapped.
     */
    public function response(LaravelRoute $route): ?DataType
    {
        $returned = $this->returned($route);

        if ($returned === null) {
            return null;
        }

        [$type, $class] = $returned;

        $wrap = match (true) {
            $class === null => null,
            self::isData($class) => self::sendsOwnResponse($class) ? null : self::classWrap($class) ?? $this->php->globalWrap(),
            is_a($class, PhpTypes::DATA_COLLECTION, true) => $this->php->globalWrap(),
            default => null,
        };

        return $wrap === null ? $type : $type->wrapped($wrap);
    }

    /**
     * The status the action responds with when it succeeds: laravel-data sends a Data
     * object or collection with 201 to a POST and 200 otherwise, and Laravel sends
     * anything else it serializes itself with 200. A response the action builds itself
     * can have any status.
     *
     * @param  list<string>  $methods  the HTTP methods the route answers to, lowercase
     */
    public function status(LaravelRoute $route, array $methods): string
    {
        $returned = $this->returned($route);

        if ($returned === null) {
            return 'number';
        }

        [, $class] = $returned;

        if ($class === null || (! self::isData($class) && ! is_a($class, PhpTypes::DATA_COLLECTION, true) && ! isset(PhpTypes::PAGINATED[$class]))) {
            return $class === null || is_a($class, Enumerable::class, true) ? '200' : 'number';
        }

        if (self::isData($class) && self::sendsOwnResponse($class)) {
            return 'number';
        }

        $statuses = array_unique(array_map(static fn (string $method): string => $method === 'post' ? '201' : '200', $methods));
        sort($statuses);

        return $statuses === [] ? '200' : implode(' | ', $statuses);
    }

    /**
     * The type the action returns, and the class that is returned, which decides how it
     * is sent whatever the @return tag says it holds; null for an array or scalar.
     *
     * @return array{DataType, string|null}|null
     */
    private function returned(LaravelRoute $route): ?array
    {
        $method = RouteAction::of($route)?->method;

        return $method === null ? null : $this->php->returnedBy($method);
    }

    /**
     * A Data class that overrides toResponse() decides its own JSON shape, so
     * laravel-data never gets the chance to wrap it.
     */
    private static function sendsOwnResponse(string $class): bool
    {
        if (! method_exists($class, 'toResponse')) {
            return false;
        }

        $declaring = (new ReflectionMethod($class, 'toResponse'))->getDeclaringClass()->getName();

        return ! str_starts_with($declaring, 'Spatie\\LaravelData\\');
    }

    /**
     * The key a Data class wraps itself in through defaultWrap(), which takes
     * precedence over the `data.wrap` config key.
     */
    private static function classWrap(string $class): ?string
    {
        if (! class_exists($class)) {
            return null;
        }

        try {
            // defaultWrap() is an instance method, but only ever returns a key.
            $data = (new ReflectionClass($class))->newInstanceWithoutConstructor();
            $key = method_exists($data, 'defaultWrap') ? $data->defaultWrap() : null;
        } catch (Throwable) {
            return null;
        }

        return is_string($key) && $key !== '' ? $key : null;
    }

    private static function isData(string $class): bool
    {
        foreach (self::DATA_CLASSES as $base) {
            if (is_a($class, $base, true)) {
                return true;
            }
        }

        return false;
    }
}
