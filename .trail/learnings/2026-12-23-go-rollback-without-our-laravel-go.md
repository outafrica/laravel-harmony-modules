---
title: Go modules roll back with the released Laravel Go
scope: repo
status: active
touches:
  - go/migrations.go
  - go/modules.go
  - src/Generators/CompanionGenerator.php
  - src/Commands/stubs/go
  - e2e/login.sh
---

Laravel Go no longer takes outside pull requests, so `Down` on `db.Migration` (laravel/go-framework PR 680) will not come from us. The Go package now has its own `modules.Migration` (Name, Run, Down, NoTransaction), given by a module's `Migrations()` method. `Register` hands them to Laravel without `Down`, so Laravel's `migrate` and `migrate:status` keep running them. Only rollback and reset are ours, in `go/migrations.go`, ported from the branch of Laravel Go that had them.

Ruled out: a separate migrations table for Go modules (Laravel's `migrate:status` and PHP's `module:migrate-status` would stop seeing them), and keeping the fork (no release will ever have it).

A rollback takes the same lock as Laravel Go's `migrate`: `pg_advisory_xact_lock(0x6c61726176656c)` in its own transaction on PostgreSQL, `get_lock('laravel_migrations:<database>')` on MySQL and MariaDB, none on SQLite, where each migration's transaction re-checks the record. Laravel keeps both private. `TestTheLockIsLaravels` checks them against Laravel's `migrate` on the databases in `MODULES_TEST_POSTGRES_URL` and `MODULES_TEST_MYSQL_URL`, which the Go CI job sets; run it before moving to a new Laravel Go release.

`ProhibitDestructiveCommands` is on the package, because released Laravel Go has no such config field. A generated companion doesn't set it: PHP checks `Module::prohibitDestructiveCommands()` before it hands a command over. Released Laravel Go can't prohibit its own `migrate:fresh`, so `e2e/login.sh` drops laravel-harmony's check of that for both languages. It also rewrites laravel-harmony's two e2e Go modules, which still set `Down` on `db.Migration`, until laravel-harmony moves off the fork too.
