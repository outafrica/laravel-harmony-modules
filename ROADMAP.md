# Roadmap

What Laravel Harmony Modules plans for the year to December 2027, and what it won't do. Plans change. Changes to this page go through a pull request.

## Planned

**Modules in Rust and Go**

- Support more commands for modules in Rust and Go, starting with the options that now stop with a message: `--database`, `--pretend` and `--subpath` on the migration commands.
- Move Go modules back to the released Laravel Go once it has `Down` on migrations. The [proposal](https://github.com/laravel/go-framework/pull/680) is open. Until then, generated `go.mod` files use the project's own copy of the framework.
- Support each new release of Laravel PHP, Laravel Rust and Laravel Go within a month of it coming out.

**Keeping up with nWidart/laravel-modules**

- Bring in fixes from nWidart/laravel-modules, so apps that switch from it keep the same behavior.

**Trust in the releases**

- Add security-focused static analysis: CodeQL for Go, Rust and the workflows, and Semgrep for PHP.
- Measure test coverage in all three languages, and raise it to at least 80% of statements.
- Sign releases, and document how to check them.
- Earn the OpenSSF Best Practices silver badge.

**People**

- Find a second maintainer, and reviewers for changes to how requests reach Rust and Go. See [GOVERNANCE.md](GOVERNANCE.md).

## Not planned

- **Languages other than PHP, Rust and Go.**
- **WebSockets to modules in Rust and Go.** Requests go through PHP, which can't pass them on.
- **Running PHP middleware for Rust and Go modules.** Each module checks who may see a page itself.
- **Companions reachable from other machines.** They listen on the same machine only, and answer only the PHP app.
- **Changing the `Nwidart\Modules` namespace.** Existing modules must keep working.
