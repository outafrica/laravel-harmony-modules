---
title: One version of Rust, Go and Laravel per language
scope: repo
status: active
touches:
  - src/Support/Versions.php
  - src/Companion.php
  - src/Generators/CompanionGenerator.php
  - config/config.php
---

`modules.versions` holds rust, laravel-rust, go and laravel-go. The stubs take them as `$RUST_VERSION$`, `$LARAVEL_RUST$`, `$GO_VERSION$` and `$LARAVEL_GO$`. `Companion::for()` reads the companion's and each module's `Cargo.toml` or `go.mod` and throws `CompanionNotConfigured::versions()` when one asks for another version, so every command that reaches a companion stops with the same message, as for the shared login check there.

PHP needs nothing: PHP modules' `composer.json` files are merged into the app's by `wikimedia/composer-merge-plugin`, so Composer already refuses two versions.

Without the check, Rust compiles two copies of Laravel Rust (modules are path dependencies of the companion, one `Cargo.lock`) and fails with a type mismatch that names no module. Go silently takes the highest `go.laravel.com` any module asks for. A Cargo workspace would let Cargo refuse, but members must sit inside the workspace folder and modules sit beside the companion.

The manifests are read with patterns for the four lines only, not a TOML parser. A Laravel Rust requirement passes when its caret range is the project's ("0.3", "^0.3", "0.3.2"). Go versions must match exactly. `module:companion` rewrites only those lines (`Versions::write`); `module:make` doesn't touch other modules' manifests.
