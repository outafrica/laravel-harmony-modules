---
title: Assets of Rust and Go modules come from the app's Vite build
scope: repo
status: active
touches:
  - src/Generators/CompanionGenerator.php
  - src/Commands/CompanionCommand.php
  - e2e/upload.go
  - e2e/upload.rs
---

Design: harmony docs/plans/2026-12-23-module-assets-design.md (approach A).

`CompanionGenerator::module()` writes the PHP module's `vite`, `assets/js/app` and `assets/sass/app` stubs (not for `--plain`), so `scripts/vite-module-loader.js` takes Rust and Go modules like PHP ones. `companion()` links `<companion>/public` to `public_path()` with a relative symlink, a junction on Windows if that fails. Laravel Go (`vite.New(cfg.App.PublicPath())`) and Laravel Rust (`laravel::view::vite`, `public_path("")`) then read the app's manifest and hot file with no code of ours. Setting `APP_BASE_PATH` instead was ruled out: it also moves the companion's storage and settings.

Assets are at `/build`, not below the module's prefix as the plan first said: a `public/<prefix>` folder makes nginx's `try_files $uri $uri/` and Apache answer the prefix itself.

An existing link, or a public folder with files, is left alone; an empty folder becomes the link. `module:companion` warns when the companion's public isn't the app's. Laravel's `Filesystem::deleteDirectory` deletes links without following them, so tests that delete `modules/.runtime` don't empty the app's public folder.

The e2e writes a fake `public/build/manifest.json` (CI has no Node build), adds `/api/<prefix>/assets` routes that render the tags, and fetches the script from the app's own server.
