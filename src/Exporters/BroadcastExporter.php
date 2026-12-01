<?php

declare(strict_types=1);

namespace StubbeDev\LaravelStoli\Exporters;

use StubbeDev\LaravelStoli\Broadcasting\BroadcastReader;
use StubbeDev\LaravelStoli\Compilers\TypeScript;
use StubbeDev\LaravelStoli\Compilers\TypeScriptFileCompiler;
use StubbeDev\LaravelStoli\Generation\GeneratedFile;
use StubbeDev\LaravelStoli\Generation\Generation;
use StubbeDev\LaravelStoli\Generation\Removal;
use StubbeDev\LaravelStoli\ImportAliases;
use StubbeDev\LaravelStoli\Items\Broadcast;
use StubbeDev\LaravelStoli\Items\BroadcastEvent;
use StubbeDev\LaravelStoli\Items\Channel;
use StubbeDev\LaravelStoli\Items\DataType;
use StubbeDev\LaravelStoli\StoliConfig;
use StubbeDev\LaravelStoli\StoliException;
use Throwable;

use function class_basename;
use function Illuminate\Filesystem\join_paths;

final readonly class BroadcastExporter
{
    public const FILE = 'broadcast.ts';

    public function __construct(
        private StoliConfig $config,
        private BroadcastReader $reader,
    ) {}

    public function generate(): Generation
    {
        $directory = $this->config->defaultOutputPath();

        if ($directory === null) {
            return new Generation;
        }

        $path = join_paths($directory, self::FILE);

        if (! $this->config->broadcast()) {
            return new Generation(removals: [new Removal($path)]);
        }

        try {
            $contents = self::compile($this->reader->read(), $directory, $this->config->importAliases());
        } catch (StoliException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw StoliException::cantExportBroadcast($error);
        }

        return new Generation([new GeneratedFile($path, $contents)]);
    }

    private static function compile(Broadcast $broadcast, string $directory, ImportAliases $aliases): string
    {
        $payloads = self::payloadNames($broadcast->events);
        $stoli = $aliases->importPath($directory, join_paths($directory, RuntimeExporter::MODULE));
        $imports = TypeScriptFileCompiler::imports($directory, $directory, $aliases, array_map(static fn (BroadcastEvent $event): DataType => $event->payload, $broadcast->events));

        $declarations = [];
        $events = [];

        foreach ($broadcast->events as $index => $event) {
            $declarations[] = "export type {$payloads[$index]} = {$event->payload->type};";
            $events[$event->name] = $payloads[$index];
        }

        $channels = [];
        $types = [];

        foreach ($broadcast->channels as $channel) {
            $channels[$channel->pattern] = TypeScript::object([
                'params' => self::params($channel)->type,
                'type' => TypeScript::string($channel->type->value),
                'events' => TypeScript::union(self::eventsOn($channel, $broadcast->events)),
            ], 1);
            $types[$channel->pattern] = TypeScript::string($channel->type->value);
        }

        $header = implode("\n", array_filter(["import { createBroadcast } from '{$stoli}';", $imports]));
        $declared = $declarations === [] ? '' : implode("\n\n", $declarations)."\n\n";
        $channelTypes = TypeScript::object($channels);
        $eventTypes = TypeScript::object($events);
        $runtime = TypeScript::object($types);

        return <<<TS
        {$header}

        {$declared}export type BroadcastChannels = {$channelTypes};

        export type BroadcastEvents = {$eventTypes};

        export type BroadcastChannelName = keyof BroadcastChannels;
        export type BroadcastEventName = keyof BroadcastEvents;

        export const { channel, subscribe } = createBroadcast<BroadcastChannels, BroadcastEvents>({$runtime});

        TS;
    }

    /**
     * @param  list<BroadcastEvent>  $events
     * @return list<string>
     */
    private static function payloadNames(array $events): array
    {
        $taken = [];
        $names = [];

        foreach ($events as $event) {
            $base = TypeScript::identifier(class_basename($event->class));
            $base = ucfirst($base).'Payload';

            for ($candidate = $base, $suffix = 2; isset($taken[$candidate]); $suffix++) {
                $candidate = $base.$suffix;
            }

            $taken[$candidate] = true;
            $names[] = $candidate;
        }

        return $names;
    }

    private static function params(Channel $channel): DataType
    {
        $properties = [];

        foreach ($channel->parameters as $parameter) {
            $properties[$parameter->name] = new DataType($parameter->type);
        }

        return DataType::object($properties);
    }

    /**
     * @param  list<BroadcastEvent>  $events
     * @return list<string>
     */
    private static function eventsOn(Channel $channel, array $events): array
    {
        $names = [];

        foreach ($events as $event) {
            if ($event->channels === null || in_array($channel->pattern, $event->channels, true)) {
                $names[] = TypeScript::string($event->name);
            }
        }

        return $names;
    }
}
