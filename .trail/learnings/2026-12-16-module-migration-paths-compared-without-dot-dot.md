---
title: A module's registered migration paths are compared without ".."
scope: repo
status: active
touches:
  - src/Migrations/Migrator.php
  - tests/Migrations/MigratorTest.php
---

`Migrator::getPaths()` decides which paths on Laravel's migrator belong to a module. It used to check that the text started with the module folder, so `__DIR__.'/../../../../database/migrations'` in a module provider counted as the module's own, and `module:migrate-rollback` dropped the app's tables. Paths are now compared with "." and ".." taken out, without reading the disk, because a registered path need not exist yet. Each path is also compared against the module folder's `realpath()`, since a provider's `__DIR__` gives the real folder when the module is reached through a symlink. A path that is itself a symlink out of the module still counts as inside; that was ruled out of scope.
