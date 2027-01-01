# Laravel Rust 0.7 and addresses with several segments

- Laravel Rust 0.7's `RequestGuard::user` takes `&mut Request`. Nothing in this package implements it, so moving to 0.7 only changed versions here; laravel-harmony's Sanctum and Passport guards changed their signature.
- `migrations!` uses hidden names of Laravel Rust, so the Rust crate allows `0.7` (any 0.7.x) and no later minor until its tests pass on it.
- The Rust and Go forwarders used to find a module by the first segment, or by `api/` and the second. An address in `routes.prefix` or `routes.also` with more segments, such as `auth/login`, was never found. Both now try the whole path, then drop its last segment until one matches, so the longest address wins. Keep the two the same: `find_in` in `rust/src/forward.rs` and `find` in `go/forward.go`, each with the same test cases.
- CI no longer tests with the Laravel Rust that has `down` (outafrica/rust-framework, branch `0.3-down`). That branch is 0.3, so on 0.7 Cargo ignores the patch. Laravel Rust 0.7 doesn't have `down` either. Add the step back with a branch on the Laravel Rust this crate uses, if one is made.
