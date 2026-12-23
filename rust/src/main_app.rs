//! What a main app needs for its modules in other languages: the modules in its folder, where it
//! keeps their statuses, and the companions that run them.

use std::collections::BTreeMap;
use std::path::{Path, PathBuf};
use std::sync::RwLock;
use std::time::Duration;

use laravel::config::{Config, Env};
use laravel::db::{AssertSqlSafe, Connection};

use crate::status::is_table_name;

/// A module in the main app's modules folder, as its `module.json` describes it.
#[derive(Clone, Debug)]
pub(crate) struct Found {
    pub(crate) name: String,
    pub(crate) language: String,
    pub(crate) prefix: String,
    pub(crate) also: Vec<String>,
}

/// The main app: its modules folder, the modules in it and those compiled in, where it keeps
/// statuses, and its companions.
#[derive(Debug)]
pub(crate) struct MainApp {
    pub(crate) folder: PathBuf,
    pub(crate) store: String,
    pub(crate) found: Vec<Found>,
    pub(crate) own: Vec<&'static str>,
    pub(crate) companions: BTreeMap<String, Companion>,
    /// Why the companions can't be described, if they can't.
    pub(crate) problem: Option<String>,
    pub(crate) secret: String,
    pub(crate) debug: bool,
    pub(crate) shared: bool,
}

/// Where a main app keeps statuses, and the modules compiled into it, for [`crate::enabled`] in
/// that app. Each app that is built replaces it.
pub(crate) static MAIN: RwLock<Option<(String, Vec<String>)>> = RwLock::new(None);

impl MainApp {
    pub(crate) fn new(config: &Config, env: &Env, own: Vec<&'static str>) -> laravel::Result<Self> {
        let base = absolute(&config.app.base_path);
        let folder = env
            .get::<String>("MODULES_PATH")
            .map_or_else(|| base.join("Modules"), |path| absolute(Path::new(&path)));
        let found = discover(&folder)?;
        let store = env
            .get::<String>("MODULES_STATUSES")
            .unwrap_or_else(|| format!("file:{}", base.join("modules_statuses.json").display()));
        let store = match store.strip_prefix("file:") {
            Some(path) => format!("file:{}", absolute(Path::new(path)).display()),
            None => store,
        };
        if let Some(table) = store.strip_prefix("table:")
            && !is_table_name(table)
        {
            return Err(laravel::Error::msg(format!(
                "MODULES_STATUSES names the table `{table}`, which is not a table name"
            )));
        }
        let key = env.get::<String>("APP_KEY").unwrap_or_default();
        let secret = secret(&key);
        // The shared login of laravel-harmony, which every language reads.
        let shared = matches!(
            env.get::<String>("SESSION_DRIVER").as_deref(),
            Some("harmony" | "harmony-redis")
        );

        let mut app = Self {
            folder: folder.clone(),
            store: store.clone(),
            found,
            own: own.clone(),
            companions: BTreeMap::new(),
            problem: None,
            secret: secret.clone(),
            debug: config.app.debug,
            shared,
        };
        // A Rust app runs its modules in Go in a companion. PHP modules come later.
        match Companion::new("go", config, env, &folder, &store, &secret, shared) {
            Ok(companion) => {
                app.companions.insert("go".to_owned(), companion);
            }
            Err(problem) => app.problem = Some(problem),
        }
        let own = own.iter().map(|name| name.to_lowercase()).collect();
        *MAIN.write().unwrap_or_else(std::sync::PoisonError::into_inner) = Some((store, own));
        Ok(app)
    }

    /// The languages of the modules that run in a companion, sorted.
    pub(crate) fn languages(&self) -> Vec<String> {
        let mut languages: Vec<String> = self
            .found
            .iter()
            .filter(|module| self.companions.contains_key(&module.language))
            .map(|module| module.language.clone())
            .collect();
        languages.sort();
        languages.dedup();
        languages
    }

    /// The companion of a language, or why there is none.
    pub(crate) fn companion(&self, language: &str) -> laravel::Result<&Companion> {
        if let Some(problem) = &self.problem {
            return Err(laravel::Error::msg(problem.clone()));
        }
        let companion = self.companions.get(language).ok_or_else(|| {
            laravel::Error::msg(format!(
                "there's no companion for {language} here; it runs modules in {}",
                self.languages().join(" and ")
            ))
        })?;
        companion.check()?;
        Ok(companion)
    }

    /// A module by name, in any case, among those in the folder and those compiled in.
    pub(crate) fn module(&self, name: &str) -> Option<Found> {
        self.found
            .iter()
            .find(|module| module.name.eq_ignore_ascii_case(name))
            .cloned()
            .or_else(|| {
                self.own
                    .iter()
                    .find(|own| own.eq_ignore_ascii_case(name))
                    .map(|own| Found {
                        name: (*own).to_owned(),
                        language: "rust".to_owned(),
                        prefix: own.to_lowercase(),
                        also: Vec::new(),
                    })
            })
    }

    /// Whether a module is compiled into this app.
    pub(crate) fn compiled(&self, name: &str) -> bool {
        self.own.iter().any(|own| own.eq_ignore_ascii_case(name))
    }

    /// The modules whose addresses the forwarding looks at: those in the folder, and those
    /// compiled in that the folder doesn't have.
    pub(crate) fn routed(&self) -> Vec<Found> {
        let mut routed = self.found.clone();
        for own in &self.own {
            if !self.found.iter().any(|module| module.name.eq_ignore_ascii_case(own)) {
                routed.push(Found {
                    name: (*own).to_owned(),
                    language: "rust".to_owned(),
                    prefix: own.to_lowercase(),
                    also: Vec::new(),
                });
            }
        }
        routed
    }
}

/// What the main app sends with every request: the same as PHP's `Companion::secret()`.
pub(crate) fn secret(key: &str) -> String {
    use hmac::{KeyInit, Mac};
    let mut mac = hmac::Hmac::<sha2::Sha256>::new_from_slice(key.as_bytes()).expect("HMAC takes keys of any length");
    mac.update(b"laravel-harmony-modules companion");
    hex::encode(mac.finalize().into_bytes())
}

fn absolute(path: &Path) -> PathBuf {
    std::path::absolute(path).unwrap_or_else(|_| path.to_path_buf())
}

/// Every `module.json` in the folder, sorted by name. A folder without modules has none.
pub(crate) fn discover(folder: &Path) -> laravel::Result<Vec<Found>> {
    let Ok(entries) = std::fs::read_dir(folder) else {
        return Ok(Vec::new());
    };
    let mut found = Vec::new();
    for entry in entries.flatten() {
        let file = entry.path().join("module.json");
        let Ok(content) = std::fs::read(&file) else {
            continue;
        };
        let module: serde_json::Value = serde_json::from_slice(&content)
            .map_err(|error| laravel::Error::msg(format!("{}: {error}", file.display())))?;
        let name = entry.file_name().to_string_lossy().into_owned();
        let language = module["language"].as_str().unwrap_or("php").to_lowercase();
        let prefix = module["routes"]["prefix"]
            .as_str()
            .unwrap_or_default()
            .trim_matches('/');
        let prefix = if prefix.is_empty() {
            name.to_lowercase()
        } else {
            prefix.to_owned()
        };
        let also = module["routes"]["also"]
            .as_array()
            .into_iter()
            .flatten()
            .filter_map(|path| path.as_str())
            .map(|path| path.trim_matches('/').to_owned())
            .filter(|path| !path.is_empty())
            .collect();
        found.push(Found {
            name,
            language,
            prefix,
            also,
        });
    }
    found.sort_by(|a, b| a.name.cmp(&b.name));
    Ok(found)
}

/// Enables or disables a module where the main app keeps statuses. A table that doesn't exist yet
/// is created, with the columns of PHP's `module:statuses-table`.
pub(crate) async fn set_status(
    connection: Option<&Connection>,
    store: &str,
    name: &str,
    enable: bool,
) -> laravel::Result<()> {
    let (kind, place) = store.split_once(':').unwrap_or((store, ""));
    match kind {
        "table" => {
            let connection = connection.ok_or_else(|| laravel::Error::msg("the statuses table needs a database"))?;
            if !is_table_name(place) {
                return Err(laravel::Error::msg(format!(
                    "MODULES_STATUSES names the table `{place}`, which is not a table name"
                )));
            }
            if !connection.schema().has_table(place).await? {
                connection
                    .schema()
                    .create(place, |table| {
                        table.string("name").primary();
                        table.boolean("enabled");
                        table.timestamp("updated_at").nullable();
                    })
                    .await?;
            }
            let rows = connection
                .query(AssertSqlSafe(format!("SELECT name FROM {place}")))
                .select()
                .await?;
            let mut stored = None;
            for row in &rows {
                let existing: String = row.try_get("name")?;
                if existing.eq_ignore_ascii_case(name) {
                    stored = Some(existing);
                }
            }
            // Names compare in lower case, as PHP's database activator does.
            match stored {
                Some(existing) => {
                    connection
                        .query(AssertSqlSafe(format!(
                            "UPDATE {place} SET enabled = ?, updated_at = CURRENT_TIMESTAMP WHERE name = ?"
                        )))
                        .bind(enable)
                        .bind(existing)
                        .statement()
                        .await?;
                }
                None => {
                    connection
                        .query(AssertSqlSafe(format!(
                            "INSERT INTO {place} (name, enabled, updated_at) VALUES (?, ?, CURRENT_TIMESTAMP)"
                        )))
                        .bind(name.to_owned())
                        .bind(enable)
                        .statement()
                        .await?;
                }
            }
            Ok(())
        }
        "file" => {
            let mut statuses = match std::fs::read_to_string(place) {
                Ok(contents) if !contents.trim().is_empty() => serde_json::from_str::<
                    serde_json::Map<String, serde_json::Value>,
                >(&contents)
                .map_err(|error| laravel::Error::msg(format!("the statuses file {place} is not valid: {error}")))?,
                Ok(_) => serde_json::Map::new(),
                Err(error) if error.kind() == std::io::ErrorKind::NotFound => serde_json::Map::new(),
                Err(error) => return Err(laravel::Error::msg(format!("the statuses file {place}: {error}"))),
            };
            let key = statuses
                .keys()
                .find(|stored| stored.eq_ignore_ascii_case(name))
                .cloned()
                .unwrap_or_else(|| name.to_owned());
            statuses.insert(key, serde_json::Value::Bool(enable));
            // Four spaces, as PHP writes it.
            let mut encoded = Vec::new();
            let formatter = serde_json::ser::PrettyFormatter::with_indent(b"    ");
            let mut serializer = serde_json::Serializer::with_formatter(&mut encoded, formatter);
            serde::Serialize::serialize(&statuses, &mut serializer)
                .map_err(|error| laravel::Error::msg(error.to_string()))?;
            encoded.push(b'\n');
            std::fs::write(place, encoded)
                .map_err(|error| laravel::Error::msg(format!("the statuses file {place}: {error}")))
        }
        _ => Err(laravel::Error::msg(format!(
            "MODULES_STATUSES must be table:<name> or file:<path>, not `{store}`"
        ))),
    }
}

/// The app that runs a main app's modules in one other language, on a port of this machine. Its
/// settings come from the main app's environment, under the same names as in PHP's
/// `config/modules.php`.
#[derive(Clone, Debug)]
pub(crate) struct Companion {
    pub(crate) language: String,
    pub(crate) folder: PathBuf,
    pub(crate) build: Vec<String>,
    pub(crate) command: Vec<String>,
    pub(crate) port: u16,
    pub(crate) timeout: Duration,
    /// The companion's whole environment.
    pub(crate) environment: Vec<(String, String)>,
}

impl Companion {
    #[allow(clippy::too_many_arguments)]
    fn new(
        language: &str,
        config: &Config,
        env: &Env,
        folder: &Path,
        store: &str,
        secret: &str,
        shared: bool,
    ) -> Result<Self, String> {
        let upper = language.to_uppercase();
        let port = match language {
            "rust" => 8701,
            "go" => 8702,
            other => return Err(format!("a Rust app can't run modules in {other} yet")),
        };
        let port = env.get::<u16>(&format!("MODULES_{upper}_PORT")).unwrap_or(port);
        let seconds = env.get::<u64>(&format!("MODULES_{upper}_TIMEOUT")).unwrap_or(60);
        let companion_folder = env
            .get::<String>(&format!("MODULES_{upper}_COMPANION_PATH"))
            .map_or_else(|| folder.join(".runtime").join(language), PathBuf::from);
        let (build, command) = match env.get::<String>(&format!("MODULES_{upper}_COMPANION")) {
            Some(program) => (Vec::new(), vec![program]),
            None if language == "rust" => (
                Vec::new(),
                ["cargo", "run", "--quiet", "--"].map(str::to_owned).to_vec(),
            ),
            None => (
                ["go", "build", "-mod=mod", "-o", "companion", "."]
                    .map(str::to_owned)
                    .to_vec(),
                vec!["./companion".to_owned()],
            ),
        };

        let mut own = vec![
            ("SERVER_HOST".to_owned(), "127.0.0.1".to_owned()),
            ("SERVER_PORT".to_owned(), port.to_string()),
            ("MODULES_COMPANION_SECRET".to_owned(), secret.to_owned()),
            ("MODULES_STATUSES".to_owned(), store.to_owned()),
        ];
        if !shared {
            // Each language can only read its own session, so they must not share a cookie.
            own.push((
                "SESSION_COOKIE".to_owned(),
                format!("{}_{language}_session", slug(&config.app.name)),
            ));
        }
        Ok(Self {
            language: language.to_owned(),
            folder: companion_folder,
            build,
            command,
            port,
            timeout: Duration::from_secs(seconds),
            environment: environment(language, own),
        })
    }

    /// What is wrong with the companion's folder, if anything.
    pub(crate) fn check(&self) -> laravel::Result<()> {
        if self.folder.is_dir() {
            return Ok(());
        }
        Err(laravel::Error::msg(format!(
            "the {} companion is not in {}; make it with php artisan module:companion, or set MODULES_{}_COMPANION_PATH",
            self.language,
            self.folder.display(),
            self.language.to_uppercase()
        )))
    }

    /// The command that runs the arguments in the companion.
    pub(crate) fn process(&self, arguments: &[String]) -> tokio::process::Command {
        let mut command = self.command.clone();
        command.extend_from_slice(arguments);
        self.start(&command)
    }

    /// Builds the companion, when it has a separate step for that.
    pub(crate) async fn compile(&self) -> laravel::Result<()> {
        if self.build.is_empty() {
            return Ok(());
        }
        let status = self.start(&self.build).status().await?;
        if status.success() {
            Ok(())
        } else {
            Err(laravel::Error::msg(format!(
                "the {} companion could not be built",
                self.language
            )))
        }
    }

    fn start(&self, command: &[String]) -> tokio::process::Command {
        let mut program = PathBuf::from(&command[0]);
        // A path like ./companion is the companion folder's.
        if command[0].contains('/') && program.is_relative() {
            program = self.folder.join(program);
        }
        let mut process = tokio::process::Command::new(program);
        process
            .args(&command[1..])
            .current_dir(&self.folder)
            .env_clear()
            .envs(self.environment.iter().map(|(name, value)| (name, value)));
        process
    }
}

/// The companion's environment: the main app's own, from the process and the `.env` that Laravel
/// Rust reads, in the working folder, as Rust and Go read the same names, with the companion's own
/// settings on top. `PORT` is Laravel Cloud's, for the main app.
fn environment(language: &str, own: Vec<(String, String)>) -> Vec<(String, String)> {
    let mut variables: BTreeMap<String, String> = BTreeMap::new();
    if let Ok(lines) = dotenvy::from_path_iter(".env") {
        for (name, value) in lines.flatten() {
            // The first assignment wins, as when Laravel reads `.env`.
            variables.entry(name).or_insert(value);
        }
    }
    variables.extend(std::env::vars());
    variables.remove("PORT");
    // Laravel Rust decodes the path of an SQLite database, and Laravel Go takes it as it is.
    if language == "go"
        && let Some(url) = variables.get_mut("DATABASE_URL")
        && let Some(path) = url.strip_prefix("sqlite://")
    {
        *url = format!("sqlite://{}", crate::forward::percent_decode(path));
    }
    variables.extend(own);
    variables.into_iter().collect()
}

/// The app's name as Laravel's `Str::slug($name, '_')` makes it.
fn slug(name: &str) -> String {
    let mut slug = String::new();
    for c in name.to_lowercase().chars() {
        if c.is_ascii_alphanumeric() {
            slug.push(c);
        } else if !slug.ends_with('_') {
            slug.push('_');
        }
    }
    slug.trim_matches('_').to_owned()
}
