# Laravel Harmony Modules

Split a Laravel app into modules, and write each one in PHP, Rust or Go.

This package is built from [nWidart/laravel-modules](https://github.com/nWidart/laravel-modules) 13.6.1 by Nicolas Widart, under the MIT licence. It is a separate project: nWidart doesn't maintain it, so please don't send them questions about it. It is not released yet.

It takes the place of `nwidart/laravel-modules`. The PHP classes keep their `Nwidart\Modules` namespace, so existing modules run unchanged.

## Modules in Rust and Go

A module in another language says so in its `module.json`:

```json
{
    "name": "Payments",
    "alias": "payments",
    "language": "rust",
    "routes": { "prefix": "payments" },
    "priority": 0
}
```

All modules in one language run in one small Laravel app beside yours, the companion. Tell the package how to run it in `config/modules.php`:

```php
'companions' => [
    'rust' => [
        'command' => [base_path('Modules/.runtime/rust/target/release/runtime')],
        'environment' => ['APP_ENV' => env('APP_ENV'), 'DATABASE_URL' => env('COMPANION_DATABASE_URL')],
    ],
],
```

The same commands then work for a module in any language:

```bash
php artisan module:migrate Payments
```

```bash
php artisan module:migrate-rollback Payments --step=1
```

A companion doesn't get your app's own environment, because Rust and Go reject some of its values. It only gets `PATH`, `HOME`, `TMPDIR` and what you list under `environment`.

`module:migrate` and `module:migrate-rollback` are the only module commands that reach a companion so far. The others say so. Creating Rust and Go modules, building the companions and passing web requests on to them are still to come.

### A Rust module

Laravel Rust only runs migrations forward. The package's own `migrations!` macro also accepts a `down`:

```rust
laravel_harmony_modules::migrations!(fn migrations = "database/migrations");

impl ServiceProvider for PaymentsServiceProvider {
    fn register(&self, app: &mut Registrar) {
        migrations().register(app);
    }
}
```

```rust
pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.schema().create("payments", |table| { table.id(); }).await
}

pub async fn down(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.schema().drop("payments").await
}
```

A rollback stops before it undoes anything if one of the migrations has no `down`. It works with Laravel Rust as released. The macro is based on Laravel's and uses three names that Laravel keeps hidden, so each new Laravel Rust release needs a test run first.

The companion adds its modules by name:

```rust
providers.add(Modules::default().with("Payments", PaymentsServiceProvider));
```

### A Go module

`Down` is a field of Laravel's own `db.Migration`. It is [proposed to Laravel Go](https://github.com/laravel/go-framework/pull/680) and not in a release, so the Go package only builds with our version of the framework for now.

### Tests

[e2e/run.sh](e2e/run.sh) makes a new Laravel app with modules in all three languages, and migrates and rolls back each one.

## What it does in PHP

- Splits a large Laravel app into modules that live in `Modules/`.
- Each module is a self-contained unit with its own service providers, routes, controllers, models, views, migrations, config and translations. It works like a small Laravel package inside your app.
- Modules can be enabled or disabled. Only enabled modules are booted. Status is stored by an activator (a JSON file by default).
- Artisan generators create modules and the classes inside them: `module:make`, `module:make-controller`, `module:make-model`, `module:make-migration`, and more.

`php artisan module:make Blog` generates:

```
Modules/Blog/
├── app/            Http/Controllers, Providers
├── config/
├── database/       factories, migrations, seeders
├── resources/      assets, views
├── routes/         web.php, api.php
├── tests/          Feature, Unit
├── composer.json
├── module.json
├── package.json
└── vite.config.js
```

## Requirements

PHP 8.3+ and Laravel 13 for the current version. See [Versions](#versions) for older Laravel releases.

## Install

```bash
composer require outafrica/laravel-harmony-modules
```

The service provider and alias are registered automatically. To publish the config file (optional):

```bash
php artisan vendor:publish --provider="Nwidart\Modules\LaravelModulesServiceProvider" --tag=config
```

### Autoloading

Module classes are autoloaded through `wikimedia/composer-merge-plugin`. Add this to the `extra` section of your app's `composer.json`:

```json
"extra": {
    "laravel": {
        "dont-discover": []
    },
    "merge-plugin": {
        "include": [
            "Modules/*/composer.json"
        ]
    }
},
```

On first install, Composer asks:

```
Do you trust "wikimedia/composer-merge-plugin" to execute code and wish to enable it now? (writes "allow-plugins" to composer.json) [y,n,d,?]
```

Answer `y`. Or add it yourself:

```json
"config": {
    "allow-plugins": {
        "wikimedia/composer-merge-plugin": true
    }
}
```

If the plugin is set to `false`, modules are not autoloaded. After changing `composer.json`, run:

```bash
composer dump-autoload
```

> Since v11.0, the `"Modules\\": "Modules/"` autoload entry is no longer needed. Remove it from your `composer.json` if present.

## Quick start

```bash
php artisan module:make Blog      # create a module
php artisan module:list           # list modules and their status
php artisan module:disable Blog   # stop booting the module
php artisan module:enable Blog    # boot it again
```

## Versions

| Laravel | laravel-modules |
|---------|-----------------|
| 13      | ^13.0           |
| 12      | ^12.0           |
| 11      | ^11.0           |
| 10      | ^10.0           |

Older Laravel versions use the matching major: 5.4 uses ^1.0, 5.5 uses ^2.0, through Laravel 9 with ^9.0.

## Documentation

Full documentation: [https://nwidart.github.io/laravel-modules/](https://nwidart.github.io/laravel-modules/).

- [Installation](https://nwidart.github.io/laravel-modules/start-here/installation/)
- [Your first module](https://nwidart.github.io/laravel-modules/start-here/first-module/)
- [Artisan commands](https://nwidart.github.io/laravel-modules/reference/commands/)

## Related tools

- [Mortise](https://github.com/mortise-dev/mortise) is a desktop app and a command line tool that show the modules of an app and check the boundaries between them.

## Credits

- [Nicolas Widart](https://github.com/nwidart)
- [David Carr](https://github.com/dcblogdev)
- [gravitano](https://github.com/gravitano)
- [All Contributors](../../contributors)

Originally based on [pingpong/modules](https://github.com/pingpong-labs/modules), which is no longer maintained.

## License

MIT. See [LICENSE.md](LICENSE.md).
