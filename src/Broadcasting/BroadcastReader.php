<?php

declare(strict_types=1);

namespace StubbeDev\LaravelStoli\Broadcasting;

use Closure;
use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Contracts\Broadcasting\Factory;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use ReflectionClass;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;
use Spatie\StructureDiscoverer\Discover;
use StubbeDev\LaravelStoli\Compilers\ConstraintTypeMapper;
use StubbeDev\LaravelStoli\Items\Broadcast;
use StubbeDev\LaravelStoli\Items\BroadcastEvent;
use StubbeDev\LaravelStoli\Items\Channel;
use StubbeDev\LaravelStoli\Items\ChannelType;
use StubbeDev\LaravelStoli\Items\DataType;
use StubbeDev\LaravelStoli\Items\Parameter;
use StubbeDev\LaravelStoli\PhpTypes;
use StubbeDev\LaravelStoli\SpatieDataTypeResolver;
use StubbeDev\LaravelStoli\StoliConfig;
use StubbeDev\LaravelStoli\StoliException;
use Throwable;

final readonly class BroadcastReader
{
    private const PLACEHOLDER = '/\{([^}]*)\}/';

    private const EXCLUDED_PROPERTIES = ['broadcastQueue'];

    public function __construct(
        private Factory $broadcasting,
        private SpatieDataTypeResolver $types,
        private PhpTypes $php,
        private StoliConfig $config,
        private ChannelTargets $targets = new ChannelTargets,
    ) {}

    /**
     * @throws StoliException when the channels or events cannot be read
     */
    public function read(): Broadcast
    {
        $channels = [];

        foreach ($this->registered() as $pattern => $callback) {
            $channels[$pattern] = $this->channel($pattern, $callback);
        }

        $events = [];

        foreach ($this->eventClasses() as $class) {
            $reflection = new ReflectionClass($class);
            $events[] = new BroadcastEvent(
                class: $class,
                name: self::name($reflection),
                payload: $this->payload($reflection),
                channels: $this->eventChannels($reflection, $channels),
            );
        }

        ksort($channels);
        usort($events, static fn (BroadcastEvent $a, BroadcastEvent $b): int => strcmp($a->name, $b->name));

        return new Broadcast(array_values($channels), $events);
    }

    /**
     * @return array<string, mixed>
     */
    private function registered(): array
    {
        try {
            $broadcaster = $this->broadcasting->connection();
        } catch (Throwable $error) {
            throw StoliException::cantReadChannels($error);
        }

        if (! $broadcaster instanceof Broadcaster) {
            throw StoliException::cantReadChannels(null, get_debug_type($broadcaster));
        }

        $channels = [];

        foreach ($broadcaster->getChannels() as $pattern => $callback) {
            $channels[(string) $pattern] = $callback;
        }

        return $channels;
    }

    private function channel(string $pattern, mixed $callback): Channel
    {
        $authorizer = self::authorizer($pattern, $callback);
        $signature = $this->types->bound($authorizer->getParameters());
        $parameters = [];

        preg_match_all(self::PLACEHOLDER, $pattern, $placeholders);

        foreach (array_unique($placeholders[1]) as $name) {
            $parameters[] = new Parameter($name, $signature[$name] ?? ConstraintTypeMapper::UNCONSTRAINED, true);
        }

        return new Channel(
            $pattern,
            self::returnsArray($authorizer->getReturnType()) ? ChannelType::Presence : ChannelType::Private,
            $parameters,
        );
    }

    private static function authorizer(string $pattern, mixed $callback): ReflectionFunctionAbstract
    {
        try {
            if (is_string($callback) && class_exists($callback)) {
                return new ReflectionMethod($callback, 'join');
            }

            if (is_callable($callback)) {
                return new ReflectionFunction(Closure::fromCallable($callback));
            }
        } catch (Throwable $error) {
            throw StoliException::invalidChannel($pattern, $error->getMessage());
        }

        throw StoliException::invalidChannel($pattern, 'its handler is neither a callable nor a channel class');
    }

    private static function returnsArray(?ReflectionType $type): bool
    {
        $members = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];

        foreach ($members as $member) {
            if ($member instanceof ReflectionNamedType && $member->getName() === 'array') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<class-string>
     */
    private function eventClasses(): array
    {
        $paths = array_values(array_filter($this->config->discoveryPaths(), is_dir(...)));

        if ($paths === []) {
            return [];
        }

        try {
            $discovered = Discover::in(...$paths)
                ->classes()
                ->implementing(ShouldBroadcast::class, ShouldBroadcastNow::class)
                ->get();
        } catch (Throwable $error) {
            throw StoliException::cantDiscoverEvents($error);
        }

        $classes = array_values(array_filter(
            $discovered,
            static fn (mixed $class): bool => is_string($class)
                && is_a($class, ShouldBroadcast::class, true)
                && ! (new ReflectionClass($class))->isAbstract(),
        ));
        sort($classes);

        return $classes;
    }

    /**
     * @param  ReflectionClass<object>  $event
     */
    private static function name(ReflectionClass $event): string
    {
        if (! $event->hasMethod('broadcastAs')) {
            return $event->getName();
        }

        try {
            $name = $event->getMethod('broadcastAs')->invoke($event->newInstanceWithoutConstructor());
        } catch (Throwable $error) {
            throw StoliException::cantResolveEventName($event->getName(), $error);
        }

        return is_string($name) && $name !== ''
            ? $name
            : throw StoliException::cantResolveEventName($event->getName());
    }

    /**
     * @param  ReflectionClass<object>  $event
     */
    private function payload(ReflectionClass $event): DataType
    {
        if ($event->hasMethod('broadcastWith')) {
            $with = $this->php->returnType($event->getMethod('broadcastWith'));

            return $with === null
                ? new DataType('unknown')
                : $with->and(DataType::object(['socket' => new DataType('string | null')]));
        }

        $properties = [];

        foreach ($event->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if (! in_array($property->getName(), self::EXCLUDED_PROPERTIES, true)) {
                $properties[$property->getName()] = $this->php->propertyType($property) ?? new DataType('unknown');
            }
        }

        return DataType::object($properties);
    }

    /**
     * @param  ReflectionClass<object>  $event
     * @param  array<string, Channel>  $channels  the registered channels, to which the public ones it broadcasts on are added
     * @return list<string>|null
     */
    private function eventChannels(ReflectionClass $event, array &$channels): ?array
    {
        $targets = $event->hasMethod('broadcastOn') ? $this->targets->of($event->getMethod('broadcastOn')) : null;

        if ($targets === null) {
            return null;
        }

        $normalized = [];

        foreach (array_keys($channels) as $pattern) {
            $normalized[self::shape($pattern)][] = $pattern;
        }

        $patterns = [];
        $public = [];

        foreach ($targets as [$type, $template]) {
            $matches = $normalized[$template] ?? [];

            if (count($matches) === 1) {
                $patterns[] = $matches[0];
            } elseif ($matches === [] && $type === ChannelType::Public && ! str_contains($template, ChannelTargets::DYNAMIC)) {
                $public[$template] = new Channel($template, ChannelType::Public);
                $patterns[] = $template;
            } else {
                return null;
            }
        }

        $channels = [...$channels, ...$public];

        return array_values(array_unique($patterns));
    }

    private static function shape(string $pattern): string
    {
        return (string) preg_replace(self::PLACEHOLDER, ChannelTargets::DYNAMIC, $pattern);
    }
}
