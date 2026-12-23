---
title: The database activator, and routes for disabled Rust and Go modules
scope: repo
status: active
touches:
  - src/Activators/DatabaseActivator.php
  - src/Commands/StatusesTableCommand.php
  - src/Support/CompanionRoutes.php
---

First part of graceful disable (design: harmony docs/plans/2026-12-23-graceful-disable-design.md). The second part adds module queues, a schedule check in the Go and Rust packages that reads this table, and `module:disable --wait`.

`DatabaseActivator` reads the whole table once and keeps it until `refresh()`. Octane's `RequestReceived` and the queue's `JobProcessing` call `refresh()`, through string event names, so Octane need not be installed. Names compare in lower case, as the repository does. A cache store was ruled out: a cache flush would change statuses at random, and companions would need PHP's cache serialisation.

A `QueryException` on read falls back to the statuses file, so the app still boots (and `migrate` still runs) before the table exists. Writes throw with the commands to run instead. Every write also puts a copy in the statuses file, because `scripts/vite-module-loader.js` and `module:update-phpunit-coverage` read the file directly.

`CompanionRoutes` now registers disabled Rust and Go modules too, enabled ones first. A disabled module with a bad or taken prefix is skipped rather than stopping the app. `ForwardToCompanion` already answered 404 for a disabled module, so the status is decided per request, also with cached routes.

`module:statuses-table` extends Laravel's `MigrationGeneratorCommand`, like `session:table`. Its stub copies the statuses file into the table.
