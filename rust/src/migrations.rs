//! Migrations that can be undone. Laravel Rust only runs migrations forward, so this has a runner of
//! its own, which keeps to Laravel's `migrations` table and its rules for transactions.

use std::cell::RefCell;
use std::num::NonZeroUsize;

use laravel::container::Registrar;
#[doc(hidden)]
pub use laravel::db::__Step as Step;
use laravel::db::{Connection, Driver, Transaction};

thread_local! {
    /// What the module being registered has registered so far.
    static REGISTERED: RefCell<Migrations> = RefCell::default();
}

/// Laravel's own record of a migration. Laravel Rust 0.3.0 takes a name and a step; a Laravel Rust with
/// `down` also takes the step that undoes it, and then Laravel's own `migrate:rollback` can undo it too.
fn new_migration<Arguments, New: NewMigration<Arguments>>(new: New, migration: &Migration) -> laravel::db::__Migration {
    new.call(migration.name, migration.step, migration.down)
}

/// `laravel::db::__Migration::__new`, with either of the two signatures. `Arguments` tells the two apart.
trait NewMigration<Arguments> {
    fn call(self, name: &'static str, step: Step, down: Option<Step>) -> laravel::db::__Migration;
}

impl<New: FnOnce(&'static str, Step) -> laravel::db::__Migration> NewMigration<(&'static str, Step)> for New {
    fn call(self, name: &'static str, step: Step, _down: Option<Step>) -> laravel::db::__Migration {
        self(name, step)
    }
}

impl<New: FnOnce(&'static str, Step, Option<Step>) -> laravel::db::__Migration>
    NewMigration<(&'static str, Step, Option<Step>)> for New
{
    fn call(self, name: &'static str, step: Step, down: Option<Step>) -> laravel::db::__Migration {
        self(name, step, down)
    }
}

/// A module's migrations, from [`migrations!`](crate::migrations!).
#[derive(Clone, Debug, Default)]
pub struct Migrations {
    laravel: laravel::db::Migrations,
    migrations: Vec<Migration>,
}

impl Migrations {
    #[doc(hidden)]
    #[must_use]
    pub fn __new(build: u64, unit_tests: bool, migrations: Vec<Migration>) -> Self {
        let laravel = migrations
            .iter()
            .map(|migration| new_migration(laravel::db::__Migration::__new, migration))
            .collect();
        Self {
            laravel: laravel::db::Migrations::__new(build, unit_tests, laravel),
            migrations,
        }
    }

    /// Adds the migrations to the app, from a module's
    /// [`register`](laravel::foundation::ServiceProvider::register). Laravel's `migrate` runs them
    /// with the app's own.
    pub fn register(self, app: &mut Registrar) {
        app.migrations().add(self.laravel.clone());
        REGISTERED.with_borrow_mut(|registered| {
            registered.laravel.add(self.laravel);
            registered.migrations.extend(self.migrations);
        });
    }

    /// Runs `register` and returns the migrations that it registered.
    ///
    /// Fails with `None` when some came from `laravel::db::migrations!`, which doesn't say what
    /// they are.
    pub(crate) fn registered_by(app: &mut Registrar, register: impl FnOnce(&mut Registrar)) -> Option<Self> {
        // Set the others aside, so that what is there afterwards is this module's own.
        let others = std::mem::take(app.migrations());
        REGISTERED.take();
        register(app);
        let own = std::mem::replace(app.migrations(), others);
        let registered = REGISTERED.take();
        let complete = format!("{own:?}") == format!("{:?}", registered.laravel);
        app.migrations().add(own);
        complete.then_some(registered)
    }

    /// Runs the pending migrations in one new batch, and returns how many ran. Calls `starting`
    /// with the name of each one first.
    ///
    /// # Errors
    ///
    /// Fails when a migration fails. The ones before it stay.
    pub async fn migrate(&self, connection: &Connection, mut starting: impl FnMut(&str)) -> laravel::Result<usize> {
        if !connection.schema().has_table("migrations").await? {
            connection
                .schema()
                .create("migrations", |table| {
                    table.increments("id");
                    table.string("migration");
                    table.integer("batch");
                })
                .await?;
        }
        let ran = ran(connection).await?;
        let batch = ran.iter().map(|(_, batch)| *batch).max().unwrap_or(0) + 1;
        let mut pending: Vec<&Migration> = self
            .migrations
            .iter()
            .filter(|migration| !ran.iter().any(|(name, _)| name == migration.name))
            .collect();
        pending.sort_by_key(|migration| migration.name);
        for migration in &pending {
            starting(migration.name);
            run(connection, migration.step, Record::Insert(migration.name, batch))
                .await
                .map_err(|error| error.context(format!("migration `{}` failed", migration.name)))?;
        }
        Ok(pending.len())
    }

    /// Undoes migrations with their `down`, latest first, and returns how many it undid: that many
    /// `steps`, or with `None`, the latest batch among these migrations. Calls `starting` with the
    /// name of each one first.
    ///
    /// # Errors
    ///
    /// Fails before it undoes anything when one of them has no `down`. When a `down` fails, what
    /// was undone before it stays undone.
    pub async fn rollback(
        &self,
        connection: &Connection,
        steps: Option<NonZeroUsize>,
        mut starting: impl FnMut(&str),
    ) -> laravel::Result<usize> {
        let undo = self.undoable(&ran(connection).await?, steps)?;
        for (name, down) in &undo {
            starting(name);
            run(connection, *down, Record::Delete(name))
                .await
                .map_err(|error| error.context(format!("rolling back migration `{name}` failed")))?;
        }
        Ok(undo.len())
    }

    /// Undoes every one of these migrations that has run, latest first, whatever its batch, and
    /// returns how many it undid. Calls `starting` with the name of each one first.
    ///
    /// # Errors
    ///
    /// As [`rollback`](Self::rollback).
    pub async fn reset(&self, connection: &Connection, starting: impl FnMut(&str)) -> laravel::Result<usize> {
        let ran = ran(connection).await?;
        let own = ran.iter().filter(|(name, _)| self.has(name)).count();
        match NonZeroUsize::new(own) {
            Some(steps) => self.rollback(connection, Some(steps), starting).await,
            None => Ok(0),
        }
    }

    /// Each of these migrations by name, with the batch it ran in, or `None` when it is pending.
    ///
    /// # Errors
    ///
    /// Fails when the `migrations` table can't be read.
    pub async fn status(&self, connection: &Connection) -> laravel::Result<Vec<(&'static str, Option<i64>)>> {
        let ran = ran(connection).await?;
        let mut status: Vec<_> = self
            .migrations
            .iter()
            .map(|migration| {
                let batch = ran
                    .iter()
                    .find(|(name, _)| name == migration.name)
                    .map(|(_, batch)| *batch);
                (migration.name, batch)
            })
            .collect();
        status.sort_by_key(|(name, _)| *name);
        Ok(status)
    }

    /// The names of these migrations, in name order.
    pub(crate) fn names(&self) -> Vec<&'static str> {
        let mut names: Vec<_> = self.migrations.iter().map(|migration| migration.name).collect();
        names.sort_unstable();
        names
    }

    fn has(&self, name: &str) -> bool {
        self.migrations.iter().any(|migration| migration.name == name)
    }

    /// The migrations that a rollback undoes, latest first, with their `down` steps.
    fn undoable(
        &self,
        ran: &[(String, i64)],
        steps: Option<NonZeroUsize>,
    ) -> laravel::Result<Vec<(&'static str, Step)>> {
        let mut latest = None;
        let mut undoable = Vec::new();
        for (name, batch) in ran.iter().rev() {
            let Some(migration) = self.migrations.iter().find(|migration| migration.name == name) else {
                continue;
            };
            let done = match steps {
                Some(steps) => undoable.len() == steps.get(),
                None => *latest.get_or_insert(*batch) != *batch,
            };
            if done {
                break;
            }
            let Some(down) = migration.down else {
                return Err(laravel::Error::msg(format!(
                    "nothing was rolled back, because migration `{name}` has no `down` function"
                )));
            };
            undoable.push((migration.name, down));
        }
        Ok(undoable)
    }
}

/// One migration, created by [`migrations!`](crate::migrations!).
#[doc(hidden)]
#[derive(Clone, Copy, Debug)]
pub struct Migration {
    name: &'static str,
    step: Step,
    down: Option<Step>,
}

impl Migration {
    #[doc(hidden)]
    #[must_use]
    pub const fn __new(name: &'static str, step: Step, down: Option<Step>) -> Self {
        Self { name, step, down }
    }
}

/// The names and batches of the migrations that have run, oldest first.
async fn ran(connection: &Connection) -> laravel::Result<Vec<(String, i64)>> {
    if !connection.schema().has_table("migrations").await? {
        return Ok(Vec::new());
    }
    let rows = connection
        .query("SELECT migration, batch FROM migrations ORDER BY batch, migration")
        .use_write_connection()
        .select()
        .await?;
    rows.iter()
        .map(|row| Ok((row.try_get("migration")?, row.try_get("batch")?)))
        .collect()
}

/// The change to the `migrations` table that goes with a step.
#[derive(Clone, Copy)]
enum Record<'a> {
    Insert(&'a str, i64),
    Delete(&'a str),
}

impl Record<'_> {
    async fn write(self, tx: &mut Transaction<'_>) -> laravel::Result<()> {
        match self {
            Self::Insert(name, batch) => {
                laravel::db::query!(tx, "INSERT INTO migrations (migration, batch) VALUES ({name}, {batch})")
                    .insert()
                    .await?;
            }
            Self::Delete(name) => {
                laravel::db::query!(tx, "DELETE FROM migrations WHERE migration = {name}")
                    .delete()
                    .await?;
            }
        }
        Ok(())
    }
}

/// Runs a step and records it. In a transaction step, both commit together.
async fn run(connection: &Connection, step: Step, record: Record<'_>) -> laravel::Result<()> {
    match step {
        Step::Transaction(step) => {
            let callback = async |tx: &mut Transaction<'_>| {
                step(tx).await?;
                record.write(tx).await
            };
            // As in Laravel: on SQLite, rebuilding a table must not delete the rows that refer to it.
            // The references are checked before the commit.
            if connection.driver() == Driver::Sqlite {
                connection.schema().without_foreign_key_constraints(callback).await
            } else {
                connection.transaction(callback).await
            }
        }
        Step::Connection(step) => {
            step(connection).await?;
            connection.transaction(async |tx| record.write(tx).await).await
        }
    }
}
