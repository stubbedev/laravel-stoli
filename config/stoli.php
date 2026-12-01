<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Split Routes into Multiple Files
    |--------------------------------------------------------------------------
    |
    | This option controls whether the routes for each module should be
    | generated into separate files, or if all routes should be
    | combined into a single file.
    |
    | true  - Creates a separate TypeScript file for each module. The file name
    |         will be the same as the module's name (e.g., 'store.ts', 'admin.ts').
    |
    | false - Combines all routes from all modules into a single file
    |         named using the 'single.name' option below.
    |
    */
    'split' => true,

    /*
    |--------------------------------------------------------------------------
    | Generate With typescript:transform
    |--------------------------------------------------------------------------
    |
    | When enabled, `php artisan typescript:transform` generates Stoli's files
    | along with the types, from the very types it writes, and keeps them up
    | to date in `--watch` mode. `php artisan stoli:generate` works either way.
    |
    */
    'transform' => true,

    /*
    |--------------------------------------------------------------------------
    | Router Client
    |--------------------------------------------------------------------------
    |
    | When set, a typed router.ts file is generated alongside your route files,
    | making requests by route name with the route's parameters and response
    | typed. Both clients take the same calls and respond in the same shape.
    |
    | null    - No router.
    | 'fetch' - Built on the browser's fetch; no dependency.
    | 'axios' - Built on axios: npm install axios
    |
    */
    'client' => null,

    /*
    |--------------------------------------------------------------------------
    | Per-route URL Functions
    |--------------------------------------------------------------------------
    |
    | When enabled, a `<module>.urls.ts` is written next to each route file,
    | exporting one typed function per route that builds its URL. A bundler
    | leaves out the ones that are not used, so a page only ships its routes:
    |
    |     import { usersShow } from './api.urls';
    |     usersShow({ user: 1 }); // https://example.com/api/users/1
    |
    */
    'urls' => false,

    /*
    |--------------------------------------------------------------------------
    | Query Options
    |--------------------------------------------------------------------------
    |
    | When set, a `<module>.query.ts` is written next to each router, exporting
    | typed query options and keys per GET route for a client-side cache. The
    | query function calls the router, so 'client' must be set too.
    |
    |     import { stoliKey, stoliQuery } from './api.query';
    |     useQuery(stoliQuery('users.show', { user: 1 }));
    |     queryClient.invalidateQueries({ queryKey: stoliKey('users') });
    |
    | null       - No query options.
    | 'tanstack' - TanStack Query 5: needs @tanstack/query-core, which every
    |              TanStack Query adapter installs.
    |
    */
    'query' => null,

    /*
    |--------------------------------------------------------------------------
    | Broadcast Channels and Events
    |--------------------------------------------------------------------------
    |
    | When enabled, a `broadcast.ts` is written to the typescript-transformer
    | output directory, typing the channels registered with Broadcast::channel()
    | and the payloads of the ShouldBroadcast events it discovers:
    |
    |     import { channel, subscribe } from './broadcast';
    |     subscribe(echo, 'orders.{order}', { order: 1 })
    |         .listen('order.status', (event) => event.status);
    |
    */
    'broadcast' => false,

    /*
    |--------------------------------------------------------------------------
    | Import Aliases
    |--------------------------------------------------------------------------
    |
    | The generated files import one another relatively. To have them import
    | through your tsconfig `paths` instead, map each alias to the absolute
    | directory it stands for. A file under one of the directories is imported
    | through the alias of the deepest; any other file stays relative:
    |
    |     'import_aliases' => ['@' => base_path('frontend')],
    |
    |     import routes from '@/src/types/api'; // not './api'
    |
    */
    'import_aliases' => [],

    /*
    |--------------------------------------------------------------------------
    | Constants
    |--------------------------------------------------------------------------
    |
    | PHP classes carrying one of the attributes below have their public
    | constants exported to a TypeScript file, with the PHP namespace mirrored
    | as nested objects: a constant on App\Support\Permission is reachable as
    | App.Support.Permission.VIEW, alongside a union type of its values.
    |
    | enabled    - Set to false to skip constant generation entirely.
    | name       - The name of the generated file (without extension).
    | path       - Destination directory. Defaults to the typescript-transformer
    |              output directory, next to stoli.js and the route files.
    | paths      - Directories scanned for attributed classes. Defaults to the
    |              directories the typescript-transformer discovers types in.
    | attributes - The class attributes that opt a class in. Narrow this to
    |              Stoli's own attribute to keep #[TypeScript] classes that
    |              happen to hold constants out of the generated file.
    |
    */
    'constants' => [
        'enabled' => true,
        'name' => 'constants',
        'path' => null,
        'paths' => null,
        'attributes' => [
            StubbeDev\LaravelStoli\Attributes\TypeScriptConstants::class,
            Spatie\TypeScriptTransformer\Attributes\TypeScript::class,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Single Output Configuration
    |--------------------------------------------------------------------------
    |
    | This configuration block defines the settings for the unified routes
    | file. These settings are exclusively used when the 'split' option
    | is set to false.
    |
    | name - The name of the generated file (without extension). Defaults
    |        to 'api' if not specified.
    |
    */
    'single' => [
        'name' => 'api',
    ],

    /*
    |--------------------------------------------------------------------------
    | Modules Configuration
    |--------------------------------------------------------------------------
    |
    | Define the configuration for each module. Each module has its own set of
    | routes and settings for generating the corresponding TypeScript routes file.
    |
    */
    'modules' => [
        [
            /*
            |--------------------------------------------------------------------------
            | Route Matching Criteria
            |--------------------------------------------------------------------------
            |
            | Specify which routes should be included. Use '*' to include all routes,
            | or provide a path (e.g., '/api') to include the routes at or under it:
            | '/api' matches 'api' and 'api/users', but not 'apidocs'.
            |
            */
            'match' => '*',

            /*
            |--------------------------------------------------------------------------
            | Module Name
            |--------------------------------------------------------------------------
            |
            | The name of the module and the resulting TypeScript file.
            |
            */
            'name' => 'api',

            /*
            |--------------------------------------------------------------------------
            | Root URL
            |--------------------------------------------------------------------------
            |
            | This URL is used as the base for generating absolute URLs when 'absolute'
            | is set to true. If 'absolute' is true, the value of 'rootUrl' will be used.
            | If 'rootUrl' is not defined, the value will fall back to the APP_URL environment
            | variable defined in your .env file. If neither is set, URLs will not be absolute.
            |
            */
            'rootUrl' => env('APP_URL', 'http://localhost'),

            /*
            |--------------------------------------------------------------------------
            | Absolute URLs
            |--------------------------------------------------------------------------
            |
            | If set to true, absolute URLs will be generated. The base URL used for these
            | absolute URLs is determined by the 'rootUrl' setting. If 'rootUrl' is not set,
            | the value of the APP_URL environment variable will be used. If 'absolute' is
            | false, relative URLs will be generated.
            |
            */
            'absolute' => true,

            /*
            |--------------------------------------------------------------------------
            | URL Prefix
            |--------------------------------------------------------------------------
            |
            | Here you may specify a prefix that will be added to all generated URLs.
            | By default, this value is null, meaning no prefix will be added.
            |
            */
            'prefix' => null,

            /*
            |--------------------------------------------------------------------------
            | Destination Path
            |--------------------------------------------------------------------------
            |
            | This value determines the path where the generated TypeScript routes file
            | will be stored. If omitted, it falls back to the typescript-transformer
            | output directory.
            |
            */
            'path' => null,

            /*
            |--------------------------------------------------------------------------
            | Strip Route Name Prefix
            |--------------------------------------------------------------------------
            |
            | When set, this prefix is stripped from the beginning of every route name
            | before it is emitted into the generated TypeScript file. This is useful
            | when the module already implies the prefix — for example, a module named
            | 'store' can set stripPrefix to 'store.' so that 'store.products.list'
            | becomes 'products.list' in the output. Leave null to disable stripping.
            |
            */
            'stripPrefix' => null,
        ],
    ],
];
