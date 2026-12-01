<?php

declare(strict_types=1);

namespace StubbeDev\LaravelStoli\Tests\Integration;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Routing\Router;
use PHPUnit\Framework\Attributes\DataProvider;
use StubbeDev\LaravelStoli\FileRouteBuilder;
use StubbeDev\LaravelStoli\Items\Route;
use StubbeDev\LaravelStoli\Publisher;
use StubbeDev\LaravelStoli\Tests\Fixtures\Ignore\HealthController;
use StubbeDev\LaravelStoli\Tests\Fixtures\Ignore\ReportController;
use StubbeDev\LaravelStoli\Tests\TestCase;

final class StoliIgnoreTest extends TestCase
{
    private static function tmp(): string
    {
        return sys_get_temp_dir().'/stoli-ignore-test';
    }

    protected static function modules(): array
    {
        return [['match' => '*', 'name' => 'api', 'path' => self::tmp(), 'rootUrl' => 'https://app.test']];
    }

    protected static function config(): array
    {
        return ['split' => true, 'client' => 'fetch', 'urls' => true, 'query' => 'tanstack'];
    }

    /**
     * @param  Router  $router
     */
    protected function defineRoutes($router): void
    {
        $router->get('reports', [ReportController::class, 'index'])->name('reports.index');
        $router->get('reports/internal', [ReportController::class, 'internal'])->name('reports.internal');
        $router->get('reports/debug', [ReportController::class, 'debug'])->name('reports.debug');
        $router->get('reports/preview', [ReportController::class, 'preview'])->name('reports.preview');
        $router->get('health', HealthController::class)->name('health');
        $router->get('health/ping', [HealthController::class, 'ping'])->name('health.ping');
        $router->get('closure', static fn () => [])->name('closure');
    }

    protected function setUp(): void
    {
        (new Filesystem)->deleteDirectory(self::tmp());

        parent::setUp();
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory(self::tmp());

        parent::tearDown();
    }

    private function environment(string $environment): void
    {
        app()->detectEnvironment(static fn (): string => $environment);
        self::forgetResolved();
    }

    /**
     * @return list<string>
     */
    private function names(string $environment): array
    {
        $this->environment($environment);

        return array_map(static fn (Route $route): string => $route->name, self::create(FileRouteBuilder::class)->files()[0]->routes);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function environments(): iterable
    {
        yield 'production' => ['production', ['reports.index', 'reports.debug', 'closure']];
        yield 'local' => ['local', ['reports.index', 'reports.preview', 'closure']];
        yield 'staging' => ['staging', ['reports.index', 'reports.debug', 'reports.preview', 'closure']];
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('environments')]
    public function test_ignored_routes_are_left_out_in_the_environments_the_attribute_names(string $environment, array $expected): void
    {
        self::assertSame($expected, $this->names($environment));
    }

    public function test_no_generated_file_references_an_ignored_route(): void
    {
        $this->environment('local');
        self::create(Publisher::class)->publish();

        self::assertStringContainsString("'reports.preview'", (string) file_get_contents(self::tmp().'/api.ts'));

        foreach (['api.ts', 'api.urls.ts', 'api.query.ts', 'router.ts'] as $file) {
            $contents = (string) file_get_contents(self::tmp()."/{$file}");

            foreach (['reports.internal', 'reports.debug', 'health', 'reportsInternal', 'reportsDebug', 'healthPing'] as $ignored) {
                self::assertStringNotContainsString("'{$ignored}", $contents, "{$file} references {$ignored}");
                self::assertStringNotContainsString("const {$ignored} ", $contents, "{$file} references {$ignored}");
            }
        }
    }

    public function test_the_check_treats_a_route_ignored_since_the_last_run_as_stale(): void
    {
        $this->environment('staging');
        self::create(Publisher::class)->publish();

        self::assertSame([], self::create(Publisher::class)->stale());

        $this->environment('local');

        self::assertContains(self::tmp().'/api.ts', self::create(Publisher::class)->stale());
    }
}
