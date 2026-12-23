use laravel::Application;
use laravel::config::Env;
use laravel::config::database::ConnectionConfig;
use laravel::container::Registrar;
use laravel::db::{Connection, DatabaseManager};
use laravel::foundation::ServiceProvider;
use laravel::testing::MakesConsoleRequests;
use laravel_harmony_modules::Modules;

const POSTS: &str = "2026_01_02_000000_create_posts_table";
const COMMENTS: &str = "2026_01_01_000000_create_comments_table";
const VOTES: &str = "2026_01_03_000000_create_votes_table";
const AUDITS: &str = "2026_01_01_100000_create_audits_table";
const AUDIT_NOTES: &str = "2026_01_04_000000_create_audit_notes_table";

macro_rules! module {
    ($provider:ident, $migrations:ident, $folder:literal) => {
        laravel_harmony_modules::migrations!(fn $migrations = $folder);

        struct $provider;

        impl ServiceProvider for $provider {
            fn register(&self, app: &mut Registrar) {
                $migrations().register(app);
            }
        }
    };
}

module!(Blog, blog, "tests/fixtures/posts");
module!(Comments, comments, "tests/fixtures/comments");
module!(Audits, audits, "tests/fixtures/audits");
module!(Parents, parents, "tests/fixtures/rebuild");
module!(Fragile, fragile, "tests/fixtures/failing");

laravel::db::migrations!(fn plain = "tests/fixtures/plain");

/// Uses Laravel's own macro for some of its migrations.
struct Plain;

impl ServiceProvider for Plain {
    fn register(&self, app: &mut Registrar) {
        app.migrations().add(plain());
    }
}

fn application(environment: &str, modules: Modules) -> Application {
    Application::configure()
        .replace_env(Env::from_iter([("APP_ENV", environment)]))
        .with_config(|config, _| {
            let mut memory = ConnectionConfig::new("sqlite::memory:");
            memory.max_connections = 1;
            config.database.default = "primary".into();
            config.database.connections.insert("primary".into(), memory);
        })
        .with_providers(|providers| {
            providers.add(modules);
        })
        .create()
}

fn modules() -> Modules {
    Modules::default()
        .with("Blog", Blog)
        .with("Comments", Comments)
        .with("Audits", Audits)
}

async fn connection(app: &Application) -> laravel::Result<Connection> {
    app.boot().await?;
    app.resolve::<DatabaseManager>().await.default_connection()
}

/// The migrations that have run, with their batches.
async fn recorded(app: &Application) -> laravel::Result<Vec<(String, i64)>> {
    let rows = connection(app)
        .await?
        .query("SELECT migration, batch FROM migrations ORDER BY migration")
        .select()
        .await?;
    rows.iter()
        .map(|row| Ok((row.try_get("migration")?, row.try_get("batch")?)))
        .collect()
}

async fn tables(app: &Application) -> laravel::Result<Vec<String>> {
    let rows = connection(app)
        .await?
        .query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")
        .select()
        .await?;
    rows.iter().map(|row| row.try_get("name")).collect()
}

fn ran(migrations: &[(&str, i64)]) -> Vec<(String, i64)> {
    migrations
        .iter()
        .map(|(name, batch)| ((*name).to_owned(), *batch))
        .collect()
}

#[tokio::test]
async fn a_rollback_undoes_the_latest_batch_of_one_module() -> laravel::Result<()> {
    let app = application("testing", modules());
    app.command("migrate").await.assert_successful();

    app.command("module:migrate-rollback Comments")
        .await
        .assert_successful()
        .assert_error_output_contains("2 migrations rolled back.");
    assert_eq!(recorded(&app).await?, ran(&[(AUDITS, 1), (POSTS, 1), (AUDIT_NOTES, 1)]));
    assert_eq!(tables(&app).await?, ["audit_notes", "audits", "migrations", "posts"]);

    app.command("module:migrate-rollback Comments")
        .await
        .assert_successful()
        .assert_error_output_contains("No migrations to roll back.");
    Ok(())
}

#[tokio::test]
async fn a_rollback_leaves_the_later_batches_of_other_modules() -> laravel::Result<()> {
    let app = application("testing", modules());
    app.command("module:migrate Comments").await.assert_successful();
    app.command("module:migrate Blog").await.assert_successful();
    assert_eq!(recorded(&app).await?, ran(&[(COMMENTS, 1), (POSTS, 2), (VOTES, 1)]));

    app.command("module:migrate-rollback Comments")
        .await
        .assert_successful();
    assert_eq!(recorded(&app).await?, ran(&[(POSTS, 2)]));
    Ok(())
}

#[tokio::test]
async fn a_rollback_leaves_the_modules_own_earlier_batch() -> laravel::Result<()> {
    let app = application("testing", modules());
    app.command("module:migrate Comments").await.assert_successful();
    app.command("module:migrate-rollback Comments --step=1")
        .await
        .assert_successful();
    app.command("module:migrate Comments").await.assert_successful();
    assert_eq!(recorded(&app).await?, ran(&[(COMMENTS, 1), (VOTES, 2)]));

    app.command("module:migrate-rollback Comments")
        .await
        .assert_successful();
    assert_eq!(recorded(&app).await?, ran(&[(COMMENTS, 1)]));
    Ok(())
}

#[tokio::test]
async fn step_undoes_that_many_of_the_modules_migrations() -> laravel::Result<()> {
    let app = application("testing", modules());
    app.command("migrate").await.assert_successful();

    app.command("module:migrate-rollback Comments --step=1")
        .await
        .assert_successful();
    assert_eq!(
        recorded(&app).await?,
        ran(&[(COMMENTS, 1), (AUDITS, 1), (POSTS, 1), (AUDIT_NOTES, 1)])
    );

    app.command("module:migrate-rollback Comments --step=0")
        .await
        .assert_failed();
    Ok(())
}

#[tokio::test]
async fn migrate_runs_one_module_and_laravel_runs_the_rest() -> laravel::Result<()> {
    let app = application("testing", modules());

    app.command("module:migrate Comments")
        .await
        .assert_successful()
        .assert_error_output_contains("2 migrations ran.");
    assert_eq!(tables(&app).await?, ["comments", "migrations", "votes"]);
    app.command("module:migrate Comments")
        .await
        .assert_successful()
        .assert_error_output_contains("No pending migrations found.");

    app.command("migrate").await.assert_successful();
    assert_eq!(
        recorded(&app).await?,
        ran(&[(COMMENTS, 1), (AUDITS, 2), (POSTS, 2), (VOTES, 1), (AUDIT_NOTES, 2)])
    );
    Ok(())
}

#[tokio::test]
async fn nothing_is_undone_when_a_migration_has_no_down() -> laravel::Result<()> {
    let app = application("testing", modules());
    app.command("migrate").await.assert_successful();
    let before = (recorded(&app).await?, tables(&app).await?);

    app.command("module:migrate-rollback Audits")
        .await
        .assert_failed()
        .assert_error_output_contains(&format!(
            "nothing was rolled back, because migration `{AUDITS}` has no `down` function"
        ));
    assert_eq!((recorded(&app).await?, tables(&app).await?), before);

    // The latest one has a `down`.
    app.command("module:migrate-rollback Audits --step=1")
        .await
        .assert_successful();
    Ok(())
}

#[tokio::test]
async fn a_failed_down_changes_nothing() -> laravel::Result<()> {
    let app = application("testing", Modules::default().with("Fragile", Fragile));
    app.command("migrate").await.assert_successful();
    let before = (recorded(&app).await?, tables(&app).await?);

    app.command("module:migrate-rollback Fragile").await.assert_failed();
    assert_eq!((recorded(&app).await?, tables(&app).await?), before);
    Ok(())
}

#[tokio::test]
async fn rebuilding_a_table_keeps_the_rows_that_refer_to_it() -> laravel::Result<()> {
    let app = application("testing", Modules::default().with("Parents", Parents));
    app.command("module:migrate Parents").await.assert_successful();
    let connection = connection(&app).await?;
    connection
        .query("INSERT INTO parents (id, name) VALUES (1, 'Ann')")
        .statement()
        .await?;
    connection
        .query("INSERT INTO children (parent_id) VALUES (1)")
        .statement()
        .await?;

    app.command("module:migrate-rollback Parents --step=1")
        .await
        .assert_successful();
    assert_eq!(
        connection
            .query("SELECT count(*) FROM children")
            .scalar::<i64>()
            .await?,
        Some(1)
    );
    Ok(())
}

#[tokio::test]
async fn production_asks_first_and_a_prohibited_rollback_never_runs() -> laravel::Result<()> {
    let app = application("production", modules().prohibit_destructive_commands(true));
    app.command("module:migrate Blog --no-interaction")
        .await
        .assert_failed();
    assert!(tables(&app).await?.is_empty());
    app.command("module:migrate Blog --force").await.assert_successful();

    for command in ["module:migrate-rollback Blog", "module:migrate-rollback Blog --force"] {
        app.command(command)
            .await
            .assert_exit_code(1)
            .assert_error_output_contains("This command is prohibited from running in this environment.");
    }
    assert_eq!(recorded(&app).await?, ran(&[(POSTS, 1)]));
    Ok(())
}

#[tokio::test]
async fn a_module_with_laravels_macro_or_an_unknown_one_is_an_error() -> laravel::Result<()> {
    let app = application("testing", modules().with("Plain", Plain));

    for command in ["module:migrate Plain", "module:migrate-rollback Plain"] {
        app.command(command)
            .await
            .assert_failed()
            .assert_error_output_contains("laravel::db::migrations!");
    }
    app.command("module:migrate Missing")
        .await
        .assert_failed()
        .assert_error_output_contains("there's no module `Missing` here");
    assert!(tables(&app).await?.is_empty());

    // Laravel's own command still runs them all.
    app.command("migrate").await.assert_successful();
    assert!(tables(&app).await?.contains(&"plain".to_owned()));
    Ok(())
}

#[tokio::test]
async fn a_reset_undoes_every_batch_of_one_module_and_leaves_the_others() -> laravel::Result<()> {
    let app = application("testing", modules());
    app.command("module:migrate Comments").await.assert_successful();
    app.command("module:migrate Blog").await.assert_successful();
    app.command("module:migrate-rollback Comments --step=1")
        .await
        .assert_successful();
    app.command("module:migrate Comments").await.assert_successful();
    assert_eq!(recorded(&app).await?, ran(&[(COMMENTS, 1), (POSTS, 2), (VOTES, 3)]));

    app.command("module:migrate-reset Comments")
        .await
        .assert_successful()
        .assert_error_output_contains("2 migrations rolled back.");
    assert_eq!(recorded(&app).await?, ran(&[(POSTS, 2)]));
    assert_eq!(tables(&app).await?, ["migrations", "posts"]);

    app.command("module:migrate-reset Comments")
        .await
        .assert_successful()
        .assert_error_output_contains("No migrations to roll back.");
    Ok(())
}

#[tokio::test]
async fn a_prohibited_reset_never_runs() -> laravel::Result<()> {
    let app = application("production", modules().prohibit_destructive_commands(true));
    app.command("module:migrate Blog --force").await.assert_successful();

    app.command("module:migrate-reset Blog --force")
        .await
        .assert_exit_code(1)
        .assert_error_output_contains("This command is prohibited from running in this environment.");
    assert_eq!(recorded(&app).await?, ran(&[(POSTS, 1)]));
    Ok(())
}

#[tokio::test]
async fn status_lists_one_modules_migrations() -> laravel::Result<()> {
    let app = application("testing", modules());
    app.command("module:migrate-status Comments")
        .await
        .assert_successful()
        .assert_output_contains(COMMENTS)
        .assert_output_contains("pending");

    app.command("migrate").await.assert_successful();
    app.command("module:migrate-rollback Comments --step=1")
        .await
        .assert_successful();
    let status = app.command("module:migrate-status Comments").await;
    status
        .assert_successful()
        .assert_output_contains(COMMENTS)
        .assert_output_contains(VOTES)
        .assert_output_contains("ran")
        .assert_output_contains("pending")
        .assert_output_missing(POSTS);

    app.command("module:migrate-status Comments --json")
        .await
        .assert_successful()
        .assert_output_contains(&format!(
            r#"[{{"name":"{COMMENTS}","ran":true,"batch":1}},{{"name":"{VOTES}","ran":false,"batch":null}}]"#
        ));
    Ok(())
}

#[tokio::test]
async fn migration_names_lists_every_module() -> laravel::Result<()> {
    let app = application("testing", modules());
    app.command("module:migration-names")
        .await
        .assert_successful()
        .assert_output_contains(&format!(
            r#"{{"Audits":["{AUDITS}","{AUDIT_NOTES}"],"Blog":["{POSTS}"],"Comments":["{COMMENTS}","{VOTES}"]}}"#
        ));

    let app = application("testing", modules().with("Plain", Plain));
    app.command("module:migration-names")
        .await
        .assert_failed()
        .assert_error_output_contains("laravel::db::migrations!");
    Ok(())
}
