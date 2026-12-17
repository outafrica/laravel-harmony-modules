# CONTRIBUTING

Contributions are welcome, and are accepted via pull requests.
Please review these guidelines before submitting any pull requests.

Everyone taking part follows the [code of conduct](CODE_OF_CONDUCT.md). How decisions are made is in [GOVERNANCE.md](GOVERNANCE.md), and how the code fits together in [the architecture](docs/architecture.md).

## Process

1. Fork the project
1. Create a new branch
1. Code, test, commit and push
1. Open a pull request detailing your changes.

Report security vulnerabilities privately, as described in [SECURITY.md](SECURITY.md). Do not open a public issue or pull request for them.

## Guidelines

* Format the code with `composer lint` (Pint).
* Run `composer check` before opening a pull request.
* Every fix comes with a test that fails without it, and every new feature comes with tests, in each language it touches.
* A change to how requests reach Rust and Go modules, or to the companion secret, also updates the [assurance case](docs/assurance-case.md).
* Commit messages must follow [Conventional Commits](#commit-messages).

## Setup

Clone your fork, then install the dev dependencies:
```bash
composer install
```
## Code style

Format the code with [Pint](https://laravel.com/docs/pint):
```bash
composer lint
```
GitHub checks the style of every pull request. To check it without changing files, run `composer lint:check`.

Go code follows `gofmt`, and Rust code follows `rustfmt` with the settings in `rust/rustfmt.toml`. GitHub checks both.

## Before opening a pull request

```bash
composer check
```
This runs `composer lint:check`, `composer analyse`, and `composer test`. GitHub runs them too, with the Go and Rust tests and the scripts in `e2e`.

## Benchmarks

Run the benchmark when your change touches the boot path, the repository or scan, the manifest, the providers, or the stubs. It builds two throwaway Laravel apps, one for the base and one for your checkout, each with N modules from its own `module:make`. It then times fresh processes, alternating base and head:

* `boot`: HTTP boot, uncached.
* `boot-cached`: HTTP boot after `php artisan optimize`.
* `module-list`: `php artisan module:list`.

```bash
composer bench                                  # quick: 10, 100 and 500 modules, 10 runs, about 3 minutes
composer bench -- --profile=heavy               # adds a table for modules with routes, views, migrations, config and lang files
composer bench -- --full                        # every step, scenario and profile, about 12 minutes
composer bench -- --base=v13.5.0 --steps=100    # compare against a tag, at one step
```
Options go after `--`. By default the base is the merge-base with `origin/main` and the head is the current checkout, uncommitted changes included. See the header of `benchmarks/bench.php` for all options.

The report is Markdown on stdout. A row is `REGRESSION` or `faster` only when the median changes by at least 3% and by at least twice the larger side's IQR (as a percentage of its median). Anything else is `within noise`. Memory, included files, and providers are exact differences.

Compare base and head from the same run only. Numbers differ between machines, and a busy machine widens the IQR and hides small changes.

## Tests

Run all tests:
```bash
composer test
```

Run static analysis with PHPStan:
```bash
composer analyse
```

Rewrite the snapshot files after an intended change to generated output, then review the diff:
```bash
composer update-snapshots
```
To limit it to one test file, run `composer update-snapshots -- tests/Commands/Make/ControllerMakeCommandTest.php`.

Check coverage (needs Xdebug or PCOV). The HTML report is written to `build/coverage`:
```bash
composer test-coverage
```

## Commit messages

Commit messages follow [Conventional Commits](https://www.conventionalcommits.org/en/v1.0.0/). GitHub checks the subject line of every commit in a pull request (merge commits are skipped). Add a line to "Unreleased" in [CHANGELOG.md](CHANGELOG.md) for a change that users notice. [RELEASING.md](RELEASING.md) explains releases.

Format: `type(scope): description`. The scope is optional and lowercase.

| Type | Use for |
| --- | --- |
| `feat` | A new feature, command, or option |
| `fix` | A bug fix |
| `perf` | A performance improvement |
| `refactor` | A code change that is neither a fix nor a feature |
| `docs` | Documentation only |
| `test` | Tests only |
| `build` | Composer, dependencies, packaging |
| `ci` | GitHub Actions workflows |
| `chore` | Other maintenance |
| `style` | Formatting only |
| `revert` | Reverting an earlier commit |

Examples:

```text
feat(make): add module:make-foo command
fix(migrations): honour --pretend on module:migrate-rollback
docs: explain the activator config
test(commands): cover module:enable with --all
revert: feat(make): add module:make-foo command
```

A breaking change adds `!` after the type or scope, for example `feat(config)!: rename the scan.paths key`. Describe it in a `BREAKING CHANGE:` footer in the commit body.

To fix commit messages already pushed to your branch, reword them with `git rebase -i` and force-push.
