# Releasing

The PHP, Rust and Go code is one Composer package with one version. Generated modules use the Rust and Go code from `vendor`, so nothing goes to crates.io.

## Set up once

1. **GitHub:** in Settings → Environments, the environment `release` needs a required reviewer and allows only the `main` branch.
2. **Packagist:** submit the repository's address at [packagist.org/packages/submit](https://packagist.org/packages/submit). Let Packagist's GitHub app update it.

## Each release

1. Set the version in `rust/Cargo.toml` (twice: the package and its `macros` dependency) and `rust/macros/Cargo.toml`. Run `cargo check` in `rust` to update `Cargo.lock`.
2. Rename "Unreleased" in `CHANGELOG.md` to the version, such as `## 0.1.0`.
3. Merge to `main`.
4. In the Actions tab, run **Release** with that version, and approve it when asked.

It runs every test first. It then creates the tag that Packagist reads, signed with gitsign, and the GitHub release, attaches a source archive signed with Sigstore (see [SECURITY.md](SECURITY.md#verifying-a-release)), and waits until Packagist lists the version.

A published version can't be changed or reused. If something is wrong, release a new one.
