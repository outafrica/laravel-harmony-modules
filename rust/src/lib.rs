//! Adds modules to a Laravel Rust app by name, with commands for one module: `module:migrate`,
//! `module:migrate-rollback`, `module:migrate-reset`, `module:migrate-status` and `module:seed`.
//!
//! In a main app, made with `Modules::default()`, the modules in Go run in a companion beside it.
//! It reads every `module.json` in `Modules/` (or `MODULES_PATH`), forwards each Go module's
//! addresses to the companion, and adds `module:serve`, `module:exec`, `module:enable`,
//! `module:disable` and `module:list`. The settings are environment variables named like PHP's
//! config: `MODULES_STATUSES`, `MODULES_GO_PORT`, `MODULES_GO_COMPANION`, `MODULES_GO_TIMEOUT` and
//! `MODULES_GO_COMPANION_PATH`.

// The macro names this crate by its full path, also here.
extern crate self as laravel_harmony_modules;

mod commands;
mod companion;
mod forward;
mod main_app;
mod make;
mod migrations;
mod status;

use std::collections::BTreeMap;
use std::num::NonZeroUsize;
use std::ops::ControlFlow;
use std::pin::Pin;
use std::sync::{Arc, OnceLock};

use laravel::config::{Config, Env};
use laravel::console::{Console, clap};
use laravel::container::{Container, Inject, Registrar};
use laravel::db::DatabaseManager;
use laravel::foundation::ServiceProvider;

pub use self::migrations::Migrations;
#[doc(hidden)]
pub use self::migrations::{Migration, Step};
pub use self::status::enabled;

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
///
/// `Modules::default()` is a main app, which runs the modules in Go in a companion;
/// [`Modules::companion`] is a companion of another main app.
#[derive(Default)]
pub struct Modules {
    modules: Vec<(&'static str, &'static str, Box<dyn Module>)>,
    prohibited: bool,
    companion: bool,
    /// What the main app sends with every request, read before the modules are registered.
    secret: OnceLock<String>,
    /// This app as a main app, read before the modules are registered. A companion has none.
    main: OnceLock<Arc<main_app::MainApp>>,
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

    /// Makes `module:migrate-rollback` and `module:migrate-reset` refuse to run, even with `--force`, as PHP's
    /// `Module::prohibitDestructiveCommands()` does. Laravel Rust's own `migrate:fresh` still runs.
    #[must_use]
    pub fn prohibit_destructive_commands(mut self, prohibit: bool) -> Self {
        self.prohibited = prohibit;
        self
    }

    /// Adds a module. Its seeders are the `#[seeder]` functions of the provider's crate.
    #[must_use]
    pub fn with<P: ServiceProvider>(mut self, name: &'static str, provider: P) -> Self {
        let crate_name = std::any::type_name::<P>().split("::").next().unwrap_or_default();
        self.modules.push((name, crate_name, Box::new(provider)));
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

/// What each module registered, by its name.
struct Registered {
    modules: BTreeMap<&'static str, Own>,
    prohibited: bool,
    main: Option<Arc<main_app::MainApp>>,
}

/// One module: its crate, and its migrations. A module that used Laravel's own macro has `None`.
struct Own {
    crate_name: &'static str,
    migrations: Option<Migrations>,
}

impl Own {
    fn migrations(&self, module: &str) -> laravel::Result<&Migrations> {
        self.migrations.as_ref().ok_or_else(|| {
            laravel::Error::msg(format!(
                "the module `{module}` has migrations from `laravel::db::migrations!`; use `laravel_harmony_modules::migrations!` \
                 and register them with `migrations().register(app)`",
            ))
        })
    }
}

impl ServiceProvider for Modules {
    fn config(&self, config: &mut Config, env: &Env) {
        if let Some(secret) = env.get::<String>("MODULES_COMPANION_SECRET") {
            self.secret.get_or_init(|| secret);
        }
        for (_, _, module) in &self.modules {
            module.config(config, env);
        }
        if !self.companion {
            let own = self.modules.iter().map(|(name, _, _)| *name).collect();
            let main = main_app::MainApp::new(config, env, own)
                .unwrap_or_else(|error| panic!("laravel-harmony-modules can't read the modules: {error}"));
            self.main.get_or_init(|| Arc::new(main));
        }
    }

    fn register(&self, app: &mut Registrar) {
        let mut modules = BTreeMap::new();
        for (name, crate_name, module) in &self.modules {
            let migrations = Migrations::registered_by(app, |app| module.register(app));
            modules.insert(*name, Own { crate_name, migrations });
        }
        let main = self.main.get().cloned();
        app.instance(Registered {
            modules,
            prohibited: self.prohibited,
            main: main.clone(),
        });
        app.instance(commands::Main(main.clone()));
        if self.companion {
            companion::protect(app.middleware(), self.secret.get().cloned());
        }
        if let Some(main) = main {
            // Forward as soon as the host is checked, before the session starts. A host list the app
            // sets later replaces only TrustHosts, and keeps this behind it.
            app.middleware().replace(
                laravel::http::MiddlewareGroup::new()
                    .with(laravel::http::middleware::TrustHosts::new())
                    .with(forward::Forward::new(&main)),
            );
            app.commands().add::<commands::Serve>();
            app.commands().add::<commands::Exec>();
            app.commands().add::<commands::Enable>();
            app.commands().add::<commands::Disable>();
            app.commands().add::<commands::List>();
            app.commands().add::<make::Make>();
        }
        app.commands().add::<Migrate>();
        app.commands().add::<Rollback>();
        app.commands().add::<Reset>();
        app.commands().add::<Status>();
        app.commands().add::<Seed>();
        app.commands().add::<Names>();
    }

    async fn boot(&self, app: &Container) -> laravel::Result<()> {
        for (_, _, module) in &self.modules {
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
    #[command(flatten)]
    force: Force,
}

#[laravel::console::command]
impl Migrate {
    async fn handle(
        self,
        modules: Inject<Registered>,
        manager: Inject<DatabaseManager>,
        console: &mut Console,
    ) -> laravel::Result<u8> {
        let own = match self
            .target
            .find(&modules, "module:migrate", self.force.options())
            .await?
        {
            ControlFlow::Continue(own) => own,
            ControlFlow::Break(status) => return Ok(status),
        };
        let migrations = own.migrations(&self.target.module)?;
        if !self.force.confirmed(console).await? {
            return Ok(1);
        }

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
    #[command(flatten)]
    force: Force,
    /// Undo this many of the module's migrations, instead of its latest batch.
    #[arg(long, value_name = "COUNT")]
    step: Option<NonZeroUsize>,
}

#[laravel::console::command]
impl Rollback {
    async fn handle(
        self,
        modules: Inject<Registered>,
        manager: Inject<DatabaseManager>,
        console: &mut Console,
    ) -> laravel::Result<u8> {
        if prohibited(&modules, console) {
            return Ok(1);
        }
        let mut options = self.force.options();
        options.extend(self.step.map(|step| format!("--step={step}")));
        let own = match self.target.find(&modules, "module:migrate-rollback", options).await? {
            ControlFlow::Continue(own) => own,
            ControlFlow::Break(status) => return Ok(status),
        };
        let migrations = own.migrations(&self.target.module)?;
        if !self.force.confirmed(console).await? {
            return Ok(1);
        }

        let undone = migrations
            .rollback(&manager.default_connection()?, self.step, |name| {
                console.step(format!("Rolling back `{name}`..."))
            })
            .await?;
        rolled_back(undone, console);
        Ok(0)
    }
}

/// Undo every one of a module's migrations that has run.
///
/// Other modules' migrations stay, even those that ran in the same batches.
#[derive(clap::Parser)]
#[command(name = "module:migrate-reset")]
struct Reset {
    #[command(flatten)]
    target: Target,
    #[command(flatten)]
    force: Force,
}

#[laravel::console::command]
impl Reset {
    async fn handle(
        self,
        modules: Inject<Registered>,
        manager: Inject<DatabaseManager>,
        console: &mut Console,
    ) -> laravel::Result<u8> {
        if prohibited(&modules, console) {
            return Ok(1);
        }
        let own = match self
            .target
            .find(&modules, "module:migrate-reset", self.force.options())
            .await?
        {
            ControlFlow::Continue(own) => own,
            ControlFlow::Break(status) => return Ok(status),
        };
        let migrations = own.migrations(&self.target.module)?;
        if !self.force.confirmed(console).await? {
            return Ok(1);
        }

        let undone = migrations
            .reset(&manager.default_connection()?, |name| {
                console.step(format!("Rolling back `{name}`..."))
            })
            .await?;
        rolled_back(undone, console);
        Ok(0)
    }
}

/// List one module's migrations, and whether each has run.
#[derive(clap::Parser)]
#[command(name = "module:migrate-status")]
struct Status {
    #[command(flatten)]
    target: Target,
    /// Print the status as one JSON list, for `php artisan module:migrate-status --json`.
    #[arg(long)]
    json: bool,
}

#[laravel::console::command]
impl Status {
    async fn handle(
        self,
        modules: Inject<Registered>,
        manager: Inject<DatabaseManager>,
        console: &mut Console,
    ) -> laravel::Result<u8> {
        let options = self.json.then(|| "--json".to_owned()).into_iter().collect();
        let own = match self.target.find(&modules, "module:migrate-status", options).await? {
            ControlFlow::Continue(own) => own,
            ControlFlow::Break(status) => return Ok(status),
        };
        let status = own
            .migrations(&self.target.module)?
            .status(&manager.default_connection()?)
            .await?;

        if self.json {
            let list: Vec<_> = status
                .iter()
                .map(|(name, batch)| serde_json::json!({ "name": name, "ran": batch.is_some(), "batch": batch }))
                .collect();
            console.line(serde_json::to_string(&list)?);
        } else if status.is_empty() {
            console.info("No migrations found.");
        } else {
            let rows = status.iter().map(|(name, batch)| {
                let status = if batch.is_some() { "ran" } else { "pending" };
                [
                    (*name).to_owned(),
                    batch.map(|batch| batch.to_string()).unwrap_or_default(),
                    status.to_owned(),
                ]
            });
            console.table(["Migration", "Batch", "Status"], rows);
        }
        Ok(0)
    }
}

/// List every module's migration names as JSON, for `php artisan module:migrate`.
///
/// PHP checks that no two migrations in any language share a name, since every language records
/// them in one `migrations` table.
#[derive(clap::Parser)]
#[command(name = "module:migration-names")]
struct Names;

#[laravel::console::command]
impl Names {
    async fn handle(self, modules: Inject<Registered>, console: &mut Console) -> laravel::Result<u8> {
        let mut list = BTreeMap::new();
        for (name, own) in &modules.modules {
            list.insert(*name, own.migrations(name)?.names());
        }
        console.line(serde_json::to_string(&list)?);
        Ok(0)
    }
}

/// Run one module's seeders: its default seeder, or the one that `--class` names.
///
/// A module's seeders are the `#[seeder]` functions of its crate. They run in one transaction, so a
/// failure keeps nothing that they wrote.
#[derive(clap::Parser)]
#[command(name = "module:seed")]
struct Seed {
    #[command(flatten)]
    target: Target,
    #[command(flatten)]
    force: Force,
    /// The seeder to run, instead of the module's `#[seeder(default)]`.
    #[arg(long, value_name = "SEEDER")]
    class: Option<String>,
}

#[laravel::console::command]
impl Seed {
    async fn handle(self, modules: Inject<Registered>, console: &mut Console) -> laravel::Result<u8> {
        let mut options = self.force.options();
        options.extend(self.class.as_ref().map(|class| format!("--class={class}")));
        let own = match self.target.find(&modules, "module:seed", options).await? {
            ControlFlow::Continue(own) => own,
            ControlFlow::Break(status) => return Ok(status),
        };
        let module = &self.target.module;
        let seeders: Vec<&laravel::db::__Seeder> = laravel::__inventory::iter::<laravel::db::__Seeder>
            .into_iter()
            .filter(|seeder| seeder.crate_name == own.crate_name)
            .collect();
        let seeder = match &self.class {
            Some(class) => seeders.iter().find(|seeder| seeder.name == class).ok_or_else(|| {
                let names: Vec<_> = seeders.iter().map(|seeder| seeder.name).collect();
                laravel::Error::msg(format!(
                    "seeder `{class}` isn't in the module `{module}`; its seeders are `{}`",
                    names.join("`, `")
                ))
            })?,
            None => match seeders.iter().find(|seeder| seeder.default) {
                Some(seeder) => seeder,
                None => {
                    console.info(format!("The module `{module}` has no `#[seeder(default)]`."));
                    return Ok(0);
                }
            },
        };
        if !self.force.confirmed(console).await? {
            return Ok(1);
        }

        console.step(format!("Seeding `{}`...", seeder.name));
        laravel::db::transaction(async |_| (seeder.run)().await).await?;
        console.success("Database seeded.");
        Ok(0)
    }
}

/// The module that a command is for.
#[derive(clap::Args)]
struct Target {
    /// The module's name, such as `Payments`.
    module: String,
}

/// `--force`, for a command that asks in production.
#[derive(clap::Args)]
struct Force {
    /// Run without asking for confirmation in production.
    #[arg(long)]
    force: bool,
}

impl Force {
    /// The option to pass on to a companion.
    fn options(&self) -> Vec<String> {
        self.force.then(|| "--force".to_owned()).into_iter().collect()
    }

    /// Asks in production, as Laravel's own `migrate` does, whose function isn't public.
    async fn confirmed(&self, console: &mut Console) -> laravel::Result<bool> {
        if self.force || !laravel::config().app.env.is_production() {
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
}

impl Target {
    /// The module, or the exit status of its companion when it is in another language and the
    /// companion ran `command` with the options. Only a main app knows the other modules.
    async fn find<'m>(
        &self,
        modules: &'m Registered,
        command: &str,
        options: Vec<String>,
    ) -> laravel::Result<ControlFlow<u8, &'m Own>> {
        if let Some(own) = modules.modules.get(self.module.as_str()) {
            return Ok(ControlFlow::Continue(own));
        }
        if let Some(main) = &modules.main
            && let Some(module) = main.found.iter().find(|module| module.name == self.module)
            && module.language != "rust"
            && main.companions.contains_key(&module.language)
        {
            // The companion asks in production and respects the prohibition itself.
            let mut arguments = vec![command.to_owned(), module.name.clone()];
            arguments.extend(options);
            return Ok(ControlFlow::Break(main.run(&module.language, &arguments).await?));
        }
        Err(laravel::Error::msg(format!(
            "there's no module `{}` here; the modules are `{}`",
            self.module,
            modules.modules.keys().copied().collect::<Vec<_>>().join("`, `"),
        )))
    }
}

/// Whether the commands that undo migrations are prohibited. Says so when they are.
fn prohibited(modules: &Registered, console: &mut Console) -> bool {
    if modules.prohibited {
        console.warn("This command is prohibited from running in this environment.");
    }
    modules.prohibited
}

fn rolled_back(undone: usize, console: &mut Console) {
    match undone {
        0 => console.info("No migrations to roll back."),
        1 => console.success("1 migration rolled back."),
        count => console.success(format!("{count} migrations rolled back.")),
    }
}
