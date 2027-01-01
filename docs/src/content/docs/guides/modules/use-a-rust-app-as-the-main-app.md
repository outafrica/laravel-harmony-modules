---
title: Use a Rust app as the main app
description: Make a Laravel Rust app the main app, with its Rust modules compiled in and its Go modules in a companion that module:serve runs.
---

At the end, a Laravel Rust app answers for all its modules: those in Rust are compiled into it, and those in Go run in a companion beside it, as they do beside a PHP app. For PHP modules, see [Run PHP modules in a Go or Rust app](/laravel-modules/guides/modules/run-php-modules-in-a-go-or-rust-app/).

## Add the modules

Add the Rust crate to the app's `Cargo.toml`, and list the modules written in Rust:

```rust title="src/main.rs"
use laravel_harmony_modules::Modules;

fn main() -> std::process::ExitCode {
    laravel::Application::configure()
        .with_providers(|providers| {
            providers.add(Modules::default().with("Payments", module_payments::PaymentsServiceProvider));
        })
        .run()
}
```

`Modules::default()` reads every `module.json` in `Modules/`, or in `MODULES_PATH`. It sends the addresses of each Go module, `/<prefix>`, `/api/<prefix>` and those under `routes.also`, to the Go companion, with the secret that only this app knows. An address may have several segments, such as `auth/login`. When a path starts with more than one module's address, the longest one wins, so one module can take `auth/login` while another has `auth`. It does so right after Laravel checks the host, before the session starts.

## Make the companion

The Go companion is the folder `Modules/.runtime/go`. Make it once with `php artisan module:companion`, or copy it from an app that has it. A Rust app has no `module:make` yet: when you add a Go module, add its lines to the companion's `go.mod` and `modules.go` yourself.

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
