# e2e/login.sh once laravel-harmony's e2e runs on this package

laravel-harmony PR 22 moved its e2e onto this package: it pins a commit of it, its Go and Rust modules use
`modules.Migration` and `laravel_harmony_modules::migrations!`, its `config/modules.php` names the companions, and
its `setup.sh`, `serve.sh` and `rollback.php` already go through `module:exec`, `module:serve` and
`module:migrate-rollback`. So `login.sh` no longer writes its own scripts or patches theirs. It swaps the pin for a
path repository of this checkout, and remakes the Rust and Go modules and companions with `module:make` and
`module:companion`. Shop and the PHP companion stay as they are: the login job runs only the PHP app, which runs
Shop itself, with Shop disabled.

- Their `serve.sh` builds the Go companion with a plain `go build`, so `login.sh` runs `go mod tidy` in the generated
  companion first.
- Payments needs laravel-harmony with the `redis` feature.
- To try `login.sh` without running the e2e, run a copy inside `e2e/`. From anywhere else `$e2e/..` is not this
  repository, the archive of this checkout comes out empty, and Composer quietly installs the release from Packagist
  instead.
