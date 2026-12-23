---
title: Migration names checked across PHP, Rust and Go
scope: repo
status: active
touches:
  - src/Support/Migrations/MigrationNames.php
  - src/Commands/Database/MigrateCommand.php
  - src/Commands/ExecCommand.php
  - go/modules.go
  - rust/src/lib.rs
---

Every language records migrations in the one `migrations` table, so a second migration with a name that is already there is taken as run and its tables are never made. `module:migrate` now collects every name before anything migrates: the app's own and its packages' (Laravel's migrator paths that belong to no module), each PHP module's files (the same paths `module:migrate` uses), and what each companion's `module:migration-names` prints, one JSON object of module name to names. It runs in `executeModules`, so `--all`, `module:migrate-refresh` and `module:migrate-fresh` stop before any module migrates.

Ruled out: checking only when a migration is written (misses migrations copied between modules), and checking against the `migrations` table (a row doesn't say which module wrote it).

The check builds and runs each companion that has modules, even to migrate a PHP module. A language with modules but no companion stops the migrate with the companion error. A Rust module that uses Laravel's own `migrations!` macro can't say its names, so `module:migration-names` fails for it with the same message as the other commands. Laravel Go can't hide a command, so the names command is listed in both languages, with a description that says it is for `php artisan`.

The fake companion in `CompanionTest` answers `module:migration-names` with the names a test gives it, before it records the arguments, so `recorded('arguments')` is still the command under test.
