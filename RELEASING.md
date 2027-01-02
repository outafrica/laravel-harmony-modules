# Releasing

The PHP, Rust and Go code has one version. Composer installs all of it from the `v<version>` tag. The Rust code is also published to crates.io, as `laravel-harmony-modules` and `laravel-harmony-modules-macros`, and the Go code to the Go proxy, from the `go/v<version>` tag, so that a Rust or Go app can install it without PHP.

## Set up once

1. **GitHub:** in Settings → Environments, the environment `release` needs a required reviewer and allows only the `main` branch.
2. **Packagist:** submit the repository's address at [packagist.org/packages/submit](https://packagist.org/packages/submit). Let Packagist's GitHub app update it.
3. **crates.io:** the first version of each crate must be published by hand. Sign in with `cargo login`, then, in the `rust` folder, run `cargo publish --package laravel-harmony-modules-macros`, then `cargo publish --package laravel-harmony-modules --features laravel-rust/database-sqlite` (Laravel Rust only builds with a database driver).
4. **crates.io again:** in each crate's Settings → Trusted Publishing, add this repository, the workflow `release.yml` and the environment `release`. You can then delete the token from step 3.

Go needs no account.

## Each release

1. Set the version in `rust/Cargo.toml` (twice: the package and its `macros` dependency), `rust/macros/Cargo.toml` and `Version` in `go/make.go`, which a Go main app's `module:make` writes into new modules (a Go test fails when it differs from `rust/Cargo.toml`). Run `cargo check --features laravel-rust/database-sqlite` in `rust` to update `Cargo.lock` (Laravel Rust only builds with a database driver).
2. Rename "Unreleased" in `CHANGELOG.md` to the version, such as `## 0.1.0`.
3. Merge to `main`.
4. In the Actions tab, run **Release** with that version, and approve it when asked.

It runs every test first. It then publishes the two crates to crates.io and signs the files crates.io serves, creates the `v<version>` tag that Packagist reads and the `go/v<version>` tag that Go reads, both signed with gitsign, and the GitHub release, attaches a source archive signed with Sigstore (see [SECURITY.md](SECURITY.md#verifying-a-release)), and waits until Packagist and the Go proxy list the version. It asks for approval twice: before crates.io, and before the tags.

A published version can't be changed or reused. If something is wrong, release a new one.
