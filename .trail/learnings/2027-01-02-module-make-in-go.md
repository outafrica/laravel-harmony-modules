# module:make in a Go main app

- Part 5 of `module:make` in Rust and Go main apps: `go/make.go` (the command, module files, the Rust companion, the app's own list), `go/make_text.go` (embedded stubs, `Str` names, the singular port) and `go/make_manifest.go` (a port of `Versions` and `goMod()`). It mirrors `rust/src/make/`; the tests hold the same cases, with Laravel's own singulars.
- The design named the generated function `modules()`, but in `package main` that clashes with the `modules` import of this package, so the app's `modules.go` has `allModules()`, and `main.go` passes `allModules()...` to `modules.New`.
- In the app's own `go.mod` only the `modules/<name>` lines are ours. A companion's `goMod()` also strips the laravel-harmony require line, which login() writes back; in the app that line is the developer's, so `rootGoMod` leaves it.
- Versions: Go keys come from the app's `go.mod`, Rust keys from `generator.json`'s defaults, the package from the `Version` constant (a test compares it with `rust/Cargo.toml`, and RELEASING.md lists it), laravel-harmony from the app's `go.mod`.
- Go's `regexp` reads generator.json's `${1}` replacements and `(?i)` as Rust's regex does; `strings.NewReplacer` with the tokens longest first does what PHP's `strtr` does.
- `laraveltest`'s `cfg.App.BasePath` puts the app in a temp folder; the statuses file and `Modules` follow it.
