---
title: Reset, status, seed, make-migration and test for Rust and Go modules
scope: repo
status: active
touches:
  - rust/src/lib.rs
  - go/modules.go
  - src/Generators/CompanionGenerator.php
  - src/Commands/Database/MigrateStatusCommand.php
---

The companions run `module:migrate-reset`, `module:migrate-status` and `module:seed` themselves, and PHP hands a Rust or Go module to them, as it already did for migrate and rollback. `module:migrate-refresh` needs nothing of its own: it is built in PHP from reset, migrate and seed. With `--json`, `module:migrate-status` reads the companion's last line of output as the module's list of migrations and adds it to its own JSON document. PHP sends the companion's build output to stderr, so it doesn't spoil the JSON.

A Rust module's seeders are the `#[seeder]` functions of its crate. The command filters Laravel Rust's seeder inventory by crate name, which `Modules::with` takes from the provider's type name. A Go module's seeders come from an optional `Seeders() []laravel.Seeder` method, because a command can't reach Laravel Go's own list of seeders, and `laravel.CallSeeder` only works inside Laravel's own `db:seed`. They all run in one transaction.

A Go module made now keeps its migrations in a `database/migrations` package with `var All`, as Laravel Go's own `make:migration` does, so `module:make-migration` can add one file and one line. A Go module made before this has its migration inline in `module.go`. `module:make-migration` then starts the package and asks the developer to register it in `Register`; it doesn't edit `module.go`.

`module:test` runs `cargo test` in a Rust module's folder with `CARGO_TARGET_DIR` set to the companion's target folder, so the framework isn't compiled a second time.
