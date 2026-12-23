//! Whether the main app has a module enabled, for the module's scheduled tasks.

use laravel::db::{AssertSqlSafe, Connection};

/// Whether the main app has the module enabled. A scheduled task of the module runs only while it
/// is enabled with:
///
/// ```ignore
/// schedule
///     .call(prune)
///     .daily()
///     .when(|manager: Inject<DatabaseManager>| async move {
///         laravel_harmony_modules::enabled(&manager.default_connection()?, "Blog").await
///     });
/// ```
///
/// It reads the status where the main app keeps it, which `php artisan module:serve` passes in
/// `MODULES_STATUSES`: its database activator's table, on this connection, or its statuses file.
/// With another activator, or outside a companion, the module counts as enabled.
pub async fn enabled(connection: &Connection, name: &str) -> laravel::Result<bool> {
    let store = std::env::var("MODULES_STATUSES").unwrap_or_default();
    status(connection, &store, name).await
}

pub(crate) async fn status(connection: &Connection, store: &str, name: &str) -> laravel::Result<bool> {
    let (kind, place) = store.split_once(':').unwrap_or((store, ""));
    match kind {
        "table" => {
            if !is_table_name(place) {
                return Err(laravel::Error::msg(format!(
                    "MODULES_STATUSES names the table `{place}`, which is not a table name"
                )));
            }
            let rows = connection
                .query(AssertSqlSafe(format!("SELECT name, enabled FROM {place}")))
                .select()
                .await?;
            for row in &rows {
                let stored: String = row.try_get("name")?;
                if stored.eq_ignore_ascii_case(name) {
                    return row.try_get::<bool>("enabled");
                }
            }
            Ok(false)
        }
        "file" => {
            let contents = match std::fs::read_to_string(place) {
                Ok(contents) => contents,
                Err(error) if error.kind() == std::io::ErrorKind::NotFound => return Ok(false),
                Err(error) => return Err(laravel::Error::msg(format!("the statuses file {place}: {error}"))),
            };
            let statuses: serde_json::Map<String, serde_json::Value> = serde_json::from_str(&contents)
                .map_err(|error| laravel::Error::msg(format!("the statuses file {place} is not valid: {error}")))?;
            // The exact name first, as the main app reads it.
            let status = statuses.get(name).or_else(|| {
                statuses
                    .iter()
                    .find(|(stored, _)| stored.eq_ignore_ascii_case(name))
                    .map(|(_, status)| status)
            });
            Ok(status == Some(&serde_json::Value::Bool(true)))
        }
        _ => Ok(true),
    }
}

/// A table name the main app could have: never anything else in SQL.
fn is_table_name(name: &str) -> bool {
    let parts: Vec<&str> = name.split('.').collect();
    parts.len() <= 2
        && parts
            .iter()
            .all(|part| !part.is_empty() && part.chars().all(|c| c.is_ascii_alphanumeric() || c == '_'))
}

#[cfg(test)]
mod tests {
    use super::*;
    use laravel::Application;
    use laravel::config::database::ConnectionConfig;
    use laravel::db::DatabaseManager;

    async fn connection() -> Connection {
        let app = Application::configure()
            .with_config(|config, _| {
                let mut memory = ConnectionConfig::new("sqlite::memory:");
                memory.max_connections = 1;
                config.database.default = "primary".into();
                config.database.connections.insert("primary".into(), memory);
            })
            .create();
        app.boot().await.unwrap();
        app.resolve::<DatabaseManager>().await.default_connection().unwrap()
    }

    #[tokio::test]
    async fn it_reads_the_main_apps_table() {
        let connection = connection().await;
        connection
            .query("CREATE TABLE module_statuses (name VARCHAR PRIMARY KEY, enabled BOOLEAN NOT NULL, updated_at TIMESTAMP)")
            .statement()
            .await
            .unwrap();
        connection
            .query("INSERT INTO module_statuses (name, enabled) VALUES ('Blog', 1), ('Shop', 0)")
            .statement()
            .await
            .unwrap();

        for (name, want) in [("Blog", true), ("blog", true), ("Shop", false), ("Unknown", false)] {
            assert_eq!(
                status(&connection, "table:module_statuses", name).await.unwrap(),
                want,
                "{name}"
            );
        }
        assert!(
            status(&connection, "table:module_statuses; DROP TABLE x", "Blog")
                .await
                .is_err()
        );
    }

    #[tokio::test]
    async fn it_reads_the_main_apps_file() {
        let connection = connection().await;
        let file = std::env::temp_dir().join(format!("modules-statuses-{}.json", std::process::id()));
        std::fs::write(&file, r#"{"Blog": true, "Shop": false}"#).unwrap();
        let store = format!("file:{}", file.display());

        for (name, want) in [("Blog", true), ("BLOG", true), ("Shop", false), ("Unknown", false)] {
            assert_eq!(status(&connection, &store, name).await.unwrap(), want, "{name}");
        }
        std::fs::remove_file(&file).unwrap();
        assert!(
            !status(&connection, &store, "Blog").await.unwrap(),
            "a missing file disables every module"
        );
    }

    #[tokio::test]
    async fn without_a_store_every_module_is_enabled() {
        assert!(status(&connection().await, "", "Blog").await.unwrap());
    }
}
