<?php

declare(strict_types=1);

namespace StubbeDev\LaravelStoli;

use Illuminate\Support\Arr;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;
use StubbeDev\LaravelStoli\Attributes\TypeScriptConstants;

use function app_path;

final readonly class StoliConfig
{
    /**
     * @param  array<mixed>  $config  the `stoli` config array
     */
    public function __construct(
        private array $config,
        private TransformerOutput $output = new TransformerOutput,
    ) {}

    public function splitModulesInFiles(): bool
    {
        return (bool) ($this->config['split'] ?? true);
    }

    public function resourcesPath(): string
    {
        return dirname(__DIR__).'/resources';
    }

    /**
     * The raw module definitions; ModulesProvider validates them.
     *
     * @return array<mixed>
     */
    public function modules(): array
    {
        $modules = $this->config['modules'] ?? [];

        return is_array($modules) ? $modules : [];
    }

    public function defaultSingleFileModuleName(): string
    {
        return $this->string('single.name') ?? 'api';
    }

    /**
     * The client the routers are generated for, or null for no routers. The `axios`
     * switch of earlier versions still picks axios.
     *
     * @throws StoliException when the `client` option names no client
     */
    public function client(): ?Client
    {
        $client = $this->config['client'] ?? (($this->config['axios'] ?? false) === true ? Client::Axios->value : null);

        if ($client === null || $client === false) {
            return null;
        }

        return (is_string($client) ? Client::tryFrom($client) : null) ?? throw StoliException::invalidClient($client);
    }

    public function query(): ?Query
    {
        $query = $this->config['query'] ?? null;

        if ($query === null || $query === false) {
            return null;
        }

        $query = (is_string($query) ? Query::tryFrom($query) : null) ?? throw StoliException::invalidQuery($query);

        return $this->client() === null ? throw StoliException::queryWithoutClient($query) : $query;
    }

    /**
     * Whether a `<module>.urls.ts` of per-route URL functions is written next to each
     * route file.
     */
    public function urls(): bool
    {
        return (bool) ($this->config['urls'] ?? false);
    }

    /**
     * The aliases the generated files import one another by.
     *
     * @throws StoliException when the `import_aliases` option is malformed
     */
    public function importAliases(): ImportAliases
    {
        return ImportAliases::fromConfig($this->config['import_aliases'] ?? []);
    }

    public function constants(): bool
    {
        return (bool) Arr::get($this->config, 'constants.enabled', true);
    }

    public function constantsFileName(): string
    {
        return $this->string('constants.name') ?? 'constants';
    }

    /**
     * Where the constants file is written; the typescript-transformer output
     * directory unless the config overrides it.
     */
    public function constantsPath(): ?string
    {
        return $this->string('constants.path') ?? $this->defaultOutputPath();
    }

    /**
     * The attributes a class must carry to have its constants exported.
     *
     * @return list<string>
     */
    public function constantsAttributes(): array
    {
        $attributes = Arr::get($this->config, 'constants.attributes');

        if (! is_array($attributes)) {
            return [TypeScriptConstants::class, TypeScript::class];
        }

        return array_values(array_filter($attributes, is_string(...)));
    }

    /**
     * The directories scanned for attributed classes. Falls back to the
     * directories the typescript-transformer itself discovers types in, so
     * constants are picked up wherever the enums already are.
     *
     * @return list<string>
     */
    public function constantsPaths(): array
    {
        $configured = Arr::get($this->config, 'constants.paths');

        if (is_array($configured) && $configured !== []) {
            return array_values(array_map(
                Utils::absolutePath(...),
                array_filter($configured, is_string(...))
            ));
        }

        return $this->discoveryPaths();
    }

    /**
     * @return list<string>
     */
    public function discoveryPaths(): array
    {
        return $this->output->directoriesToWatch !== []
            ? $this->output->directoriesToWatch
            : [app_path()];
    }

    public function broadcast(): bool
    {
        return (bool) ($this->config['broadcast'] ?? false);
    }

    /**
     * The typescript-transformer output directory, or null when the transformer
     * has not been registered in the container.
     */
    public function defaultOutputPath(): ?string
    {
        return $this->output->directory;
    }

    /**
     * The directory the route service is written to for a route file in $directory: the
     * typescript-transformer output directory, or without one the file's own directory.
     */
    public function runtimeDirectory(string $directory): string
    {
        return $this->defaultOutputPath() ?? $directory;
    }

    /**
     * A non-empty string at the dotted $key, or null when it is missing or not one.
     */
    private function string(string $key): ?string
    {
        $value = Arr::get($this->config, $key);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
