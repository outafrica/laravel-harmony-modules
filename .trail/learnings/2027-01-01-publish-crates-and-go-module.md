# Publishing the Rust crates and the Go module

- Part 1 of `module:make` in Rust and Go main apps: a Rust or Go root must install this package without Composer, so the crates go to crates.io and the Go package gets `go/v<version>` tags. laravel-harmony's release workflow was the model.
- Two crates: `laravel-harmony-modules-macros` has to be on crates.io before the main crate, which depends on it by version and path. `cargo package --workspace` verifies both together before either is published, with a local registry.
- The macros crate has no `laravel-rust` dependency, so `--features laravel-rust/database-sqlite` is passed only to the main crate; passing it to the macros crate fails.
- This repository uses SHA-1 object names, so `gitsign verify-tag` works here; laravel-harmony's SHA-256 repository needs `git verify-tag` instead. Don't copy that part.
- crates.io packages only files under the crate folder, so `rust/LICENSE.md` and `rust/macros/LICENSE.md` are copies of the root `LICENSE.md`. `readme = "../README.md"` is allowed: Cargo copies it in.
- The first publish of each crate is by hand, by the owner; the workflow stops with an error while crates.io answers 404 for a crate.
