---
title: Run PHP modules in a Go or Rust app
description: Give a Laravel Go or Laravel Rust main app modules written in PHP, which run in a small PHP companion app that module:serve starts.
---

At the end, a [Go](/laravel-modules/guides/modules/use-a-go-app-as-the-main-app/) or [Rust](/laravel-modules/guides/modules/use-a-rust-app-as-the-main-app/) main app answers for its PHP modules too. Their addresses go to the PHP companion, a minimal Laravel app beside the main app, which answers only the main app.

## Make the companion

The PHP companion is the folder `Modules/.runtime/php`, or the folder in `MODULES_PHP_COMPANION_PATH`. It holds four files.

```json title="Modules/.runtime/php/composer.json"
{
    "name": "app/php-companion",
    "description": "Runs the PHP modules of a Laravel Go or Laravel Rust app.",
    "type": "project",
    "require": {
        "php": "^8.3",
        "laravel/framework": "^13.0",
        "outafrica/laravel-harmony-modules": "^0.5"
    },
    "scripts": {
        "post-autoload-dump": [
            "Illuminate\\Foundation\\ComposerScripts::postAutoloadDump",
            "@php artisan package:discover --ansi"
        ]
    },
    "config": {
        "optimize-autoloader": true,
        "sort-packages": true,
        "allow-plugins": {
            "wikimedia/composer-merge-plugin": false
        }
    },
    "minimum-stability": "stable",
    "prefer-stable": true
}
```

```php title="Modules/.runtime/php/bootstrap/app.php"
<?php

use Nwidart\Modules\PhpCompanion;

return PhpCompanion::configure(basePath: dirname(__DIR__))->create();
```

`artisan` and `public/index.php` are Laravel's own: copy them from a new Laravel app, unchanged. Then make the folders Laravel writes to, and install:

```bash
cd Modules/.runtime/php
mkdir -p bootstrap/cache storage/logs storage/framework/cache/data storage/framework/sessions storage/framework/views
composer install
```

Leave `vendor/` and `storage/` out of git.

`PhpCompanion::configure()` returns Laravel's own application builder, so you can still add middleware or exception handling before `create()`. Beyond these files, the companion is an ordinary Laravel app: what its modules need goes where it would in any Laravel app. Add the packages they use to its `composer.json`, a `User` model to `app/Models`, and guards to `config/auth.php`. A Go or Rust app has no PHP models of its own.

You don't list modules in the companion's `composer.json`: it loads each PHP module's classes from the `autoload.psr-4` of the module's own `composer.json`, or as `Modules\<Name>\` from its `app` folder.

## Add a PHP module

Make it in the companion, which writes it into the main app's `Modules` folder:

```bash
./app module:make Shop --lang=php
```

`module:make --lang=php` runs `php artisan module:make Shop` in the companion, as `./app module:exec php -- module:make Shop` does.

The main app forwards only addresses below the module's prefix: `/<prefix>`, `/api/<prefix>` and those under `routes.also`, as for a Rust or Go module. An address may have several segments, such as `auth/login`. When a path starts with more than one module's address, the longest one wins, so one module can take `auth/login` while another has `auth`. The prefix is `routes.prefix` in `module.json`, or the module's name in lower case. Put the module's routes below it:

```php title="Modules/Shop/routes/web.php"
Route::prefix('shop')->group(function () {
    Route::get('/', [ShopController::class, 'index']);
});
```

## Run it

```bash
./app module:serve
```

`module:serve` starts the PHP companion on port 8703 with PHP's own server, from its `public` folder, with `PHP_CLI_SERVER_WORKERS=4`. The other commands work for PHP modules as for the other languages. Each one runs `php artisan` in the companion:

- `module:migrate Shop` and `module:migrate-rollback Shop` run that module's migrations.
- `module:exec php -- <command>` runs any command, such as `queue:work`.
- `module:disable Shop` pauses the `shop` queue, and `module:enable Shop` continues it.

| Variable | Default | |
| --- | --- | --- |
| `MODULES_PHP_PORT` | `8703` | The companion's port, on this machine only |
| `MODULES_PHP_TIMEOUT` | `60` | Seconds the main app waits for each part of an answer |
| `MODULES_PHP_COMPANION_PATH` | `Modules/.runtime/php` | The companion's folder |
| `MODULES_PHP_COMPANION` | `php` | The PHP program |
| `MODULES_PHP_ENV` | | More of the main app's variables to pass on, separated by commas, such as `PASSPORT_PRIVATE_KEY` |

Laravel PHP refuses some of Go's and Rust's settings, so the companion doesn't get the main app's whole environment. It gets:

- the `APP_`, `MODULES_`, `SESSION_` and `HARMONY_` variables;
- `LOG_LEVEL`, `REDIS_URL`, `CACHE_STORE`, `CACHE_PREFIX`, `PATH`, `HOME`, `TMPDIR` and `LANG`;
- the database, from `DATABASE_URL`, as Laravel PHP reads it (`DB_CONNECTION`, with `DB_URL`, or `DB_DATABASE` for SQLite);
- `LOG_CHANNEL=stderr`.

## What the companion does

- It answers only requests that carry the main app's secret, and answers anything else with 421, as the other companions do. It removes the secret before the module sees the request.
- It believes forwarding headers only from `127.0.0.1` and `::1`, so a module sees the visitor's address, host and scheme.
- It takes the modules from `MODULES_PATH` and their statuses from `MODULES_STATUSES`, which the main app sets.
- It keeps its own cache and sessions, in files, because Laravel Go and Laravel Rust keep theirs in tables of another shape. `CACHE_STORE=redis` and the session drivers that need no table (`redis`, `cookie`, `file` and laravel-harmony's) are kept as they are.
- On SQLite, it waits up to 5 seconds for the main app's writes, and uses WAL, so the two can share the file.

## In production

Serve the companion's `public` folder with php-fpm, or run it with Octane, on `127.0.0.1` and the port in `MODULES_PHP_PORT`. Give it:

- the main app's `APP_KEY`, from which the secret follows;
- `MODULES_PATH`, and `MODULES_STATUSES` if the main app sets it;
- the database, as `DB_CONNECTION` and `DB_URL`.

Run its queue workers and scheduler under your process manager, as for any Laravel app: `php artisan queue:work` and `php artisan schedule:run`, in the companion's folder.

## The shared login

To share the main app's login, require `outafrica/laravel-harmony` in the companion as well, and give the companion the same `SESSION_DRIVER`. Laravel Sanctum and Passport go in the companion's `composer.json`, with their guards in its `config/auth.php`.
