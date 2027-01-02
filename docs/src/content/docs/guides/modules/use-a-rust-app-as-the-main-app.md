---
title: Use a Rust app as the main app
description: Make a Laravel Rust app the main app, with its Rust modules compiled in and its Go modules in a companion that module:serve runs.
---

At the end, a Laravel Rust app answers for all its modules: those in Rust are compiled into it, and those in Go run in a companion beside it, as they do beside a PHP app. For PHP modules, see [Run PHP modules in a Go or Rust app](/laravel-modules/guides/modules/run-php-modules-in-a-go-or-rust-app/).

## Add the modules

Add the Rust crate to the app's `Cargo.toml`, with the two lines between which `module:make` lists the app's modules in Rust:

```toml title="Cargo.toml"
[dependencies]
laravel-harmony-modules = "0.5"
# Your modules. module:make and module:delete keep the lines up to the end mark.
# End of your modules.
```

Then add the modules to the app, once. `module:make` writes `src/modules.rs`, whose `modules()` lists them:

```rust title="src/main.rs"
mod modules;

fn main() -> std::process::ExitCode {
    laravel::Application::configure()
        .with_providers(|providers| {
            providers.add(modules::modules());
        })
        .run()
}
```

`modules()` returns `Modules::default()` with a `.with("Payments", module_payments::PaymentsServiceProvider)` for each module. You can list them in `main.rs` yourself instead, but then `module:make` doesn't add new ones for you.

`Modules::default()` reads every `module.json` in `Modules/`, or in `MODULES_PATH`. It sends the addresses of each Go module, `/<prefix>`, `/api/<prefix>` and those under `routes.also`, to the Go companion, with the secret that only this app knows. An address may have several segments, such as `auth/login`. When a path starts with more than one module's address, the longest one wins, so one module can take `auth/login` while another has `auth`. It does so right after Laravel checks the host, before the session starts.

## Make a module

`module:make` works in the Rust app, without PHP:

```bash
cargo run -- module:make Payments
cargo run -- module:make Blog --lang=go
cargo run -- module:make Shop --lang=php
```

- A module in Rust, the default, goes in `Modules/Payments`, in the app's `Cargo.toml` between the two lines, and in `src/modules.rs`. Rebuild the app to load it. If `Cargo.toml` doesn't have the two lines, the command stops before it writes anything and prints them.
- A module in Go, with `--lang=go`, goes in the Go companion, the folder `Modules/.runtime/go`, which the command makes when it isn't there. `module:serve` builds the companion with it.
- A module in PHP, with `--lang=php`, is made by PHP's own `php artisan module:make`, in the [PHP companion](/laravel-modules/guides/modules/run-php-modules-in-a-go-or-rust-app/). It needs PHP.

It takes several names, and `--plain`, `--force` and `--disabled`, as in PHP, and writes the same files as PHP's `module:make`. Their comments say `cargo run --` where PHP's say `php artisan`. A new module asks for the versions of Laravel Rust and Rust that the app's `Cargo.toml` uses, and of this package that the app is built with. A module in Go asks for the Go and Laravel Go versions this release of the package is tested with. If a module or the companion already asks for another version, the command stops and names it, as PHP's does.

The module starts enabled, in `MODULES_STATUSES`, unless you pass `--disabled`.

## Run it

Run `module:serve` beside `serve`, under the same process manager. It builds and starts the companion on its own port, `127.0.0.1:8702`, and stops when the companion stops, so the process manager can start both again. Allow it 40 seconds to stop.

In production, build the companion first and give its path in `MODULES_GO_COMPANION`.

Laravel Rust reads the `.env` in the folder where it runs. If the Rust app shares a PHP app's modules, run it from its own folder, and point `MODULES_PATH` and `MODULES_STATUSES` at the PHP app's.

## Settings

The settings are environment variables:

| Variable | Default | What it is |
| --- | --- | --- |
| `MODULES_PATH` | `Modules` in `APP_BASE_PATH` | Where the modules are |
| `MODULES_STATUSES` | `file:` and `modules_statuses.json` in `APP_BASE_PATH` | Where statuses are kept: `file:<path>`, or `table:<name>`, which the first `module:enable` or `module:disable` creates |
| `MODULES_GO_PORT` | `8702` | The companion's port, on this machine only |
| `MODULES_GO_COMPANION` | `go build`, then `./companion` | The built companion |
| `MODULES_GO_TIMEOUT` | `60` | Seconds to wait for the companion to start answering |

The companion gets the app's own environment, from the process and the `.env` that Laravel Rust reads, in the folder where the app runs. Rust and Go read the same names, such as `APP_KEY`, `DATABASE_URL` and `SESSION_DRIVER`. A setting made only in Rust code, in `with_config`, doesn't reach it.

## Commands

`module:exec`, `module:enable`, `module:disable`, `module:list` and the `module:migrate` commands work as in PHP:

```bash
./app module:disable Blog
./app module:exec go -- queue:work --queue=blog
./app module:migrate Blog --force
```

A disabled module answers 404 at once, one written in Rust too, and its queue is paused. Pausing needs a cache store that every process shares, such as `CACHE_STORE=database`. A Go module that the statuses don't list is disabled, as in PHP. A module compiled into the app is enabled until you disable it, and `laravel_harmony_modules::enabled` says so too.

## Check the result

Run `./app module:list`, then open a page of a Go module at the Rust app's address.

## Related

- [Enable and disable modules](/laravel-modules/guides/modules/enable-and-disable-modules/)
- [Module status and activators](/laravel-modules/concepts/status-and-activators/)
