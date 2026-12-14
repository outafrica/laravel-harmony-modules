//! A module written in Rust for the tests. It only has migrations.

use laravel::container::Registrar;
use laravel::foundation::ServiceProvider;

laravel_harmony_modules::migrations!(fn migrations = "database/migrations");

pub struct RefundsServiceProvider;

impl ServiceProvider for RefundsServiceProvider {
    fn register(&self, app: &mut Registrar) {
        migrations().register(app);
    }
}
