# Assurance case

This page argues why Laravel Harmony Modules meets its security requirements. It covers what the package must guarantee, what it trusts, how the design meets each requirement, and which common weaknesses it counters, with the evidence for each claim. How the parts fit together is in [the architecture](architecture.md).

The PHP module system comes from nWidart/laravel-modules, and works as it does there. This case is about what this package adds: modules in Rust and Go, the companions that run them, and passing requests to them.

## Claim

A module in Rust or Go answers only requests that came through the PHP app, sees the visitor as the PHP app saw them, and runs with no more of the app's settings than it needs.

## Security requirements

1. **Only the PHP app reaches a companion.** Nobody else, on the same machine or elsewhere, can send a request to a Rust or Go module directly.
2. **A visitor can't change what the app tells a module.** Faked forwarded headers, a forged companion secret, or a path with `..` don't change who the visitor is, where they came from, or which module answers.
3. **The companion secret stays secret.** It doesn't reach visitors, modules, logs, or other machines, and it doesn't give away `APP_KEY`.
4. **Commands affect only the module they name.** A migration or rollback for one module doesn't touch the app's other migrations.
5. **Companions get only the settings they need.**

## Trust boundaries

| Trusted | Not trusted |
| --- | --- |
| The PHP app, its `APP_KEY`, and the machine it runs on | Everything a visitor sends: paths, headers, cookies, bodies, uploads |
| The modules' own code, which the app's developers write | Any program other than the PHP app that connects to a companion's port |
| Laravel PHP, Laravel Rust and Laravel Go | Requests a companion receives without the right secret |

A module's code runs with the companion's rights, as a PHP module's code runs with the app's. The package doesn't sandbox modules from each other. Their authors are trusted like the rest of the app's code.

## How the design meets each requirement

**1. Only the PHP app reaches a companion**

- Companions listen on `127.0.0.1` only, so other machines can't connect.
- Every request must carry `X-Module-Secret`. Rust and Go compare it in constant time, and refuse with 421 when it is wrong or missing. A companion started without a secret refuses everything ([Rust](../rust/src/companion.rs), [Go](../go/modules.go)).
- So another program on the same machine can't use a companion without knowing `APP_KEY`.

**2. A visitor can't change what the app tells a module**

- The PHP app drops every `Forwarded`, `X-Forwarded-*` and `X-Module-*` header the visitor sent, and the headers that belong to one connection. It then sets the forwarded headers itself ([ForwardToCompanion](../src/Http/ForwardToCompanion.php)).
- Companions trust forwarded headers only from `127.0.0.1`.
- Paths with a `.` or `..` segment, also when encoded, get a 404, so they can't reach another module than the one the route is for. The address always starts with `/`, so it can't name another host.
- A disabled module, or one now in PHP, gets a 404 even with cached routes.
- Companions get the app's `APP_URL`, and in production Laravel Rust and Laravel Go refuse requests for any other host.

**3. The companion secret stays secret**

- It is an HMAC-SHA256 of a fixed text, keyed with `APP_KEY`, so it doesn't reveal `APP_KEY`.
- Requests to a companion never go through a proxy, and follow no redirects.
- The companion removes the header before a module sees the request, so a module can't show or log it.

**4. Commands affect only the module they name**

- A migration path registered with `..` that leads out of a module's folder isn't taken for that module's own, so rolling back a module doesn't roll back the app's migrations. A module folder reached through a symlink is still found.
- `prohibitDestructiveCommands()` stops rollbacks and resets in Rust and Go too, as it does in PHP.

**5. Companions get only the settings they need**

- A companion gets an allowlist from the app: its name, key, address, environment, debug setting and default database, and `PATH`, `HOME` and `TMPDIR`. Nothing else from `.env` is passed unless the developer adds it.
- Database settings that a companion can't follow, such as a certificate or a socket, stop it with a message, instead of connecting without them.

## Secure design principles applied

| Principle | Where |
| --- | --- |
| Fail-safe defaults | No secret means every request is refused. A companion that doesn't answer means 503, not a fallback |
| Complete mediation | Every request to a companion is checked for the secret. Every forwarded request has its headers rebuilt |
| Least privilege | Companions get an allowlist of settings, and listen on the local machine only |
| Economy of mechanism | One shared secret derived with HMAC-SHA256, and the frameworks' own proxy trust |
| Open design | The code and its tests are public. Security rests only on `APP_KEY` |

## Common weaknesses countered

| Weakness | Countered by |
| --- | --- |
| CWE-22, path traversal | `.` and `..` segments refused, also when encoded. Module migration paths that lead outside the module aren't taken as its own |
| CWE-290 and CWE-348, trusting forwarded or spoofable headers | Visitor's forwarded headers dropped and rebuilt. Companions trust only `127.0.0.1` |
| CWE-306, missing authentication for a critical function | Companions refuse every request without the secret |
| CWE-208, timing attacks on the secret | Constant-time comparison in Rust (`subtle`) and Go (`crypto/subtle`) |
| CWE-200 and CWE-532, exposing the secret | Header removed before the module runs. No proxy, no redirects |
| CWE-918, server-side request forgery | The address sent to the companion always starts with `/`, so it can't name another host |
| CWE-444, request smuggling | Headers for one connection, `Content-Length` and `Transfer-Encoding` are dropped, and Guzzle sends the body again |

## Evidence

- [Unit tests](../tests/Http/ForwardToCompanionTest.php) for faked forwarded headers, and Rust and Go tests that companions refuse requests without the secret.
- [e2e/run.sh](../e2e/run.sh) makes a real app with modules in all three languages, and sends real requests to them, including attempts to get past the secret. [e2e/login.sh](../e2e/login.sh) runs laravel-harmony's login tests and attacks against generated modules.
- Static analysis on every change: PHPStan at level 6, clippy with `-D warnings`, and `go vet`, and dependency audits with `composer audit`, `cargo audit` and govulncheck. Dependabot proposes updates every week.
- Security scanning on every change and every week: CodeQL's security queries on the Go and Rust code and on the workflows, and Semgrep's PHP, security and secrets rules on the PHP code.
- Test coverage measured on every change, counting what the module tests run in Rust and Go: at least 80% of lines or statements in each language.

## What this case doesn't cover

- **PHP middleware doesn't run** for requests to Rust and Go modules. Each module must check who may see a page itself.
- **Modules aren't isolated from each other.** All modules of one language share one companion.
- **The shared login** is laravel-harmony's, and its own [assurance case](https://github.com/outafrica/laravel-harmony/blob/main/docs/assurance-case.md) covers it.
- **No outside security review** has been done yet.
