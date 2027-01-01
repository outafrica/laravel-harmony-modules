---
title: Use a Go app as the main app
description: Make a Laravel Go app the main app, with its Go modules compiled in and its Rust modules in a companion that module:serve runs.
---

At the end, a Laravel Go app answers for all its modules: those in Go are compiled into it, and those in Rust run in a companion beside it, as they do beside a PHP app. For PHP modules, see [Run PHP modules in a Go or Rust app](/laravel-modules/guides/modules/run-php-modules-in-a-go-or-rust-app/). For a Rust app with Go modules, see [Use a Rust app as the main app](/laravel-modules/guides/modules/use-a-rust-app-as-the-main-app/).

## Add the modules

Add the Go package to the app's `go.mod`, and list the modules written in Go:

```go title="main.go"
laravel.Run(laravel.Options{
	Packages: []laravel.Package{modules.New(modules.Module{Name: "Blog", Package: blog.New()})},
})
```

`modules.New` reads every `module.json` in `Modules/`, or in `MODULES_PATH`. It sends the addresses of each Rust module, `/<prefix>`, `/api/<prefix>` and those under `routes.also`, to the Rust companion, with the secret that only this app knows. An address may have several segments, such as `auth/login`. When a path starts with more than one module's address, the longest one wins, so one module can take `auth/login` while another has `auth`.

## Make the companion

The Rust companion is the folder `Modules/.runtime/rust`. Make it once with `php artisan module:companion`, or copy it from an app that has it. A Go app has no `module:make` yet: when you add a Rust module, add its two lines to the companion's `Cargo.toml` and `src/modules.rs` yourself.

## Run it

Run `./app module:serve` beside `./app serve`, under the same process manager. It builds and starts the companion on its own port, `127.0.0.1:8701`, and stops when the companion stops, so the process manager can start both again. Allow it 40 seconds to stop.

In production, build the companion first and give its path in `MODULES_RUST_COMPANION`.

Laravel Go reads the `.env` in the folder where it runs, and refuses some of a PHP app's settings, such as `LOG_CHANNEL=stack`. If the Go app shares a PHP app's modules, run it from its own folder, and point `MODULES_PATH` and `MODULES_STATUSES` at the PHP app's.

`module:disable` pauses a module's queue in a cache that every process shares, so set `CACHE_STORE` to `database` or `redis`.

## Settings

The settings are environment variables:

| Variable | Default | What it is |
| --- | --- | --- |
| `MODULES_PATH` | `Modules` in the app's folder | Where the modules are |
| `MODULES_STATUSES` | `file:` and `modules_statuses.json` in the app's folder | Where statuses are kept: `file:<path>`, or `table:<name>`, whose migration the package adds |
| `MODULES_RUST_PORT` | `8701` | The companion's port, on this machine only |
| `MODULES_RUST_COMPANION` | `cargo run --` | The built companion |
| `MODULES_RUST_TIMEOUT` | `60` | Seconds to wait for the companion to start answering |

The companion gets the app's own environment, from the process and `.env`, because Go and Rust read the same names, such as `APP_KEY`, `DATABASE_URL` and `SESSION_DRIVER`. A setting made only in Go code, in `Configure`, doesn't reach it.

## Commands

`module:exec`, `module:enable`, `module:disable`, `module:list` and the `module:migrate` commands work as in PHP:

```bash
./app module:disable Payments
./app module:exec rust -- queue:work --queue=payments
./app module:migrate Payments --force
```

A disabled module answers 404 at once, one written in Go too, and its queue is paused. A Rust module that `modules_statuses.json` doesn't list is disabled, as in PHP. A module compiled into the app is enabled until you disable it.

## Check the result

Run `./app module:list`, then open a page of a Rust module at the Go app's address.

## Related

- [Enable and disable modules](/laravel-modules/guides/modules/enable-and-disable-modules/)
- [Module status and activators](/laravel-modules/concepts/status-and-activators/)
