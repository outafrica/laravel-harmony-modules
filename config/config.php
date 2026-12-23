<?php

use Nwidart\Modules\Activators\DatabaseActivator;
use Nwidart\Modules\Activators\FileActivator;
use Nwidart\Modules\Providers\ConsoleServiceProvider;

return [

    /*
    |--------------------------------------------------------------------------
    | Module Namespace
    |--------------------------------------------------------------------------
    |
    | Default module namespace.
    |
    */
    'namespace' => 'Modules',

    /*
    |--------------------------------------------------------------------------
    | Vapor Maintenance Mode
    |--------------------------------------------------------------------------
    |
    | Indicates if the application is running on Laravel Vapor.
    | When enabled, cached services path will be set to a writable location.
    |
    */
    'vapor_maintenance_mode' => env('VAPOR_MAINTENANCE_MODE', false),

    /*
    |--------------------------------------------------------------------------
    | Module Stubs
    |--------------------------------------------------------------------------
    |
    | Default module stubs.
    |
    */
    'stubs' => [
        'enabled' => false,
        'path' => base_path('vendor/outafrica/laravel-harmony-modules/src/Commands/stubs'),
        'files' => [
            'routes/web' => 'routes/web.php',
            'routes/api' => 'routes/api.php',
            'views/index' => 'resources/views/index.blade.php',
            'views/master' => 'resources/views/components/layouts/master.blade.php',
            'scaffold/config' => 'config/config.php',
            'composer' => 'composer.json',
            'assets/js/app' => 'resources/assets/js/app.js',
            'assets/sass/app' => 'resources/assets/sass/app.scss',
            'vite' => 'vite.config.js',
            'package' => 'package.json',
        ],
        'replacements' => [
            /**
             * Define custom replacements for each section.
             * You can now specify a class name that extends
             * \Nwidart\Modules\Support\ReplacementKeyCommand for dynamic values.
             *
             * Example:
             *
             * 'composer' => [
             *      // Map the UPPERCASE token to your command class
             *      'CUSTOM_KEY' => \App\Modules\Support\Replacements\CustomKey::class,
             *      // You can still list built-in tokens by their names
             *      'LOWER_NAME',
             *      'STUDLY_NAME',
             *      // ...
             * ],
             *
             * The command class must extend ReplacementKeyCommand and implement handle(): string
             * to return the replacement text. The text is inserted as returned: in JSON stubs
             * (json, composer, ...) escape it yourself, for example `\` as `\\` and `"` as `\"`.
             *
             * Note: Keys should be in UPPERCASE.
             */
            'routes/web' => ['LOWER_NAME', 'STUDLY_NAME', 'PLURAL_LOWER_NAME', 'KEBAB_NAME', 'MODULE_NAMESPACE', 'CONTROLLER_NAMESPACE'],
            'routes/api' => ['LOWER_NAME', 'STUDLY_NAME', 'PLURAL_LOWER_NAME', 'KEBAB_NAME', 'MODULE_NAMESPACE', 'CONTROLLER_NAMESPACE'],
            'vite' => ['LOWER_NAME', 'STUDLY_NAME', 'KEBAB_NAME'],
            'json' => ['LOWER_NAME', 'STUDLY_NAME', 'KEBAB_NAME', 'MODULE_NAMESPACE', 'PROVIDER_NAMESPACE'],
            'views/index' => ['LOWER_NAME'],
            'views/master' => ['LOWER_NAME', 'STUDLY_NAME', 'KEBAB_NAME'],
            'scaffold/config' => ['STUDLY_NAME'],
            'composer' => [
                'LOWER_NAME',
                'STUDLY_NAME',
                'VENDOR',
                'AUTHOR_NAME',
                'AUTHOR_EMAIL',
                'MODULE_NAMESPACE',
                'PROVIDER_NAMESPACE',
                'APP_FOLDER_NAME',
            ],
        ],
        'gitkeep' => true,
    ],
    'paths' => [
        /*
        |--------------------------------------------------------------------------
        | Modules path
        |--------------------------------------------------------------------------
        |
        | This path is used to save the generated module.
        | This path will also be added automatically to the list of scanned folders.
        |
        */
        'modules' => base_path('Modules'),

        /*
        |--------------------------------------------------------------------------
        | Modules assets path
        |--------------------------------------------------------------------------
        |
        | Here you may update the modules' assets path.
        |
        */
        'assets' => public_path('modules'),

        /*
        |--------------------------------------------------------------------------
        | The migrations' path
        |--------------------------------------------------------------------------
        |
        | Where you run the 'module:publish-migration' command, where do you publish the
        | the migration files?
        |
        */
        'migration' => base_path('database/migrations'),

        /*
        |--------------------------------------------------------------------------
        | The app path
        |--------------------------------------------------------------------------
        |
        | The folder inside each module that holds its classes. The module
        | composer.json maps the module namespace to this folder.
        | For example, you can change it to 'src/' or 'domain/'.
        |
        | When you change it, move the class generator paths below (the
        | 'app/...' entries) under the same folder. Otherwise module:make
        | stops with an error.
        |
        | Set it to '' to map the module namespace to the module root. Then
        | drop the 'app/' prefix from those paths (for example 'Providers').
        */
        'app_folder' => 'app/',

        /*
        |--------------------------------------------------------------------------
        | Generator path
        |--------------------------------------------------------------------------
        |
        | Customise the paths where the folders will be generated.
        | Setting the generate key to false will not generate that folder.
        | It also skips the stubs.files that the key owns: routes (routes/web,
        | routes/api), views (index, master layout), config (config/config.php)
        | and assets (the asset files, vite.config.js and package.json).
        */
        'generator' => [
            // app/
            'actions' => ['path' => 'app/Actions', 'generate' => false],
            'casts' => ['path' => 'app/Casts', 'generate' => false],
            'channels' => ['path' => 'app/Broadcasting', 'generate' => false],
            'class' => ['path' => 'app/Classes', 'generate' => false],
            'command' => ['path' => 'app/Console', 'generate' => false],
            'command_replacements' => ['path' => 'app/Console/Replacements', 'generate' => false],
            'component-class' => ['path' => 'app/View/Components', 'generate' => false],
            'emails' => ['path' => 'app/Emails', 'generate' => false],
            'event' => ['path' => 'app/Events', 'generate' => false],
            'event-provider' => ['path' => 'app/Providers', 'generate' => true],
            'enums' => ['path' => 'app/Enums', 'generate' => false],
            'exceptions' => ['path' => 'app/Exceptions', 'generate' => false],
            'jobs' => ['path' => 'app/Jobs', 'generate' => false],
            'job-middleware' => ['path' => 'app/Jobs/Middleware', 'generate' => false],
            'helpers' => ['path' => 'app/Helpers', 'generate' => false],
            'interfaces' => ['path' => 'app/Interfaces', 'generate' => false],
            'listener' => ['path' => 'app/Listeners', 'generate' => false],
            'model' => ['path' => 'app/Models', 'generate' => false],
            'notifications' => ['path' => 'app/Notifications', 'generate' => false],
            'observer' => ['path' => 'app/Observers', 'generate' => false],
            'policies' => ['path' => 'app/Policies', 'generate' => false],
            'provider' => ['path' => 'app/Providers', 'generate' => true],
            'repository' => ['path' => 'app/Repositories', 'generate' => false],
            'resource' => ['path' => 'app/Transformers', 'generate' => false],
            'route-provider' => ['path' => 'app/Providers', 'generate' => true],
            'rules' => ['path' => 'app/Rules', 'generate' => false],
            'services' => ['path' => 'app/Services', 'generate' => false],
            'scopes' => ['path' => 'app/Models/Scopes', 'generate' => false],
            'traits' => ['path' => 'app/Traits', 'generate' => false],

            // app/Http/
            'controller' => ['path' => 'app/Http/Controllers', 'generate' => true],
            'filter' => ['path' => 'app/Http/Middleware', 'generate' => false],
            'request' => ['path' => 'app/Http/Requests', 'generate' => false],

            // config/
            'config' => ['path' => 'config', 'generate' => true],

            // database/
            'factory' => ['path' => 'database/factories', 'generate' => true],
            'migration' => ['path' => 'database/migrations', 'generate' => true],
            'seeder' => ['path' => 'database/seeders', 'generate' => true],

            // lang/
            'lang' => ['path' => 'lang', 'generate' => false],

            // resource/
            'assets' => ['path' => 'resources/assets', 'generate' => true],
            'component-view' => ['path' => 'resources/views/components', 'generate' => false],
            'views' => ['path' => 'resources/views', 'generate' => true],
            'inertia' => ['path' => 'resources/js/Pages', 'generate' => false],
            'inertia-components' => ['path' => 'resources/js/Components', 'generate' => false],

            // routes/
            'routes' => ['path' => 'routes', 'generate' => true],

            // tests/
            'test-feature' => ['path' => 'tests/Feature', 'generate' => true],
            'test-unit' => ['path' => 'tests/Unit', 'generate' => true],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Auto Discover of Modules
    |--------------------------------------------------------------------------
    |
    | Here you configure auto discover of module
    | This is useful for simplify module providers.
    |
    */
    'auto-discover' => [
        /*
        |--------------------------------------------------------------------------
        | Migrations
        |--------------------------------------------------------------------------
        |
        | This option for register migration automatically.
        |
        */
        'migrations' => true,

        /*
        |--------------------------------------------------------------------------
        | Translations
        |--------------------------------------------------------------------------
        |
        | This option for register lang file automatically.
        |
        */
        'translations' => false,

    ],

    /*
    |--------------------------------------------------------------------------
    | Package commands
    |--------------------------------------------------------------------------
    |
    | Here you can define which commands will be visible and used in your
    | application. You can add your own commands to merge section.
    |
    */
    'commands' => ConsoleServiceProvider::defaultCommands()
        ->merge([
            // New commands go here
        ])->toArray(),

    /*
    |--------------------------------------------------------------------------
    | Scan Path
    |--------------------------------------------------------------------------
    |
    | Here you define which folder will be scanned. By default will scan vendor
    | directory. This is useful if you host the package in packagist website.
    |
    */
    'scan' => [
        'enabled' => false,
        'paths' => [
            base_path('vendor/*/*'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Composer File Template
    |--------------------------------------------------------------------------
    |
    | Here is the config for the composer.json file, generated by this package
    |
    */
    'composer' => [
        'vendor' => env('MODULE_VENDOR', 'nwidart'),
        'author' => [
            'name' => env('MODULE_AUTHOR_NAME', 'Nicolas Widart'),
            'email' => env('MODULE_AUTHOR_EMAIL', 'n.widart@gmail.com'),
        ],
        'composer-output' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Choose what laravel-modules will register as custom namespaces.
    | Setting one to false will require you to register that part
    | in your own Service Provider class.
    |
    | Deprecated: these keys are read only by Module::boot() and Module::register(),
    | which the package no longer calls. Module translations are loaded by each
    | module's service provider (and 'auto-discover.translations'); module files
    | are loaded by the package on register. Will be removed in v14.
    |--------------------------------------------------------------------------
    */
    'register' => [
        'translations' => true,
        /**
         * load files on boot or register method
         */
        'files' => 'register',
    ],

    /*
    |--------------------------------------------------------------------------
    | Activators
    |--------------------------------------------------------------------------
    |
    | You can define new types of activators here, file, database, etc. The only
    | required parameter is 'class'.
    | The file activator stores the activation status in the JSON file set by
    | 'statuses-file' (default: modules_statuses.json in the application root).
    |
    | The database activator stores it in 'table', so enabling or disabling a
    | module counts on every server of the app at its next request. Make the
    | table with "php artisan module:statuses-table" and "php artisan migrate":
    | the migration copies the statuses in 'statuses-file'. It writes a copy to
    | that file after each change, for the Vite module loader.
    */
    'activators' => [
        'file' => [
            'class' => FileActivator::class,
            'statuses-file' => base_path('modules_statuses.json'),
        ],
        'database' => [
            'class' => DatabaseActivator::class,
            'connection' => null,
            'table' => 'module_statuses',
            'statuses-file' => base_path('modules_statuses.json'),
        ],
    ],

    'activator' => 'file',

    /*
    |--------------------------------------------------------------------------
    | Inertia
    |--------------------------------------------------------------------------
    |
    | Default Inertia frontend framework used by make commands when no
    | framework flag (--vue, --react, --svelte) is provided.
    |
    | Supported: "vue", "react", "svelte"
    |
    */
    'inertia' => [
        'frontend' => 'vue',
    ],

    /*
    |--------------------------------------------------------------------------
    | Actuator
    |--------------------------------------------------------------------------
    |
    | When nwidart/laravel-actuator is installed, the package registers the
    | "modules" health indicator, and the indicators each module lists in the
    | $healthIndicators property of its service provider, as
    | "module:{module}:{name}". Set "enabled" to false to register none.
    |
    */
    'actuator' => [
        'enabled' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Versions
    |--------------------------------------------------------------------------
    |
    | The one version of Rust, Go and each Laravel that every module in a
    | language uses. "module:make" writes them into new modules, a companion
    | stops before it builds when a module asks for another one, and
    | "php artisan module:companion" writes them into the companion and every
    | module after you change them here.
    |
    */
    'versions' => [
        'rust' => '1.99',
        'laravel-rust' => '0.3',
        'go' => '1.27',
        'laravel-go' => 'v0.5.0',
    ],

    /*
    |--------------------------------------------------------------------------
    | Companions
    |--------------------------------------------------------------------------
    |
    | The apps that run your modules in Rust and Go. "module:make --lang=rust"
    | makes the one in "path" and keeps its list of modules.
    |
    | "php artisan module:serve" runs them, each on its own "port" of this
    | machine. This app then passes every request below a module's prefix on,
    | and waits "timeout" seconds for each part of the answer.
    |
    | "command" starts it. By default it compiles what changed and then runs,
    | which needs Rust or Go on the server. In production, build it once and
    | set the variable to the program you built.
    |
    | It gets this app's name, key, address, environment and default database,
    | and PATH, HOME and TMPDIR. Set any other variable, or a different DATABASE_URL, in
    | "environment".
    |
    */
    'companions' => [
        'rust' => [
            'command' => env('MODULES_RUST_COMPANION') ?: ['cargo', 'run', '--'],
            'path' => base_path('Modules/.runtime/rust'),
            'port' => env('MODULES_RUST_PORT', 8701),
            'timeout' => 60,
            'environment' => [],
        ],
        'go' => [
            'build' => env('MODULES_GO_COMPANION') ? null : ['go', 'build', '-mod=mod', '-o', 'companion', '.'],
            'command' => env('MODULES_GO_COMPANION') ?: './companion',
            'path' => base_path('Modules/.runtime/go'),
            'port' => env('MODULES_GO_PORT', 8702),
            'timeout' => 60,
            'environment' => [],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Skip broken modules
    |--------------------------------------------------------------------------
    |
    | By default a module whose module.json is not valid JSON, or that lists a
    | provider class that does not exist, stops the application while it
    | boots. Set this to true to boot without that module instead: its
    | providers, aliases and files are not loaded, an error is logged, and the
    | module is reported by "module:list" and the "modules" health indicator.
    |
    */
    'skip_broken_modules' => false,

    /*
    |--------------------------------------------------------------------------
    | The PHP companion
    |--------------------------------------------------------------------------
    |
    | Only for an app whose bootstrap/app.php calls PhpCompanion::configure():
    | the PHP companion that runs the PHP modules of a Laravel Go or Laravel
    | Rust app. The main app sets these when module:serve starts it. Elsewhere,
    | as under php-fpm, set "path" and keep the main app's APP_KEY, which
    | the secret follows from when "secret" is not set. "statuses" is
    | "file:<path>" or "table:<name>", as the main app keeps module statuses.
    |
    */
    'php-companion' => [
        'secret' => env('MODULES_COMPANION_SECRET'),
        'path' => env('MODULES_PATH'),
        'statuses' => env('MODULES_STATUSES'),
    ],
];
