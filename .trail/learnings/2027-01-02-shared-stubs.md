# Copies of the stubs in the Rust and Go packages

- Part 3 of `module:make` in Rust and Go main apps: the Rust and Go generators render the same stubs as PHP's `CompanionGenerator`, so their output can match PHP's byte for byte.
- crates.io packages only files under `rust/`, and `//go:embed` only reaches files under `go/`, so each package has a committed copy, made by `scripts/sync-stubs.sh` from `src/Commands/stubs`. The script lists the stubs by name: a new stub that Rust or Go needs must be added there.
- The CI check is in the "PHPStan and Pint" job: it runs the script and fails on any change or new file under `rust/stubs` or `go/stubs`.
- `scripts/` was used rather than the plan's `bin/`, as the repository already keeps its scripts there.
- Nothing embeds the copies yet: Rust's `include_str!` and Go's `//go:embed` come with the generators that use them, so clippy's dead-code lint doesn't fire.
