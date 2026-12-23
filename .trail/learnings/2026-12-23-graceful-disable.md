---
title: Graceful disable of Rust and Go modules
scope: repo
status: active
touches:
  - src/Commands/Actions/DisableCommand.php
  - src/Commands/Actions/EnableCommand.php
  - src/Support/ModuleQueue.php
  - src/Companion.php
  - go/status.go
  - rust/src/status.rs
---

Second part of graceful disable; the first is in 2026-12-23-database-activator.md.

A module's queue is its name in lower case. `module:disable` runs `queue:pause <queue>` in the companion and `module:enable` runs `queue:continue`. Both frameworks keep the pause flag in the default cache store, which is `memory` by default in both: a pause from the `module:disable` process then reaches no worker, and both warn and exit 0 (they refuse a store that keeps nothing). So the companion needs `CACHE_STORE=database` or `redis`. We don't set it for the companion, because that would change all of its caching. The status changes even when the pause fails; the command then warns and exits 1.

`--wait` sleeps the companion's `timeout` (no process can see another server's running requests), then polls reserved jobs from PHP, using the app's default queue connection. Laravel Go and Rust reserve jobs the way PHP does (`reserved_at` in the `jobs` table, a `queues:<name>:reserved` set in Redis), so PHP can count them, as long as the companion uses the same queue backend. The wait counts seconds slept rather than reading the clock, so `Sleep::fake()` ends it in tests.

A companion reads statuses through `MODULES_STATUSES`: `table:<name>` for the database activator on the default connection, `file:<path>` for the file activator, nothing otherwise (the check then says enabled). Go's `modules.Enabled(name)` returns a `When` check; Rust's `enabled(&connection, name)` is used inside a `when` closure. Both allow only `[A-Za-z0-9_]` table names, with an optional schema, in the SQL.

The companion doesn't check statuses on requests: only PHP can reach it (the secret), and PHP has just checked, so it would add a query per request for nothing.

Tests that disable a Rust or Go module now reach its companion: give them a fake companion command, or they start `cargo run`.
