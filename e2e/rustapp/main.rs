//! A Laravel Rust app for the e2e: Payments, written in Rust, is compiled in, and Blog, written in Go, runs beside it in
//! the companion that ./rustapp module:serve starts. run.sh copies this file into a new crate.

use laravel_harmony_modules::Modules;

fn main() -> std::process::ExitCode {
    laravel::Application::configure()
        .with_providers(|providers| {
            providers.add(Modules::default().with("Payments", module_payments::PaymentsServiceProvider));
        })
        .run()
}
