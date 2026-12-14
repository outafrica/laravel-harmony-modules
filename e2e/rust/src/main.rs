//! The companion that runs the test modules written in Rust.

use laravel_harmony_modules::Modules;

fn main() -> std::process::ExitCode {
    laravel::Application::configure()
        .with_providers(|providers| {
            providers.add(
                Modules::default()
                    .with("Payments", module_payments::PaymentsServiceProvider)
                    .with("Refunds", module_refunds::RefundsServiceProvider),
            );
        })
        .run()
}
