---
title: A Rust app as the main app, with Go modules in a companion
scope: repo
status: active
touches:
  - rust/src/main_app.rs
  - rust/src/forward.rs
  - rust/src/commands.rs
  - rust/src/status.rs
  - e2e/rustapp.py
---

Design: harmony docs/plans/2026-12-23-go-rust-apps-design.md (approach A). The mirror of the Go main app (go/main.go and friends).

- `Modules::default()` is the main app, `Modules::companion()` a companion. `MainApp::new` runs in the provider's `config`, which has the `Env`; a bad `MODULES_STATUSES` table name or `module.json` stops the app at boot.
- Forwarding goes right after `TrustHosts` with `MiddlewareConfig::replace(group[TrustHosts::new(), Forward])`. Providers register before the app's own `with_middleware`, and `replace` keeps the position, so an app's `trust_hosts(...)` later replaces only TrustHosts and keeps Forward behind it. MiddlewareGroup has no insert-after.
- Laravel Rust keeps its HMAC helper and `.env` reader private: the secret uses `hmac`/`sha2`/`hex`, and the companion's environment reads `.env` with `dotenvy`, from the working folder, where Laravel Rust reads it (not `APP_BASE_PATH`; Laravel Go does the same).
- `DATABASE_URL` for SQLite differs: Laravel Rust decodes the path, Laravel Go takes it as written (see `src/Support/DatabaseUrl.php`). The Rust app decodes it for its Go companion. The e2e app's folder has a space, so this matters there.
- A table store is created by the first `module:enable`/`module:disable` (no dynamic migrations in Laravel Rust); until then a missing table means nothing is listed.
- `MAIN` (a static) gives `laravel_harmony_modules::enabled` the main app's store and compiled-in modules when `MODULES_STATUSES` is empty.
- `cargo build` alone fails (database feature with no driver); build with `cargo test --no-run`, which adds sqlite.
- Child output isn't captured by Laravel Rust's console test harness, so the tests' fake companion writes what it ran to a file.
- `queue:pause` needs a cache that every process shares; the e2e gives the Rust app `CACHE_STORE=database`, which Go accepts too (Go rejects `file`), and creates the cache tables from `e2e/cache/` first: Laravel Go and Laravel Rust store `expiration` as a timestamp, Laravel PHP's migration as an integer, which PostgreSQL and MySQL refuse.
