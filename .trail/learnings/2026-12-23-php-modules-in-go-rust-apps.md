---
title: PHP modules in a Go or Rust app, through a PHP companion
scope: repo
status: active
touches:
  - src/PhpCompanion.php
  - src/Http/OnlyTheMainApp.php
  - go/companion.go
  - go/group_unix.go
  - rust/src/main_app.rs
  - rust/src/commands.rs
  - e2e/phpcompanion
---

Design: harmony docs/plans/2026-12-23-php-modules-in-go-rust-apps-design.md (companion mode plus a guide, no generator).

- Companion mode is on because the companion's bootstrap/app.php calls `PhpCompanion::configure()`, not because of an environment variable, so php-fpm, `queue:work` and a hand-run `php artisan` are protected too. The secret falls back to the HMAC of APP_KEY, as the main app computes it; with no key, nothing gets in.
- The settings are read through `modules.php-companion.*` in config, not `env()`, so `config:cache` in the companion keeps them (Larastan's noEnvCallsOutsideOfConfig caught it).
- `configure()` must call `withExceptions()`: without it nothing binds the exception handler, and any error is a blank 500 with nothing logged.
- PHP's built-in server with `PHP_CLI_SERVER_WORKERS` passes no signal on to its workers: SIGTERM or SIGINT to the parent leaves them serving. The PHP companion runs in its own process group (Go `Setpgid`, Rust `process_group(0)`), and module:serve signals `-pid`, then SIGKILLs what's left of the group.
- `server.php` serves from the working folder, so the PHP companion runs from its `public` folder (as `artisan serve` does).
- Laravel PHP reads `sqlite:///abs` as the relative path `abs` (ConfigurationUrlParser drops the first slash), so SQLite goes as `DB_CONNECTION=sqlite` + `DB_DATABASE`, the others as `DB_URL`.
- Go's and Rust's cache and session tables have another shape (timestamp expiration), so the companion keeps its own: `redis` and table-less session drivers stay, anything else becomes `file`. Only PHP workers read a paused PHP queue, and they share the file store.
- A generated PHP module's route is `/shops` (plural), outside its prefix `shop`: the main app forwards only below the prefix, so the guide says to put routes there and the e2e adds `/shop`.
- Go's and Rust's tests fake `php` with a script; Rust's console harness doesn't capture child output, so the script writes to a file.
- `module:migrate` checks migration names across languages by asking each companion (`MigrationNames::collect`). In a PHP companion it must not: the other languages' companions are the main app's, and their default paths are relative to the main app's folder. It checks only the PHP modules there.
