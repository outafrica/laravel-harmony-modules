---
title: The Laravel Cloud guide is untested on purpose
scope: repo
status: active
touches:
  - docs/src/content/docs/guides/production/laravel-cloud.mdx
---

The maintainer chose not to run a trial on Laravel Cloud: the guide follows Cloud's documentation (read 2026-12-23) and says it is untested. Fix it from issues users raise, and remove the caution once someone confirms it works.

Facts it relies on, checked in code rather than on Cloud:
- Laravel Go (`config/config.go`, `serverFromEnv`) and Laravel Rust (`laravel-rust-core` `config/server.rs`) prefer `SERVER_HOST`/`SERVER_PORT` to Cloud's `PORT` and `::`. `Companion` always passes both, so companions stay on 127.0.0.1 and their own ports on Cloud.
- `Companion::start()` resolves a relative program path from the companion's folder, so `MODULES_GO_COMPANION=./companion` works, and setting it also turns off the Go build step.

Not known: Cloud's CPU architecture (the build reads `uname -m`), whether the PHP image has a C linker for Rust, and how long a Rust build takes against the 15-minute limit. Building in CI is the documented fallback. No package code was added for Cloud: the design's build option waits until users show it's needed.
