# module:make in a Rust main app

- Part 4 of `module:make` in Rust and Go main apps. The generator is `rust/src/make/`: `text.rs` (stubs, `Str` names, the singular port), `manifest.rs` (a port of `Versions` and `CompanionGenerator::goMod()`), `mod.rs` (the command, module files, the Go companion, the app's own list).
- `Str::singular()` is Doctrine Inflector's English rules. Rather than copy them by hand, `scripts/generator-data.php` dumps them, `Versions::DEFAULTS` and `GO_RESERVED` into `resources/generator.json`; `sync-stubs.sh` copies it into `rust/stubs` and `go/stubs`, CI regenerates and compares it, and the framework updater reruns both. Rust's and Go's regex have no lookaround: the one rule with a lookbehind (`([ti])a(?<!regatta)$`) gets an `unless` pattern, and the script fails on any new lookaround.
- Laravel gives `Media` → `Medium` and `Data` → `Data`; the test table holds Laravel's own answers, not guesses.
- A module in Rust is compiled into the app, so it is listed in the app's `Cargo.toml` between the same marks as the companion's, and in `src/modules.rs`, which `main.rs` adds with `providers.add(modules::modules())`. An app without the marks is refused with the two lines to add, before anything is written.
- Versions: Rust keys come from the app's `Cargo.toml` (it builds the modules, so they must match it), Go keys from `generator.json`'s defaults, the package from `CARGO_PKG_VERSION`, and laravel-harmony from the app's `Cargo.lock`.
- `--lang=php` runs `<MODULES_PHP_COMPANION or php> artisan module:make ... --no-interaction` in the PHP companion's folder, which must exist.
- Console errors go to stderr: tests use `assert_error_output_contains`.
