<?php

declare(strict_types=1);

namespace StubbeDev\LaravelStoli\Tests\Integration;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Routing\Router;
use ReflectionMethod;
use StubbeDev\LaravelStoli\Broadcasting\ChannelTargets;
use StubbeDev\LaravelStoli\Exporters\BroadcastExporter;
use StubbeDev\LaravelStoli\Items\ChannelType;
use StubbeDev\LaravelStoli\Tests\Fixtures\Broadcasting\Channels;
use StubbeDev\LaravelStoli\Tests\Fixtures\TypeScript\Events\Announcement;
use StubbeDev\LaravelStoli\Tests\Fixtures\TypeScript\Events\OrderShipped;
use StubbeDev\LaravelStoli\Tests\Fixtures\TypeScript\Events\OrderStatusChanged;
use StubbeDev\LaravelStoli\Tests\Fixtures\TypeScript\Events\RoomMessage;
use StubbeDev\LaravelStoli\Tests\TestCase;

final class BroadcastExporterTest extends TestCase
{
    private static function tmp(): string
    {
        return sys_get_temp_dir().'/stoli-broadcast-test';
    }

    protected static function modules(): array
    {
        return [];
    }

    protected static function config(): array
    {
        return ['broadcast' => true];
    }

    /**
     * @param  Router  $router
     */
    protected function defineRoutes($router): void
    {
        Channels::register();
    }

    protected function setUp(): void
    {
        (new Filesystem)->deleteDirectory(self::tmp());

        parent::setUp();

        self::useTransformer(self::tmp());
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory(self::tmp());

        parent::tearDown();
    }

    private function compile(): string
    {
        $generation = self::create(BroadcastExporter::class)->generate();

        self::assertCount(1, $generation->files);

        return $generation->files[0]->contents;
    }

    public function test_each_registered_channel_is_typed_by_its_authorization(): void
    {
        self::assertStringContainsString(<<<'TS'
        export type BroadcastChannels = {
        	announcements: {
        		params: Record<string, never>,
        		type: 'public',
        		events: 'StubbeDev\\LaravelStoli\\Tests\\Fixtures\\TypeScript\\Events\\Announcement' | 'StubbeDev\\LaravelStoli\\Tests\\Fixtures\\TypeScript\\Events\\Legacy\\OrderShipped' | 'StubbeDev\\LaravelStoli\\Tests\\Fixtures\\TypeScript\\Events\\RoomMessage',
        	},
        	'articles.{article}': {
        		params: { article: string },
        		type: 'private',
        		events: 'StubbeDev\\LaravelStoli\\Tests\\Fixtures\\TypeScript\\Events\\RoomMessage',
        	},
        	'orders.{order}': {
        		params: { order: number },
        		type: 'private',
        		events: 'StubbeDev\\LaravelStoli\\Tests\\Fixtures\\TypeScript\\Events\\OrderShipped' | 'StubbeDev\\LaravelStoli\\Tests\\Fixtures\\TypeScript\\Events\\RoomMessage' | 'order.status',
        	},
        	'rooms.{room}': {
        		params: { room: string },
        		type: 'presence',
        		events: 'StubbeDev\\LaravelStoli\\Tests\\Fixtures\\TypeScript\\Events\\RoomMessage',
        	},
        	'users.{id}.{tab}': {
        		params: { id: number; tab: string | number },
        		type: 'private',
        		events: 'StubbeDev\\LaravelStoli\\Tests\\Fixtures\\TypeScript\\Events\\RoomMessage',
        	},
        };
        TS, $this->compile());
    }

    public function test_each_event_is_typed_by_its_payload(): void
    {
        $output = $this->compile();

        self::assertStringContainsString("export type OrderShippedPayload2 = { order: number; customer: StubbeDev.LaravelStoli.Tests.Fixtures.TypeScript.Data.UserData; trackingNumber: string; weight: number | null; parcels: string[]; socket: string | null };", $output);
        self::assertStringContainsString("export type OrderShippedPayload = Record<string, never>;", $output);
        self::assertStringContainsString("export type OrderStatusChangedPayload = { status: StubbeDev.LaravelStoli.Tests.Fixtures.TypeScript.Data.Status; changed_at: string } & { socket: string | null };", $output);
        self::assertStringContainsString("\t'order.status': OrderStatusChangedPayload,\n", $output);
        self::assertStringContainsString("\t'StubbeDev\\\\LaravelStoli\\\\Tests\\\\Fixtures\\\\TypeScript\\\\Events\\\\OrderShipped': OrderShippedPayload2,\n", $output);
        self::assertStringContainsString(<<<'TS'
        export const { channel, subscribe } = createBroadcast<BroadcastChannels, BroadcastEvents>({
        	announcements: 'public',
        	'articles.{article}': 'private',
        	'orders.{order}': 'private',
        	'rooms.{room}': 'presence',
        	'users.{id}.{tab}': 'private',
        });
        TS, $output);
    }

    public function test_turning_it_off_removes_the_file(): void
    {
        config(['stoli.broadcast' => false]);
        self::forgetResolved();

        $generation = self::create(BroadcastExporter::class)->generate();

        self::assertSame([], $generation->files);
        self::assertSame(self::tmp().'/broadcast.ts', $generation->removals[0]->path);
    }

    public function test_the_channels_an_event_broadcasts_on_are_read_from_its_source(): void
    {
        $targets = new ChannelTargets;

        self::assertSame([[ChannelType::Private, 'orders.{}']], $targets->of(new ReflectionMethod(OrderShipped::class, 'broadcastOn')));
        self::assertSame([[ChannelType::Private, 'orders.{}']], $targets->of(new ReflectionMethod(OrderStatusChanged::class, 'broadcastOn')));
        self::assertSame([[ChannelType::Public, 'announcements']], $targets->of(new ReflectionMethod(Announcement::class, 'broadcastOn')));
        self::assertNull($targets->of(new ReflectionMethod(RoomMessage::class, 'broadcastOn')));
    }
}
