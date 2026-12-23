# Laravel Harmony Modules

[![OpenSSF Best Practices](https://www.bestpractices.dev/projects/18274/badge)](https://www.bestpractices.dev/projects/18274)
[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/outafrica/laravel-harmony-modules/badge)](https://scorecard.dev/viewer/?uri=github.com/outafrica/laravel-harmony-modules)

Split a Laravel app into modules, and write each one in PHP, Rust or Go.

This package is built from [nWidart/laravel-modules](https://github.com/nWidart/laravel-modules) 13.6.1 by Nicolas Widart, under the MIT licence. It is a separate project: nWidart doesn't maintain it, so please don't send them questions about it.

It takes the place of `nwidart/laravel-modules`. The PHP classes keep their `Nwidart\Modules` namespace, so existing modules run unchanged.

## Modules in Rust and Go

```bash
php artisan module:make Payments --lang=rust
```

```bash
php artisan module:make Blog --lang=go
```

This makes the module with a first page and migration (`--plain` leaves those out), and adds it to the companion: a small Laravel app in the same language that runs all its modules. The companions are in `Modules/.runtime/rust` and `Modules/.runtime/go`. Commit them with your app. `module:make` and `module:delete` keep their list of modules, and leave your other changes alone.

The same commands then work for a module in any language:

```bash
php artisan module:migrate Payments
```

```bash
php artisan module:migrate-rollback Payments --step=1
```

```bash
php artisan module:make-migration add_reference_to_payments_table Payments
```

```bash
php artisan module:seed Blog --class=posts
```

```bash
php artisan module:test Payments
```

```bash
php artisan module:exec rust -- queue:work
```

A Rust module's migrations are files in `database/migrations`, each with a `migrate` and a `down` function. Its seeders are the `#[seeder]` functions in its crate: `module:seed` runs the one marked `#[seeder(default)]`, and `--class` names another. A Go module's migrations are listed in `All`, in its `database/migrations` package, and `module:make-migration` adds each new one there. Its seeders are what its `Seeders()` method returns, which is `All` in its `database/seeders` package. `module:seed` runs them all, in order, in one transaction. Since a module's seeders can't use `laravel.CallSeeder`, one seeder runs another by calling its `Run` function. `module:test` runs `cargo test` or `go test -mod=mod ./...` in the module's folder.

You need [Rust](https://rustup.rs) 1.99 or [Go](https://go.dev/dl/) 1.27. The first command in a companion takes a few minutes, because it downloads and compiles the framework.

`module:exec` runs any command in a companion, such as Laravel's own `queue:work`.

Every language records its migrations in one `migrations` table, where a second migration with a name that is already there would be taken as run. So before `module:migrate` runs, in any language, it asks each companion for its modules' migration names, and stops if one of the module's names is used by the app or another module. A Rust module whose migrations come from Laravel's own `migrations!` macro can't be listed, so the check stops with the same message as its other commands.

Every module in a language uses the same versions of Rust or Go and of Laravel, set under `versions` in `config/modules.php`. A module that asks for another one stops its companion with a message that names it, instead of compiling two copies of Laravel Rust or moving every Go module to a newer Laravel Go. To upgrade, change `versions` and run `php artisan module:companion`, which writes them into the companion and every module.

**What works so far:** web requests, making and deleting a module, `module:migrate` (with `--seed`), `module:migrate-rollback`, `module:migrate-reset`, `module:migrate-refresh`, `module:migrate-status`, `module:make-migration`, `module:seed`, `module:test` and `module:exec`. Their options for another database connection, `--database`, `--pretend` and `--subpath`, stop with a message, as do `--fields` and `--plain` on `module:make-migration`. The other `module:make-*` commands write PHP, so they stop with a message for a module in Rust or Go.

### Web requests

```bash
php artisan module:serve
```

This runs the companions until you stop it. Keep it running beside your app, and `/payments` and `/blog` show the new modules. Add `rust` or `go` to run only one. Run it again after you change a module's code.

Your PHP app passes on every request to `/payments`, `/api/payments` and the addresses below them, so give all of a module's routes one of those addresses. To use another one, change `prefix` under `routes` in its `module.json`.

- A disabled module's addresses give a 404. If the companion isn't running, they give a 503.
- **Your PHP middleware doesn't run for these requests.** Check who may see a page in the module itself.
- **Each language has its own login session,** unless you [share the login](#one-login-for-every-language).
- PHP takes file uploads apart before your app sees them, so your app puts them together again. PHP's upload limits apply, and it changes dots and spaces in field names to `_`.
- WebSockets don't work this way.

The companions only listen on the same machine, on ports 8701 and 8702. Change these with `MODULES_RUST_PORT` and `MODULES_GO_PORT`. They refuse every request without a secret that your app makes from its `APP_KEY`.

### One login for every language

Install [laravel-harmony](https://github.com/outafrica/laravel-harmony) in your PHP app and follow the PHP part of its README. Then connect it:

```bash
php artisan module:companion
```

Run `module:serve` again. A login, logout, "remember me" or flash message in one language now counts in all of them. You set nothing in Rust or Go: the modules get your app's session, password, Sanctum and Passport settings.

In a Rust module, `HostUser` is the person who is logged in:

```rust
use laravel::auth::Auth;
use laravel_harmony::HostUser;

pub async fn index(auth: Auth<HostUser>) -> laravel::Result<String> {
    Ok(auth.user().await?.map_or("guest".into(), |user| user.email.clone()))
}
```

In a Go module:

```go
func index(r *web.Request) *web.Response {
	if user := auth.User[harmony.HostUser](r); user != nil {
		return web.Text(user.Email)
	}

	return web.Text("guest")
}
```

- **Modules you made before installing laravel-harmony** need its line in their own `Cargo.toml` or `go.mod`. Copy it from a new module.
- **Some settings can't be followed in Rust and Go:** a users table that isn't `users` in the default database, sessions in another connection, a Redis cluster, socket or certificate, partitioned cookies, and password hashing other than bcrypt. The modules then don't start, and the message names the setting.
- **On a server with programs you built first,** build them again after `module:companion`.
- laravel-harmony is not for production yet. Its own README says what is missing.

### Settings

A companion gets your app's name, key, address, environment, debug setting and default database, and `PATH`, `HOME` and `TMPDIR`. It gets nothing else from your `.env`, because Rust and Go reject some of its values. Add more under `companions` in `config/modules.php`.

It can't take over some database settings: a table prefix, read and write hosts, a socket, a PostgreSQL schema other than `public`, and PDO options such as a MySQL certificate. It then stops and asks you to set its `DATABASE_URL`, instead of connecting without them.

### Pages and assets

A Rust or Go module gets the same `vite.config.js` and `resources/assets` as a PHP module, so your app's Vite build takes its assets. The companion's `public` folder is a link to the app's, so the framework's own Vite helper finds them: `vite.From(r).Tags(r, "Modules/Blog/resources/assets/js/app.js")` in Go, `laravel::view::vite(["Modules/Payments/resources/assets/js/app.js"])` in Rust. They are served from `/build` with the app's own assets.

### Disabling a module

`module:disable Blog` stops a Rust or Go module without interrupting the others. New requests get a 404 at once, and those already running finish. Its queue, named after it in lower case (`blog`), is paused in its companion, so running jobs finish and the rest wait until it's enabled again. `--wait` holds the command until its requests and jobs are done. The pause is kept in the companion's cache, so set its `CACHE_STORE` to `database` or `redis` under `companions` in `config/modules.php`: the default, `memory`, reaches no worker.

The framework runs scheduled tasks whatever the module's status, so a module's task checks it itself:

```go
schedule.Call(prune).Daily().When(modules.Enabled("Blog"))
```

```rust
schedule.call(prune).daily().when(|manager: Inject<DatabaseManager>| async move {
    laravel_harmony_modules::enabled(&manager.default_connection()?, "Blog").await
});
```

The check reads the status where the main app keeps it: the table of the database activator, which apps on several servers need, or `modules_statuses.json`.

### In production

By default, a companion is compiled when you run a command. On a server without Rust or Go, build the program first and give its full path in `MODULES_RUST_COMPANION` or `MODULES_GO_COMPANION`.

In `Modules/.runtime/rust`, this makes `target/release/companion`:

```bash
cargo build --release
```

In `Modules/.runtime/go`, this makes `companion`:

```bash
go build -mod=mod -o companion .
```

Keep `php artisan module:serve` running with a process manager such as Supervisor, and restart it on every deployment. When one companion stops, the command stops the other and ends, so the process manager can start both again. Allow it 40 seconds to stop.

Set `APP_URL` to your app's real address. In production, Rust and Go refuse requests for any other host.

On Laravel Cloud, compile the companions in the build commands and run `module:serve` as a background process on the App cluster: see [Deploy to Laravel Cloud](docs/src/content/docs/guides/production/laravel-cloud.mdx). That guide hasn't been tried on Cloud yet.

PHP waits while a module answers, so a slow module keeps a PHP worker busy. It gives up after 60 seconds without data. Change `timeout` under `companions` in `config/modules.php`.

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

### A Go module

A Go module gives its migrations from a `Migrations` method, as `modules.Migration`: Laravel's `db.Migration` with a `Down`. `php artisan module:make-migration` writes each one and lists it in `database/migrations`.

```go
func (Module) Migrations() []modules.Migration { return migrations.All }
```

```go
var All = []modules.Migration{
	{Name: "2026_12_23_120000_create_orders_table", Run: createOrdersTable, Down: createOrdersTableDown},
}
```

Laravel's own `migrate` runs them like any other migration. `module:migrate-rollback` and `module:migrate-reset` undo them with `Down`, in the same `migrations` table and under the same lock as Laravel's `migrate`, so a rollback and a deploy's migrate never run at once. A rollback stops before it undoes anything if one of the migrations has no `Down`. It works with Laravel Go as released. Laravel keeps the lock's name hidden, so each new Laravel Go release needs a test run first.

A Go app that adds modules with `modules.New` can refuse those two commands with `modules.New(...).ProhibitDestructiveCommands(true)`. In a companion, `php artisan` already checks `Module::prohibitDestructiveCommands()` before it hands the command over.

### A Go app with modules in Rust

A Laravel Go app can be the main app too. `modules.New` compiles in its modules in Go, and runs those in Rust in a companion, as a PHP app does:

```go
laravel.Run(laravel.Options{
	Packages: []laravel.Package{modules.New(modules.Module{Name: "Blog", Package: blog.New()})},
})
```

It finds the modules in `Modules/`, or in `MODULES_PATH`, and sends each Rust module's addresses to its companion. Run `./app module:serve` beside `./app serve`, under the same process manager. `module:exec`, `module:enable`, `module:disable`, `module:list` and the `module:migrate` commands work as in PHP. Disabling a module makes its addresses answer 404 at once, for one in Go too, and pauses its queue.

The settings are environment variables: `MODULES_STATUSES` (`file:<path>`, by default `modules_statuses.json` in the app's folder, or `table:<name>`), `MODULES_RUST_PORT`, `MODULES_RUST_COMPANION` and `MODULES_RUST_TIMEOUT`. The companion gets the app's own environment, as Go and Rust read the same names. A setting made only in Go code doesn't reach it.

The Rust companion folder, `Modules/.runtime/rust`, is made once with `php artisan module:companion`, or by hand. A Go app has no `module:make` yet, so when you add a Rust module, add its two lines to the companion yourself. PHP modules run in a PHP companion: see "Run PHP modules in a Go or Rust app" in the documentation.

### A Rust app with modules in Go

A Laravel Rust app can be the main app too. `Modules::default()` compiles in its modules in Rust, and runs those in Go in a companion, as a PHP app does:

```rust
laravel::Application::configure()
    .with_providers(|providers| {
        providers.add(Modules::default().with("Payments", module_payments::PaymentsServiceProvider));
    })
    .run()
```

It finds the modules in `Modules/`, or in `MODULES_PATH`, and sends each Go module's addresses to its companion. Run `./app module:serve` beside `./app serve`, under the same process manager. `module:exec`, `module:enable`, `module:disable`, `module:list` and the `module:migrate` commands work as in PHP. Disabling a module makes its addresses answer 404 at once, for one in Rust too, and pauses its queue.

The settings are environment variables: `MODULES_STATUSES` (`file:<path>`, by default `modules_statuses.json` in `APP_BASE_PATH`, or `table:<name>`), `MODULES_GO_PORT`, `MODULES_GO_COMPANION` and `MODULES_GO_TIMEOUT`. The companion gets the app's own environment, as Rust and Go read the same names. A setting made only in Rust code doesn't reach it. See [the guide](docs/src/content/docs/guides/modules/use-a-rust-app-as-the-main-app.md).

The Go companion folder, `Modules/.runtime/go`, is made once with `php artisan module:companion`, or by hand. A Rust app has no `module:make` yet, so when you add a Go module, add its lines to the companion yourself. PHP modules run in a PHP companion, as for a Go app.

### Tests

[e2e/run.sh](e2e/run.sh) makes a new Laravel app, makes modules in all three languages, migrates and rolls back each one, and sends real web requests to the Rust and Go modules, including attempts to get past the secret. It then builds a Laravel Go app that shares the modules, with Blog compiled in and Payments in its Rust companion, and a Laravel Rust app, with Payments compiled in and Blog in its Go companion.

[e2e/login.sh](e2e/login.sh) runs laravel-harmony's own login tests and attacks on modules that this package generates. It needs a checkout of laravel-harmony.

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

PHP 8.3+ and Laravel 13.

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

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md). Report security problems privately, as [SECURITY.md](SECURITY.md) says.

- [Architecture](docs/architecture.md): how modules in Rust and Go are run and reached
- [Assurance case](docs/assurance-case.md): why the security requirements are met
- [Roadmap](ROADMAP.md): what is planned for the next year
- [Governance](GOVERNANCE.md) and [code of conduct](CODE_OF_CONDUCT.md)

## License

MIT. See [LICENSE.md](LICENSE.md).
