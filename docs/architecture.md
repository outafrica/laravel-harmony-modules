# Architecture

Laravel Harmony Modules splits a Laravel app into modules, and lets each module be written in PHP, Rust or Go. It is built from [nWidart/laravel-modules](https://github.com/nWidart/laravel-modules) 13.6.1, and keeps its PHP classes and their `Nwidart\Modules` namespace. What it adds is everything needed for modules in Rust and Go.

## The pieces

| Part | Where | What it does |
| --- | --- | --- |
| Module repository | `src/FileRepository.php`, `src/Module.php`, `src/ModuleManifest.php` | Finds the modules in `Modules/`, reads each one's `module.json`, and knows its language |
| Activators | `src/Activators` | Record which modules are enabled, in a file or the database |
| Commands | `src/Commands` | `module:make`, `module:migrate`, `module:seed`, `module:test` and the rest. For a module in Rust or Go, they run the matching command in its companion |
| Companions | `src/Companion.php`, `Modules/.runtime/rust`, `Modules/.runtime/go` | A small Laravel Rust or Laravel Go app in the user's project, which runs all the modules of its language |
| Serving | `src/Commands/ServeCommand.php` | `module:serve` starts the companions and keeps them running |
| Forwarding | `src/Support/CompanionRoutes.php`, `src/Http/ForwardToCompanion.php` | Passes web requests for a Rust or Go module to its companion, and its answer back |
| Shared login | `src/Support/SharedLogin.php`, `module:companion` | Connects the companions to [laravel-harmony](https://github.com/outafrica/laravel-harmony), so a login counts in every language |
| Rust crate | `rust/` | Used by Rust companions: protects the companion, and runs module migrations with a `down` |
| Go module | `go/` | The same for Go companions |

The Rust and Go code isn't published to crates.io or the Go proxy. Generated companions use it from the app's `vendor` folder, so it always has the same version as the PHP package.

## A web request to a Rust or Go module

```
browser ──► PHP app ──► ForwardToCompanion ──► companion on 127.0.0.1:8701 (Rust)
                                          └──► companion on 127.0.0.1:8702 (Go)
```

1. The PHP app registers a route for each enabled Rust or Go module, under the module's prefix, such as `/payments` and `/api/payments`.
2. `ForwardToCompanion` checks that the module is still enabled and not in PHP, and that the path has no `.` or `..` segment that could reach another module. Otherwise it answers 404.
3. It builds the request for the companion:
   - It drops headers that belong to one connection, and every `Forwarded`, `X-Forwarded-*` and `X-Module-*` header the visitor sent.
   - It sets `X-Forwarded-For`, `-Host`, `-Proto` and `-Port` from what PHP knows about the visitor.
   - It adds `X-Module-Secret`, an HMAC-SHA256 of a fixed text, keyed with the app's `APP_KEY`.
   - Uploads, which PHP has already taken apart, are put together again.
4. It sends the request to `http://127.0.0.1:<port>`, never through a proxy, so the secret doesn't leave the machine. It follows no redirects, and gives up after 60 seconds without data.
5. The companion refuses any request without the right secret, with 421, comparing it in constant time. It then removes the header, so a module can't show or log it, and trusts forwarded headers from `127.0.0.1` only.
6. The module answers. PHP streams the answer back. If the companion isn't running, or answers 421, the visitor gets 503.

PHP middleware doesn't run for these requests. Each module checks who may see a page itself.

## Commands for a Rust or Go module

`module:migrate`, `module:seed`, `module:test` and the other commands check the module's language in `module.json`. For Rust or Go, they run the companion's own command of the same name, or `cargo test` and `go test` in the module's folder. The companion gets only an allowlist of settings from the app: its name, key, address, environment, debug setting and default database, and `PATH`, `HOME` and `TMPDIR`.

## Making a module

`module:make --lang=rust` or `--lang=go` writes the module from the stubs in `src/Commands/stubs`, and adds it to its companion's list of modules. `module:delete` removes it from the list. Both leave the rest of the companion as the user changed it.

## The shared login

With laravel-harmony installed in the PHP app, `module:companion` adds its Rust or Go package to the companions, and passes them the session, password, Sanctum and Passport settings. laravel-harmony then decides who is logged in, in every language. Its own [architecture](https://github.com/outafrica/laravel-harmony/blob/main/docs/architecture.md) explains how.

The security reasoning behind this design is in the [assurance case](assurance-case.md).
