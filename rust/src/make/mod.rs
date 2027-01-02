//! `module:make` in a Rust main app. A module in Rust is compiled into the app: it is listed in the
//! app's `src/modules.rs` and its `Cargo.toml`. A module in Go runs in the Go companion, which this
//! writes as PHP's `module:make` does. A module in PHP is made by PHP's own `module:make`, in the PHP
//! companion.
//!
//! The files of a module and of the Go companion are PHP's, byte for byte, from copies of PHP's stubs:
//! only the migration's timestamp and `$RUN$`, the command the comments name, differ.

mod manifest;
mod text;

use std::collections::BTreeMap;
use std::path::{Component, Path, PathBuf};

use laravel::console::{Console, clap};
use laravel::container::Inject;

use crate::commands::{Main, connection};
use crate::main_app::{MainApp, discover, set_status};
use manifest::{LIST_END, LIST_START, Versions};
use text::{camel, data, go_package, render, singular, snake, stub, studly, timestamp};

/// How the comments in the files say to run a command, in a Rust main app.
const RUN: &str = "cargo run --";

/// Make modules: in Rust, compiled into this app; in Go, run by the Go companion; or in PHP, run by
/// the PHP companion, whose `php artisan module:make` makes them.
#[derive(clap::Parser)]
#[command(name = "module:make")]
pub(crate) struct Make {
    /// The modules' names, such as Blog.
    #[arg(required = true)]
    names: Vec<String>,
    /// The language to write them in: rust, go or php.
    #[arg(long, default_value = "rust")]
    lang: String,
    /// Without routes, migrations, seeders or assets.
    #[arg(long)]
    plain: bool,
    /// Delete a module that has the name first, and make it again.
    #[arg(long)]
    force: bool,
    /// Make them disabled.
    #[arg(long)]
    disabled: bool,
}

#[laravel::console::command]
impl Make {
    async fn handle(self, main: Inject<Main>, console: &mut Console) -> laravel::Result<u8> {
        let app = main.app()?;
        let language = self.lang.to_lowercase();
        if language == "php" {
            return self.in_php(app, console).await;
        }
        if language != "rust" && language != "go" {
            console.error(format!(
                "The language [{language}] is not supported. Use rust, go or php."
            ));
            return Ok(1);
        }
        let generator = Generator::new(app)?;
        let connection = connection(&app.store).await?;
        let mut failed = false;
        let mut made = false;
        for name in &self.names {
            match generator.make(name, &language, self.plain, self.force) {
                Ok(module) => {
                    set_status(connection.as_ref(), &app.store, &module, !self.disabled).await?;
                    console.success(format!("Module [{module}] created successfully."));
                    made = true;
                }
                Err(error) => {
                    console.error(error.to_string());
                    failed = true;
                }
            }
        }
        if made {
            if language == "rust" {
                if !std::fs::read_to_string(app.base.join("src/main.rs"))
                    .is_ok_and(|main| main.contains("mod modules;"))
                {
                    console.info(
                        "Add `mod modules;` to src/main.rs, and `providers.add(modules::modules())` where it adds \
                         its providers, once: src/modules.rs lists the app's modules in Rust.",
                    );
                }
                console.info("Rebuild the app to load the module.");
            } else {
                console.info("module:serve builds the Go companion with the module when it starts.");
            }
        }
        Ok(u8::from(failed))
    }
}

impl Make {
    /// PHP's own `module:make`, in the PHP companion, with the environment `module:serve` gives it.
    async fn in_php(&self, app: &MainApp, console: &mut Console) -> laravel::Result<u8> {
        let companion = app.companion("php")?;
        companion.check()?;
        let mut arguments = vec!["module:make".to_owned()];
        arguments.extend(self.names.iter().cloned());
        arguments.push("--lang=php".to_owned());
        for (set, option) in [
            (self.plain, "--plain"),
            (self.force, "--force"),
            (self.disabled, "--disabled"),
        ] {
            if set {
                arguments.push(option.to_owned());
            }
        }
        arguments.push("--no-interaction".to_owned());
        match companion.process(&arguments).status().await {
            Ok(status) => Ok(status.code().and_then(|code| u8::try_from(code).ok()).unwrap_or(1)),
            Err(error) if error.kind() == std::io::ErrorKind::NotFound => {
                console.error(
                    "PHP is not installed: a module in PHP is made by php artisan module:make in the PHP companion. \
                     Install PHP, or set MODULES_PHP_COMPANION to its program.",
                );
                Ok(1)
            }
            Err(error) => Err(error.into()),
        }
    }
}

/// What the files are written with: the app, and the versions and packages this project uses.
struct Generator<'a> {
    app: &'a MainApp,
    versions: Versions,
    /// The lines that add laravel-harmony to a module or companion, in Rust and in Go, when the app
    /// uses it.
    login: Option<(String, String)>,
}

impl<'a> Generator<'a> {
    /// The versions are the app's own, from its `Cargo.toml`, for Rust, and those this release of
    /// the package is tested with for Go, as PHP's `modules.versions` defaults.
    fn new(app: &'a MainApp) -> laravel::Result<Self> {
        let cargo = std::fs::read_to_string(app.base.join("Cargo.toml")).unwrap_or_default();
        let lock = std::fs::read_to_string(app.base.join("Cargo.lock")).unwrap_or_default();
        let defaults = &data().versions;
        let default = |key: &str| defaults.get(key).cloned().unwrap_or_default();
        let package = env!("CARGO_PKG_VERSION");
        let mut versions: BTreeMap<String, String> = BTreeMap::new();
        versions.insert(
            "rust".into(),
            manifest::read("rust", &cargo).unwrap_or_else(|| default("rust")),
        );
        let laravel_rust =
            manifest::read("laravel-rust", &cargo).map(|version| manifest::range(&version).unwrap_or(version));
        versions.insert(
            "laravel-rust".into(),
            laravel_rust.unwrap_or_else(|| default("laravel-rust")),
        );
        versions.insert("go".into(), default("go"));
        versions.insert("laravel-go".into(), default("laravel-go"));
        versions.insert(
            "laravel-harmony-modules".into(),
            manifest::range(package).unwrap_or_default(),
        );
        versions.insert("laravel-harmony-modules-go".into(), format!("v{package}"));

        // laravel-harmony, when the app uses it: the version in Cargo.lock, else what Cargo.toml asks for.
        let harmony = locked(&lock, "laravel-harmony").or_else(|| {
            manifest::read("laravel-harmony", &cargo)
                .and_then(|requirement| manifest::range(&requirement))
                .map(|range| {
                    if range.contains('.') {
                        format!("{range}.0")
                    } else {
                        format!("{range}.0.0")
                    }
                })
        });
        let login = harmony.map(|version| {
            let range = manifest::range(&version).unwrap_or_default();
            versions.insert("laravel-harmony".into(), range.clone());
            versions.insert("laravel-harmony-go".into(), format!("v{version}"));
            (
                format!("laravel-harmony = {{ version = \"{range}\", features = [\"redis\"] }}\n"),
                format!("\nrequire github.com/outafrica/laravel-harmony/go v{version}\n"),
            )
        });
        Ok(Self {
            app,
            versions: Versions(versions),
            login,
        })
    }

    fn login(&self, language: &str) -> String {
        self.login
            .as_ref()
            .map(|(rust, go)| if language == "rust" { rust.clone() } else { go.clone() })
            .unwrap_or_default()
    }

    fn replacements(&self) -> Vec<(&'static str, String)> {
        let version = |key: &str| self.versions.get(key).to_owned();
        vec![
            ("rust_version", version("rust")),
            ("laravel_rust", version("laravel-rust")),
            ("go_version", version("go")),
            ("laravel_go", version("laravel-go")),
            ("modules_rust", version("laravel-harmony-modules")),
            ("modules_go", version("laravel-harmony-modules-go")),
        ]
    }

    /// Checks everything first, then writes the module and adds it where it runs. Returns its name.
    fn make(&self, given: &str, language: &str, plain: bool, force: bool) -> laravel::Result<String> {
        let name = studly(given);
        let valid = regex::Regex::new(r"^[A-Za-z_][A-Za-z0-9_]*$").expect("a valid pattern");
        if !valid.is_match(&name) {
            return Err(error(format!(
                "The module name [{given}] is not valid. Use letters, digits, \"-\", \"_\" or spaces, starting with a letter."
            )));
        }
        if name.eq_ignore_ascii_case("api") {
            return Err(error(format!(
                "A module in {language} can't be called [{given}], because the app passes on all requests below its name, and /api is the address of every API."
            )));
        }
        let path = self.app.folder.join(&name);
        if !force && path.join("module.json").exists() {
            return Err(error(format!("Module [{name}] already exists!")));
        }
        let others = self.modules(language, &name);
        self.check(language, &others)?;

        if force && path.exists() {
            std::fs::remove_dir_all(&path)?;
        }
        self.module(&name, language, &path, plain)?;
        let mut modules = others;
        modules.insert(name.clone(), path);
        if language == "rust" {
            self.root(&modules)?;
        } else {
            self.companion(&modules)?;
        }
        Ok(name)
    }

    /// The other modules in a language, by name.
    fn modules(&self, language: &str, except: &str) -> BTreeMap<String, PathBuf> {
        discover(&self.app.folder)
            .unwrap_or_default()
            .into_iter()
            .filter(|module| module.language == language && !module.name.eq_ignore_ascii_case(except))
            .map(|module| {
                let path = self.app.folder.join(&module.name);
                (module.name, path)
            })
            .collect()
    }

    /// Stops when the module can't be added: the app's `Cargo.toml` has no list of modules, or a
    /// module or the companion asks for another version than this project's.
    fn check(&self, language: &str, others: &BTreeMap<String, PathBuf>) -> laravel::Result<()> {
        let (file, source): (&str, &dyn Fn(&str) -> String) = if language == "rust" {
            let cargo = self.app.base.join("Cargo.toml");
            let content = std::fs::read_to_string(&cargo).map_err(|_| {
                error(format!(
                    "There's no {}: a module in Rust is listed in the app's Cargo.toml.",
                    cargo.display()
                ))
            })?;
            if manifest::list(&content).is_none() {
                return Err(error(format!(
                    "{} has no list of modules. Add these two lines under [dependencies], and module:make keeps the lines between them:\n{LIST_START}\n{LIST_END}",
                    cargo.display()
                )));
            }
            ("Cargo.toml", &|key| {
                if key.starts_with("laravel-harmony") {
                    format!("this app's {key}")
                } else {
                    "the app's Cargo.toml".to_owned()
                }
            })
        } else {
            ("go.mod", &|_| "this release of laravel-harmony-modules".to_owned())
        };
        let mut manifests: Vec<(String, PathBuf)> = others
            .iter()
            .map(|(name, path)| (format!("Module [{name}]"), path.join(file)))
            .collect();
        if language == "go" {
            manifests.insert(0, ("The companion".to_owned(), self.companion_folder()?.join(file)));
        }
        let mut lines = Vec::new();
        for (owner, path) in manifests {
            if let Ok(content) = std::fs::read_to_string(&path) {
                for difference in self.versions.differences(language, &content, source) {
                    lines.push(format!("{owner} {difference}"));
                }
            }
        }
        if lines.is_empty() {
            Ok(())
        } else {
            Err(error(lines.join("\n")))
        }
    }

    /// The files of a new module, as PHP's `CompanionGenerator::module()` writes them.
    fn module(&self, name: &str, language: &str, path: &Path, plain: bool) -> laravel::Result<()> {
        let table = format!("{}_items", snake(&singular(name)));
        let migration = format!("{}_create_{table}_table", timestamp());
        let mut replaces: Vec<(&str, String)> = vec![
            ("name", name.to_owned()),
            ("lower", name.to_lowercase()),
            ("run", RUN.to_owned()),
            ("language", language.to_owned()),
            ("table", table.clone()),
            ("migration", migration.clone()),
            ("go_package", go_package(name)),
            ("login", self.login(language)),
            ("lower_name", name.to_lowercase()),
            ("studly_name", name.to_owned()),
        ];
        replaces.extend(self.replacements());

        let mut files: Vec<(String, &str)> = vec![("module.json".into(), "language-json")];
        if !plain {
            files.push(("vite.config.js".into(), "vite"));
            files.push(("resources/assets/js/app.js".into(), "assets/js/app"));
            files.push(("resources/assets/sass/app.scss".into(), "assets/sass/app"));
        }
        if language == "rust" {
            files.push(("Cargo.toml".into(), "rust/cargo"));
            files.push(("build.rs".into(), "rust/build"));
            files.push(("src/lib.rs".into(), if plain { "rust/lib-plain" } else { "rust/lib" }));
            if !plain {
                files.push((format!("database/migrations/{migration}.rs"), "rust/migration"));
                files.push(("database/seeders/mod.rs".into(), "rust/seeders"));
            }
        } else {
            files.push(("go.mod".into(), "go/mod"));
            files.push(("module.go".into(), if plain { "go/module-plain" } else { "go/module" }));
            if !plain {
                files.push(("database/seeders/seeders.go".into(), "go/seeders"));
            }
        }
        for (file, name) in files {
            write(&path.join(file), &render(stub(name), &replaces))?;
        }

        if language == "go" && !plain {
            // A Go module's first migration, and the list of its migrations, as module:make-migration writes them.
            let function = camel(&format!("create_{table}_table"));
            let migration_replaces = [
                ("name", name.to_owned()),
                ("run", RUN.to_owned()),
                ("table", table.clone()),
                ("function", function.clone()),
            ];
            let folder = path.join("database/migrations");
            write(
                &folder.join(format!("{migration}.go")),
                &render(stub("go/migration-create"), &migration_replaces),
            )?;
            let entry = format!("\t{{Name: \"{migration}\", Run: {function}, Down: {function}Down}},\n");
            write(
                &folder.join("migrations.go"),
                &render(
                    stub("go/migrations"),
                    &[("name", name.to_owned()), ("run", RUN.to_owned()), ("entry", entry)],
                ),
            )?;
        }
        if language == "rust" && plain {
            write(&path.join("database/migrations/.gitkeep"), "")?;
        }
        Ok(())
    }

    fn companion_folder(&self) -> laravel::Result<PathBuf> {
        self.app
            .companions
            .get("go")
            .map(|companion| companion.folder.clone())
            .ok_or_else(|| {
                error(
                    self.app
                        .problem
                        .clone()
                        .unwrap_or_else(|| "this app has no Go companion".to_owned()),
                )
            })
    }

    /// The Go companion, with these modules: made when it isn't there, as PHP's
    /// `CompanionGenerator::companion()` writes it.
    fn companion(&self, modules: &BTreeMap<String, PathBuf>) -> laravel::Result<()> {
        let folder = self.companion_folder()?;
        let replaces = self.replacements();
        link_public(&folder, &self.app.base.join("public"))?;
        for (file, name) in [
            (".gitignore", "companion/go/gitignore"),
            ("main.go", "companion/go/main"),
        ] {
            if !folder.join(file).exists() {
                write(&folder.join(file), &render(stub(name), &replaces))?;
            }
        }
        let content = std::fs::read_to_string(folder.join("go.mod"))
            .unwrap_or_else(|_| render(stub("companion/go/mod"), &replaces));
        let login = self.login("go");
        let lines: String = modules
            .iter()
            .map(|(name, path)| {
                let package = go_package(name);
                format!(
                    "\nrequire modules/{package} v0.0.0\n\nreplace modules/{package} => {}\n",
                    relative(&folder, path)
                )
            })
            .collect();
        write(
            &folder.join("go.mod"),
            &manifest::go_mod(&content, &self.versions, &login, &lines),
        )?;

        let imports: String = modules
            .keys()
            .map(|name| format!("\n\t\"modules/{}\"", go_package(name)))
            .collect();
        let listed = if modules.is_empty() {
            String::new()
        } else {
            let lines: String = modules
                .keys()
                .map(|name| {
                    format!(
                        "\n\t\tmodules.Module{{Name: \"{name}\", Package: {}.New()}},",
                        go_package(name)
                    )
                })
                .collect();
            format!("{lines}\n\t")
        };
        let list = if login.is_empty() {
            "companion/go/modules"
        } else {
            "companion/go/modules-login"
        };
        write(
            &folder.join("modules.go"),
            &render(stub(list), &[("imports", imports), ("modules", listed)]),
        )
    }

    /// The app's own list of its modules in Rust: the lines between the marks in its `Cargo.toml`,
    /// and `src/modules.rs`.
    fn root(&self, modules: &BTreeMap<String, PathBuf>) -> laravel::Result<()> {
        let cargo = self.app.base.join("Cargo.toml");
        let content = std::fs::read_to_string(&cargo)?;
        let (start, end) =
            manifest::list(&content).ok_or_else(|| error(format!("{} has no list of modules", cargo.display())))?;
        let lines: String = modules
            .iter()
            .map(|(name, path)| {
                format!(
                    "module-{} = {{ path = \"{}\" }}\n",
                    name.to_lowercase(),
                    relative(&self.app.base, path)
                )
            })
            .collect();
        write(&cargo, &format!("{}{lines}{}", &content[..start], &content[end..]))?;
        let listed: String = modules
            .keys()
            .map(|name| {
                format!(
                    "\n        .with(\"{name}\", module_{}::{name}ServiceProvider)",
                    name.to_lowercase()
                )
            })
            .collect();
        write(
            &self.app.base.join("src/modules.rs"),
            &ROOT_MODULES.replace("$MODULES$", &listed),
        )
    }
}

/// The app's `src/modules.rs`. The app's `main.rs` adds `modules::modules()` to its providers.
const ROOT_MODULES: &str =
    "//! Made by module:make, which replaces your changes to it: the app's modules in Rust. src/main.rs adds
//! modules::modules() to the app's providers.

use laravel_harmony_modules::Modules;

// One module fits on one line and two do not, which cargo fmt would change each time.
#[rustfmt::skip]
pub fn modules() -> Modules {
    Modules::default()$MODULES$
}
";

/// The version of a package in a `Cargo.lock`.
fn locked(lock: &str, package: &str) -> Option<String> {
    let start = lock.find(&format!("[[package]]\nname = \"{package}\"\nversion = \""))?;
    let rest = &lock[start..];
    let version = rest.split("version = \"").nth(1)?;
    Some(version[..version.find('"')?].to_owned())
}

fn error(message: String) -> laravel::Error {
    laravel::Error::msg(message)
}

/// Writes a file unless it already holds this.
fn write(path: &Path, contents: &str) -> laravel::Result<()> {
    if std::fs::read_to_string(path).is_ok_and(|existing| existing == contents) {
        return Ok(());
    }
    if let Some(parent) = path.parent() {
        std::fs::create_dir_all(parent)?;
    }
    std::fs::write(path, contents)?;
    Ok(())
}

/// Links the companion's public folder to the app's, as PHP's `CompanionGenerator::linkPublic()`
/// does: so that Laravel Go's Vite helper reads the app's build manifest. A link, or a folder with
/// files, that is there already stays.
fn link_public(folder: &Path, public: &Path) -> laravel::Result<()> {
    let link = folder.join("public");
    if link.is_symlink() {
        return Ok(());
    }
    if link.is_dir() {
        if std::fs::read_dir(&link)?.next().is_some() {
            return Ok(());
        }
        std::fs::remove_dir(&link)?;
    }
    std::fs::create_dir_all(folder)?;
    #[cfg(unix)]
    std::os::unix::fs::symlink(relative(folder, public), &link)?;
    Ok(())
}

/// The path from one folder to another, so that the app can move as a whole, as PHP's
/// `CompanionGenerator::relative()` gives it.
fn relative(from: &Path, to: &Path) -> String {
    let parts = |path: &Path| -> Vec<String> {
        let mut parts: Vec<String> = Vec::new();
        for component in std::path::absolute(path)
            .unwrap_or_else(|_| path.to_path_buf())
            .components()
        {
            match component {
                Component::Normal(part) => parts.push(part.to_string_lossy().into_owned()),
                Component::ParentDir => {
                    parts.pop();
                }
                _ => {}
            }
        }
        parts
    };
    let (from, to) = (parts(from), parts(to));
    let common = from.iter().zip(&to).take_while(|(a, b)| a == b).count();
    format!("{}{}", "../".repeat(from.len() - common), to[common..].join("/"))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn relative_paths_are_phps() {
        assert_eq!(
            relative(Path::new("/app/Modules/.runtime/go"), Path::new("/app/Modules/Blog")),
            "../../Blog"
        );
        assert_eq!(
            relative(Path::new("/app"), Path::new("/app/Modules/Payments")),
            "Modules/Payments"
        );
        assert_eq!(
            relative(Path::new("/app/Modules/.runtime/go"), Path::new("/app/public")),
            "../../../public"
        );
    }

    #[test]
    fn locked_reads_a_packages_version() {
        let lock = "[[package]]\nname = \"laravel-harmony\"\nversion = \"0.3.0\"\nsource = \"x\"\n\n[[package]]\nname = \"laravel-harmony-modules\"\nversion = \"0.5.0\"\n";
        assert_eq!(locked(lock, "laravel-harmony").as_deref(), Some("0.3.0"));
        assert_eq!(locked(lock, "laravel-harmony-modules").as_deref(), Some("0.5.0"));
        assert_eq!(locked(lock, "serde"), None);
    }
}
