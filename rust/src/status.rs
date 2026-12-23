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
/// It reads the status where the main app keeps it, which the main app passes in
/// `MODULES_STATUSES`: its database activator's table, on this connection, or its statuses file.
/// In a Rust main app, which sets no `MODULES_STATUSES` for itself, it reads the main app's own
/// store, where a module compiled into the app that the store doesn't list counts as enabled.
/// With another activator, or outside a companion, the module counts as enabled.
pub async fn enabled(connection: &Connection, name: &str) -> laravel::Result<bool> {
    let store = std::env::var("MODULES_STATUSES").unwrap_or_default();
    if store.is_empty() {
        let main = crate::main_app::MAIN
            .read()
            .unwrap_or_else(std::sync::PoisonError::into_inner)
            .clone();
        if let Some((store, own)) = main {
            let unlisted = own.contains(&name.to_lowercase());
            return status(Some(connection), &store, name, unlisted).await;
        }
    }
    status(Some(connection), &store, name, false).await
}

/// The status in the store. A module the store doesn't list is `unlisted`.
pub(crate) async fn status(
    connection: Option<&Connection>,
    store: &str,
    name: &str,
    unlisted: bool,
) -> laravel::Result<bool> {
    let (kind, place) = store.split_once(':').unwrap_or((store, ""));
    match kind {
        "table" => {
            if !is_table_name(place) {
                return Err(laravel::Error::msg(format!(
                    "MODULES_STATUSES names the table `{place}`, which is not a table name"
                )));
            }
            let connection = connection.ok_or_else(|| laravel::Error::msg("the statuses table needs a database"))?;
            let rows = match connection
                .query(AssertSqlSafe(format!("SELECT name, enabled FROM {place}")))
                .select()
                .await
            {
                Ok(rows) => rows,
                // Before the first module:enable or module:disable, the table may not exist yet.
                Err(_) if !connection.schema().has_table(place).await? => return Ok(unlisted),
                Err(error) => return Err(error),
            };
            for row in &rows {
                let stored: String = row.try_get("name")?;
                if stored.eq_ignore_ascii_case(name) {
                    return row.try_get::<bool>("enabled");
                }
            }
            Ok(unlisted)
        }
        "file" => {
            let contents = match std::fs::read_to_string(place) {
                Ok(contents) => contents,
                Err(error) if error.kind() == std::io::ErrorKind::NotFound => return Ok(unlisted),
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
            Ok(match status {
                Some(status) => status == &serde_json::Value::Bool(true),
                None => unlisted,
            })
        }
        _ => Ok(true),
    }
}

/// A table name the main app could have: never anything else in SQL.
pub(crate) fn is_table_name(name: &str) -> bool {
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
                status(Some(&connection), "table:module_statuses", name, false)
                    .await
                    .unwrap(),
                want,
                "{name}"
            );
        }
        assert!(
            status(Some(&connection), "table:module_statuses; DROP TABLE x", "Blog", false)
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
            assert_eq!(
                status(Some(&connection), &store, name, false).await.unwrap(),
                want,
                "{name}"
            );
        }
        std::fs::remove_file(&file).unwrap();
        assert!(
            !status(Some(&connection), &store, "Blog", false).await.unwrap(),
            "a missing file disables every module"
        );
    }

    #[tokio::test]
    async fn an_unlisted_module_compiled_in_is_enabled() {
        let connection = connection().await;
        let file = std::env::temp_dir().join(format!("modules-unlisted-{}.json", std::process::id()));
        std::fs::write(&file, r#"{"Shop": false}"#).unwrap();
        let store = format!("file:{}", file.display());
        assert!(status(Some(&connection), &store, "Blog", true).await.unwrap());
        assert!(
            !status(Some(&connection), &store, "Shop", true).await.unwrap(),
            "a listed status wins"
        );
        std::fs::remove_file(&file).unwrap();
        assert!(status(Some(&connection), &store, "Blog", true).await.unwrap());
    }

    #[tokio::test]
    async fn without_a_store_every_module_is_enabled() {
        assert!(status(Some(&connection().await), "", "Blog", false).await.unwrap());
    }
}
