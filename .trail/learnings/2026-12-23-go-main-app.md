---
title: A Go app as the main app, with Rust modules in a companion
scope: repo
status: active
touches:
  - go/companion.go
  - go/forward.go
  - go/commands.go
  - go/main.go
  - e2e/goapp.py
---

Design: harmony docs/plans/2026-12-23-go-rust-apps-design.md (approach A). Rust apps with Go modules come next, in rust/, mirroring this.

- `modules.New` (not `Companion`) is the main app. Settings are environment variables named like PHP's config (`MODULES_PATH`, `MODULES_STATUSES`, `MODULES_RUST_PORT`, `MODULES_RUST_COMPANION`, `MODULES_RUST_TIMEOUT`, `MODULES_RUST_COMPANION_PATH`).
- The companion's environment is the main app's own (`env.Export()` then `os.Environ()`), minus `PORT`, plus `SERVER_HOST`/`SERVER_PORT`, the secret (same HMAC of `APP_KEY` as PHP's `Companion::secret()`) and `MODULES_STATUSES`. PHP needs an allow-list because Rust rejects PHP's values; Go and Rust read the same names, so it doesn't. Settings made only in `Configure` don't reach the companion.
- A module that the statuses store doesn't list is disabled, as in PHP, where `module:make` records every module, except a module compiled into the Go app, which no command records: `enabled(..., unlisted)` and `mainApps` carry that. Without it, a new Go app's own modules would answer 404.
- The forwarding middleware also covers the app's own Go modules: their prefix answers 404 while disabled, so `module:disable` works without a restart. Their jobs are paused by running the app's own binary (`os.Executable()`) with `queue:pause`.
- `mainApps` is a package-level value (Enabled has no other way to know the main app's store). Tests that need it empty reset it, see `TestWithoutAStoreEveryModuleIsEnabled`.
- Laravel Go prints `Info`/`Success`/`Error` on standard error, and `Line` on standard output.
- The e2e Go app runs in `env -i` with only the settings it needs: `run.sh` exports `CACHE_STORE=file`, which Go rejects.
- `DATABASE_URL` for SQLite differs: Laravel Go takes the path as written, Laravel Rust decodes it (see `src/Support/DatabaseUrl.php`). The Go app encodes it for its Rust companion. The e2e app's folder has a space, which also has to be quoted in `go.mod`'s `replace` lines.
- Laravel Go reads `.env` from the working folder (not `APP_BASE_PATH`) and refuses PHP's `LOG_CHANNEL=stack` and `DB_CONNECTION=sqlite`, so the e2e Go app runs from its own folder with `MODULES_PATH`/`MODULES_STATUSES` pointing at the PHP app's. `queue:pause` needs a shared `CACHE_STORE=database`. Laravel Go's and Laravel Rust's database cache store `expiration` as a timestamp, Laravel PHP's migration as an integer (PostgreSQL refuses the mix, MySQL refuses some), so the e2e creates the tables from `e2e/cache/`, with the Go and Rust schema, not the skeleton's.
