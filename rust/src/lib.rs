//! Adds modules to a Laravel Rust app by name, and runs or rolls back one module's migrations
//! with `module:migrate` and `module:migrate-rollback`.

// The macro names this crate by its full path, also here.
extern crate self as laravel_harmony_modules;

mod companion;
mod migrations;

use std::collections::BTreeMap;
use std::num::NonZeroUsize;
use std::ops::ControlFlow;
use std::path::Path;
use std::pin::Pin;
use std::process::Command;
use std::sync::OnceLock;

use laravel::config::{Config, Env};
use laravel::console::{Console, clap};
use laravel::container::{Container, Inject, Registrar};
use laravel::db::DatabaseManager;
use laravel::foundation::ServiceProvider;

pub use self::migrations::Migrations;
#[doc(hidden)]
pub use self::migrations::{Migration, Step};

/// Compiles a directory of migrations into the module, defining a function that returns
/// [`Migrations`].
///
/// It is `laravel::db::migrations!`, except that a migration may also have a `down`, which undoes
/// its `migrate`. `down` takes `&mut Transaction<'_>` or `&Connection`, as `migrate` does.
///
/// ```ignore
/// laravel_harmony_modules::migrations!(fn migrations = "database/migrations");
///
/// impl ServiceProvider for BlogServiceProvider {
///     fn register(&self, app: &mut Registrar) {
///         migrations().register(app);
///     }
/// }
/// ```
pub use laravel_harmony_modules_macros::migrations;

/// The modules written in Rust, by the names of their folders.
#[derive(Default)]
pub struct Modules {
    modules: Vec<(&'static str, Box<dyn Module>)>,
    prohibited: bool,
    companion: bool,
    /// What the main app sends with every request, read before the modules are registered.
    secret: OnceLock<String>,
}

impl Modules {
    /// The modules of a companion: an app beside the main one, which passes web requests on to it.
    ///
    /// It only answers requests that carry the secret in `MODULES_COMPANION_SECRET`, which
    /// `php artisan module:serve` sets, and answers none without one. It believes what the main app
    /// says about the visitor.
    #[must_use]
    pub fn companion() -> Self {
        Self {
            companion: true,
            ..Self::default()
        }
    }

    /// Makes `module:migrate-rollback` refuse to run, even with `--force`, as PHP's
    /// `Module::prohibitDestructiveCommands()` does. Laravel Rust's own `migrate:fresh` still runs.
    #[must_use]
    pub fn prohibit_destructive_commands(mut self, prohibit: bool) -> Self {
        self.prohibited = prohibit;
        self
    }

    /// Adds a module.
    #[must_use]
    pub fn with(mut self, name: &'static str, provider: impl ServiceProvider) -> Self {
        self.modules.push((name, Box::new(provider)));
        self
    }
}

/// A [`ServiceProvider`] of any type.
trait Module: Send + Sync {
    fn config(&self, config: &mut Config, env: &Env);
    fn register(&self, app: &mut Registrar);
    fn boot<'a>(&'a self, app: &'a Container) -> Pin<Box<dyn Future<Output = laravel::Result<()>> + Send + 'a>>;
}

impl<P: ServiceProvider> Module for P {
    fn config(&self, config: &mut Config, env: &Env) {
        ServiceProvider::config(self, config, env);
    }

    fn register(&self, app: &mut Registrar) {
        ServiceProvider::register(self, app);
    }

    fn boot<'a>(&'a self, app: &'a Container) -> Pin<Box<dyn Future<Output = laravel::Result<()>> + Send + 'a>> {
        Box::pin(ServiceProvider::boot(self, app))
    }
}

/// What each module registered. A module that used Laravel's own macro has `None`.
struct ModuleMigrations {
    modules: BTreeMap<&'static str, Option<Migrations>>,
    prohibited: bool,
}

impl ServiceProvider for Modules {
    fn config(&self, config: &mut Config, env: &Env) {
        if let Some(secret) = env.get::<String>("MODULES_COMPANION_SECRET") {
            self.secret.get_or_init(|| secret);
        }
        for (_, module) in &self.modules {
            module.config(config, env);
        }
    }

    fn register(&self, app: &mut Registrar) {
        let mut modules = BTreeMap::new();
        for (name, module) in &self.modules {
            modules.insert(*name, Migrations::registered_by(app, |app| module.register(app)));
        }
        app.instance(ModuleMigrations {
            modules,
            prohibited: self.prohibited,
        });
        if self.companion {
            companion::protect(app.middleware(), self.secret.get().cloned());
        }
        app.commands().add::<Migrate>();
        app.commands().add::<Rollback>();
    }

    async fn boot(&self, app: &Container) -> laravel::Result<()> {
        for (_, module) in &self.modules {
            module.boot(app).await?;
        }
        Ok(())
    }
}

/// Run one module's pending migrations.
///
/// Other modules' migrations stay pending.
#[derive(clap::Parser)]
#[command(name = "module:migrate")]
struct Migrate {
    #[command(flatten)]
    target: Target,
}

#[laravel::console::command]
impl Migrate {
    async fn handle(
        self,
        modules: Inject<ModuleMigrations>,
        manager: Inject<DatabaseManager>,
        console: &mut Console,
    ) -> laravel::Result<u8> {
        let migrations = match self.target.find(&modules, "module:migrate", None, console).await? {
            ControlFlow::Continue(migrations) => migrations,
            ControlFlow::Break(status) => return Ok(status),
        };

        let ran = migrations
            .migrate(&manager.default_connection()?, |name| {
                console.step(format!("Migrating `{name}`..."))
            })
            .await?;
        match ran {
            0 => console.info("No pending migrations found."),
            1 => console.success("1 migration ran."),
            count => console.success(format!("{count} migrations ran.")),
        }
        Ok(0)
    }
}

/// Undo the latest batch of one module's migrations.
///
/// Other modules' migrations stay, even those that ran in the same batch.
#[derive(clap::Parser)]
#[command(name = "module:migrate-rollback")]
struct Rollback {
    #[command(flatten)]
    target: Target,
    /// Undo this many of the module's migrations, instead of its latest batch.
    #[arg(long, value_name = "COUNT")]
    step: Option<NonZeroUsize>,
}

#[laravel::console::command]
impl Rollback {
    async fn handle(
        self,
        modules: Inject<ModuleMigrations>,
        manager: Inject<DatabaseManager>,
        console: &mut Console,
    ) -> laravel::Result<u8> {
        if modules.prohibited {
            console.warn("This command is prohibited from running in this environment.");
            return Ok(1);
        }
        let option = self.step.map(|step| format!("--step={step}"));
        let migrations = match self
            .target
            .find(&modules, "module:migrate-rollback", option, console)
            .await?
        {
            ControlFlow::Continue(migrations) => migrations,
            ControlFlow::Break(status) => return Ok(status),
        };

        let undone = migrations
            .rollback(&manager.default_connection()?, self.step, |name| {
                console.step(format!("Rolling back `{name}`..."))
            })
            .await?;
        match undone {
            0 => console.info("No migrations to roll back."),
            1 => console.success("1 migration rolled back."),
            count => console.success(format!("{count} migrations rolled back.")),
        }
        Ok(0)
    }
}

/// The module that a command is for.
#[derive(clap::Args)]
struct Target {
    /// The module's name, such as `Payments`.
    module: String,
    /// Run without asking for confirmation in production.
    #[arg(long)]
    force: bool,
}

impl Target {
    /// The module's migrations, once someone agrees in production. It breaks with the exit status
    /// when they don't, or when the module is in another language and its companion ran `command`.
    async fn find<'m>(
        &self,
        modules: &'m ModuleMigrations,
        command: &str,
        option: Option<String>,
        console: &mut Console,
    ) -> laravel::Result<ControlFlow<u8, &'m Migrations>> {
        let Some(migrations) = modules.modules.get(self.module.as_str()) else {
            return match language(&self.module) {
                Some(language) if language != "rust" => {
                    Ok(ControlFlow::Break(self.hand_over(&language, command, option)?))
                }
                _ => Err(laravel::Error::msg(format!(
                    "there's no module `{}` here; the modules are `{}`",
                    self.module,
                    modules.modules.keys().copied().collect::<Vec<_>>().join("`, `"),
                ))),
            };
        };
        let Some(migrations) = migrations else {
            return Err(laravel::Error::msg(format!(
                "the module `{}` has migrations from `laravel::db::migrations!`; use `laravel_harmony_modules::migrations!` \
                 and register them with `migrations().register(app)`",
                self.module,
            )));
        };
        if confirmed(self.force, console).await? {
            Ok(ControlFlow::Continue(migrations))
        } else {
            Ok(ControlFlow::Break(1))
        }
    }

    /// Run the same command in the companion that has the module, which asks in production and
    /// respects the prohibition itself.
    fn hand_over(&self, language: &str, command: &str, option: Option<String>) -> laravel::Result<u8> {
        let mut companion = Command::new(std::env::var("MODULES_RUNNER")?);
        companion.args(["exec", language, command, &self.module]).args(option);
        if self.force {
            companion.arg("--force");
        }
        let status = companion.status()?;
        Ok(status.code().and_then(|code| u8::try_from(code).ok()).unwrap_or(1))
    }
}

/// Asks in production, as Laravel's own `migrate` does, whose function isn't public.
async fn confirmed(force: bool, console: &mut Console) -> laravel::Result<bool> {
    if force || !laravel::config().app.env.is_production() {
        return Ok(true);
    }
    console.warn("The application is in production.");
    let confirmed = console
        .confirm("Are you sure you want to run this command?")
        .default(false)
        .await?;
    if !confirmed {
        console.info("Command cancelled.");
    }
    Ok(confirmed)
}

/// The language of a module, from its `module.json`. Only the main app knows the folder, so only it
/// hands a module over.
fn language(name: &str) -> Option<String> {
    if name.contains(['/', '\\']) || name.starts_with('.') {
        return None;
    }
    let folder = std::env::var_os("MODULES_PATH")?;
    let content = std::fs::read(Path::new(&folder).join(name).join("module.json")).ok()?;
    let module: serde_json::Value = serde_json::from_slice(&content).ok()?;
    Some(module["language"].as_str().unwrap_or("php").to_owned())
}
