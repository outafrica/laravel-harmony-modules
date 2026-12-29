# Laravel Go 0.6 renamed Middleware.Proxies

- Laravel Go v0.6.0 (2026-12-26) renamed `laravel.Middleware.Proxies` to `TrustedProxies`. The companion in `go/modules.go` sets it so that only forwarding headers from 127.0.0.1 are believed; `modules_test.go` checks that.
- This repo's scheduled CI did not catch it, because the Go job tests the pinned `go.mod`. laravel-harmony's scheduled e2e runs `go get go.laravel.com@latest`, and that is where it broke.
- The Go package's `go.mod`, `Versions::DEFAULTS`, `config/config.php`, the configuration docs page and `e2e/run.sh` all name the Laravel Go version: move them together. In the tests, the "newer version" examples must stay above the default (v0.8.0 now).
- Laravel Go has no GitHub releases; read the `Middleware` type on pkg.go.dev per version to see what changed.
- Laravel Go 0.6 also signs a login's fingerprint differently (the password hash and a two-factor identity, each after its length), while PHP and Laravel Rust 0.3 to 0.7 sign the hash alone. laravel-harmony's Go package converts it. Until that is on laravel-harmony's main, the shared login job checks out its `fix/laravel-go-fingerprint` branch: set `ref` back to `main` once it is merged.
