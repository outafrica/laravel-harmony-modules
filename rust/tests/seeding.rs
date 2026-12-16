//! `module:seed`, with seeders of its own, since a module's seeders are the ones in its crate.

use laravel::Application;
use laravel::config::Env;
use laravel::config::database::ConnectionConfig;
use laravel::container::Registrar;
use laravel::db::{self, DatabaseManager, seeder};
use laravel::foundation::ServiceProvider;
use laravel::testing::MakesConsoleRequests;
use laravel_harmony_modules::Modules;

laravel_harmony_modules::migrations!(fn posts = "tests/fixtures/posts");

struct Blog;

impl ServiceProvider for Blog {
    fn register(&self, app: &mut Registrar) {
        posts().register(app);
    }
}

#[seeder(default)]
async fn blog_database_seeder() -> laravel::Result<()> {
    first_post().await?;
    db::query!("INSERT INTO posts (id) VALUES (2)").insert().await?;
    Ok(())
}

#[seeder]
async fn first_post() -> laravel::Result<()> {
    db::query!("INSERT INTO posts (id) VALUES (1)").insert().await?;
    Ok(())
}

#[seeder]
async fn broken() -> laravel::Result<()> {
    db::query!("INSERT INTO posts (id) VALUES (3)").insert().await?;
    Err(laravel::Error::msg("broken on purpose"))
}

fn application(environment: &str) -> Application {
    Application::configure()
        .replace_env(Env::from_iter([("APP_ENV", environment)]))
        .with_config(|config, _| {
            let mut memory = ConnectionConfig::new("sqlite::memory:");
            memory.max_connections = 1;
            config.database.default = "primary".into();
            config.database.connections.insert("primary".into(), memory);
        })
        .with_providers(|providers| {
            providers.add(Modules::default().with("Blog", Blog));
        })
        .create()
}

async fn posts_in(app: &Application) -> laravel::Result<Vec<i64>> {
    app.boot().await?;
    let rows = app
        .resolve::<DatabaseManager>()
        .await
        .default_connection()?
        .query("SELECT id FROM posts ORDER BY id")
        .select()
        .await?;
    rows.iter().map(|row| row.try_get("id")).collect()
}

#[tokio::test]
async fn seed_runs_the_modules_default_seeder_and_the_ones_it_calls() -> laravel::Result<()> {
    let app = application("testing");
    app.command("module:migrate Blog").await.assert_successful();

    app.command("module:seed Blog")
        .await
        .assert_successful()
        .assert_error_output_contains("Database seeded.");
    assert_eq!(posts_in(&app).await?, [1, 2]);
    Ok(())
}

#[tokio::test]
async fn class_names_another_seeder_of_the_module() -> laravel::Result<()> {
    let app = application("testing");
    app.command("module:migrate Blog").await.assert_successful();

    app.command("module:seed Blog --class=first_post")
        .await
        .assert_successful();
    assert_eq!(posts_in(&app).await?, [1]);

    app.command("module:seed Blog --class=missing")
        .await
        .assert_failed()
        .assert_error_output_contains("seeder `missing` isn't in the module `Blog`");
    Ok(())
}

#[tokio::test]
async fn a_failing_seeder_keeps_nothing_it_wrote() -> laravel::Result<()> {
    let app = application("testing");
    app.command("module:migrate Blog").await.assert_successful();

    app.command("module:seed Blog --class=broken")
        .await
        .assert_failed()
        .assert_error_output_contains("broken on purpose");
    assert!(posts_in(&app).await?.is_empty());
    Ok(())
}

#[tokio::test]
async fn production_asks_before_seeding() -> laravel::Result<()> {
    let app = application("production");
    app.command("module:migrate Blog --force").await.assert_successful();

    app.command("module:seed Blog --no-interaction").await.assert_failed();
    assert!(posts_in(&app).await?.is_empty());
    app.command("module:seed Blog --force").await.assert_successful();
    assert_eq!(posts_in(&app).await?, [1, 2]);
    Ok(())
}
