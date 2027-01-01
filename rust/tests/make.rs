//! `module:make` in a Rust main app: modules in Rust are listed in the app, modules in Go in the Go
//! companion, and modules in PHP are made by PHP's own `module:make`.

use std::path::{Path, PathBuf};
use std::sync::atomic::{AtomicUsize, Ordering};

use laravel::Application;
use laravel::config::Env;
use laravel::testing::MakesConsoleRequests;
use laravel_harmony_modules::Modules;

const LIST: &str =
    "# Your modules. module:make and module:delete keep the lines up to the end mark.\n# End of your modules.\n";

/// A Rust main app's folder, with its Cargo.toml.
struct App {
    root: PathBuf,
}

impl App {
    fn new(cargo: &str) -> Self {
        static NEXT: AtomicUsize = AtomicUsize::new(0);
        let root = std::env::temp_dir().join(format!(
            "harmony-make-{}-{}",
            std::process::id(),
            NEXT.fetch_add(1, Ordering::SeqCst)
        ));
        let _ = std::fs::remove_dir_all(&root);
        std::fs::create_dir_all(root.join("src")).unwrap();
        std::fs::create_dir_all(root.join("public")).unwrap();
        std::fs::write(root.join("Cargo.toml"), cargo).unwrap();
        std::fs::write(root.join("src/main.rs"), "mod modules;\n").unwrap();
        Self { root }
    }

    fn read(&self, path: &str) -> String {
        std::fs::read_to_string(self.root.join(path)).unwrap_or_else(|error| panic!("{path}: {error}"))
    }

    fn app(&self, php: &Path) -> Application {
        let variables: Vec<(String, String)> = [
            ("APP_ENV", "testing".to_owned()),
            ("APP_BASE_PATH", self.root.display().to_string()),
            (
                "MODULES_STATUSES",
                format!("file:{}", self.root.join("modules_statuses.json").display()),
            ),
            ("MODULES_PHP_COMPANION", php.display().to_string()),
        ]
        .into_iter()
        .map(|(name, value)| (name.to_owned(), value))
        .collect();
        Application::configure()
            .replace_env(Env::from_iter(variables))
            .with_config({
                let root = self.root.clone();
                move |config, _| config.app.base_path = root
            })
            .with_providers(|providers| {
                providers.add(Modules::default());
            })
            .create()
    }

    fn statuses(&self) -> serde_json::Value {
        serde_json::from_str(&self.read("modules_statuses.json")).unwrap()
    }
}

impl Drop for App {
    fn drop(&mut self) {
        let _ = std::fs::remove_dir_all(&self.root);
    }
}

fn cargo() -> String {
    format!(
        "[package]\nname = \"app\"\nrust-version = \"1.99\"\n\n[dependencies]\nlaravel-rust = {{ version = \"0.7\", features = [\"database-sqlite\"] }}\nlaravel-harmony-modules = \"0.5\"\n{LIST}"
    )
}

#[tokio::test]
async fn a_module_in_rust_is_listed_in_the_app() {
    let folder = App::new(&cargo());
    let app = folder.app(Path::new("php"));

    app.command("module:make Blog Payments --disabled")
        .await
        .assert_successful();

    let module = folder.read("Modules/Payments/Cargo.toml");
    assert!(module.contains("name = \"module-payments\""), "{module}");
    assert!(module.contains("laravel-rust = { version = \"0.7\""), "{module}");
    assert!(
        module.contains(&format!("laravel-harmony-modules = \"{}\"", range())),
        "{module}"
    );
    assert!(
        folder
            .read("Modules/Payments/src/lib.rs")
            .contains("pub struct PaymentsServiceProvider;")
    );
    let migrations: Vec<String> = std::fs::read_dir(folder.root.join("Modules/Payments/database/migrations"))
        .unwrap()
        .map(|entry| entry.unwrap().file_name().to_string_lossy().into_owned())
        .collect();
    assert_eq!(migrations.len(), 1, "{migrations:?}");
    assert!(
        migrations[0].ends_with("_create_payment_items_table.rs"),
        "{migrations:?}"
    );
    let seeders = folder.read("Modules/Payments/database/seeders/mod.rs");
    assert!(
        seeders.contains("cargo run -- ") && !seeders.contains("php artisan"),
        "{seeders}"
    );
    let json: serde_json::Value = serde_json::from_str(&folder.read("Modules/Blog/module.json")).unwrap();
    assert_eq!(json["language"], "rust");

    let cargo = folder.read("Cargo.toml");
    assert!(
        cargo.contains(
            "# Your modules. module:make and module:delete keep the lines up to the end mark.\nmodule-blog = { path = \"Modules/Blog\" }\nmodule-payments = { path = \"Modules/Payments\" }\n# End of your modules.\n"
        ),
        "{cargo}"
    );
    let modules = folder.read("src/modules.rs");
    assert!(
        modules.contains(
            "Modules::default()\n        .with(\"Blog\", module_blog::BlogServiceProvider)\n        .with(\"Payments\", module_payments::PaymentsServiceProvider)\n}"
        ),
        "{modules}"
    );
    assert_eq!(folder.statuses(), serde_json::json!({"Blog": false, "Payments": false}));
}

#[tokio::test]
async fn a_module_is_made_again_only_with_force() {
    let folder = App::new(&cargo());
    let app = folder.app(Path::new("php"));

    app.command("module:make Blog --plain").await.assert_successful();
    assert!(folder.root.join("Modules/Blog/database/migrations/.gitkeep").exists());
    assert!(!folder.root.join("Modules/Blog/vite.config.js").exists());

    app.command("module:make Blog")
        .await
        .assert_exit_code(1)
        .assert_error_output_contains("Module [Blog] already exists!");
    app.command("module:make Blog --force").await.assert_successful();
    assert!(folder.root.join("Modules/Blog/vite.config.js").exists());
    assert!(!folder.root.join("Modules/Blog/database/migrations/.gitkeep").exists());
    assert_eq!(folder.statuses(), serde_json::json!({"Blog": true}));
}

#[tokio::test]
async fn names_and_apps_that_cant_take_a_module_are_refused() {
    let folder = App::new("[package]\nname = \"app\"\n\n[dependencies]\n");
    let app = folder.app(Path::new("php"));

    app.command("module:make 1Blog")
        .await
        .assert_exit_code(1)
        .assert_error_output_contains("is not valid");
    app.command("module:make api")
        .await
        .assert_exit_code(1)
        .assert_error_output_contains("/api is the address");
    app.command("module:make Blog --lang=python")
        .await
        .assert_exit_code(1)
        .assert_error_output_contains("The language [python] is not supported.");
    app.command("module:make Blog")
        .await
        .assert_exit_code(1)
        .assert_error_output_contains("has no list of modules");
    assert!(
        !folder.root.join("Modules/Blog").exists(),
        "nothing is written before the checks pass"
    );
}

#[tokio::test]
async fn a_module_that_asks_for_another_version_stops_the_next() {
    let folder = App::new(&cargo());
    let app = folder.app(Path::new("php"));
    app.command("module:make Blog").await.assert_successful();
    let module = folder
        .read("Modules/Blog/Cargo.toml")
        .replace("version = \"0.7\"", "version = \"0.6\"");
    std::fs::write(folder.root.join("Modules/Blog/Cargo.toml"), module).unwrap();

    app.command("module:make Comments")
        .await
        .assert_exit_code(1)
        .assert_error_output_contains(
            "Module [Blog] asks for laravel-rust 0.6, but this project uses 0.7 (the app's Cargo.toml).",
        );
    assert!(!folder.root.join("Modules/Comments").exists());
}

#[tokio::test]
async fn a_module_in_go_is_added_to_the_go_companion() {
    let folder = App::new(&cargo());
    let app = folder.app(Path::new("php"));

    app.command("module:make Blog Type --lang=go").await.assert_successful();

    let companion = folder.read("Modules/.runtime/go/go.mod");
    assert!(
        companion.contains(&format!(
            "github.com/outafrica/laravel-harmony-modules/go v{}",
            env!("CARGO_PKG_VERSION")
        )),
        "{companion}"
    );
    assert!(
        companion.ends_with(
            "\nrequire modules/blog v0.0.0\n\nreplace modules/blog => ../../Blog\n\nrequire modules/typemodule v0.0.0\n\nreplace modules/typemodule => ../../Type\n"
        ),
        "{companion}"
    );
    let list = folder.read("Modules/.runtime/go/modules.go");
    assert!(
        list.contains("\n\t\"modules/blog\"\n\t\"modules/typemodule\"\n)"),
        "{list}"
    );
    assert!(
        list.contains("modules.Module{Name: \"Type\", Package: typemodule.New()},"),
        "{list}"
    );
    assert!(folder.root.join("Modules/.runtime/go/main.go").exists());
    assert_eq!(
        std::fs::read_link(folder.root.join("Modules/.runtime/go/public")).unwrap(),
        PathBuf::from("../../../public")
    );

    let module = folder.read("Modules/Blog/go.mod");
    assert!(module.starts_with("module modules/blog"), "{module}");
    let migrations = folder.read("Modules/Blog/database/migrations/migrations.go");
    assert!(
        migrations.contains("cargo run -- module:make-migration"),
        "{migrations}"
    );
    assert!(
        migrations.contains("_create_blog_items_table\", Run: createBlogItemsTable, Down: createBlogItemsTableDown},"),
        "{migrations}"
    );
    assert!(folder.read("Modules/Type/module.go").contains("package typemodule"));
    // The app's own list of modules in Rust is untouched.
    assert!(!folder.root.join("src/modules.rs").exists());
}

#[tokio::test]
async fn a_module_in_php_is_made_by_php() {
    let folder = App::new(&cargo());
    let log = folder.root.join("ran.log");
    let script = folder.root.join("php.sh");
    std::fs::write(
        &script,
        format!("#!/bin/sh\necho \"$*\" >> '{}'\nexit 0\n", log.display()),
    )
    .unwrap();
    #[cfg(unix)]
    {
        use std::os::unix::fs::PermissionsExt;
        std::fs::set_permissions(&script, std::fs::Permissions::from_mode(0o755)).unwrap();
    }
    std::fs::create_dir_all(folder.root.join("Modules/.runtime/php")).unwrap();
    let app = folder.app(&script);

    app.command("module:make Shop Cart --lang=php --plain --disabled")
        .await
        .assert_successful();
    assert_eq!(
        std::fs::read_to_string(&log).unwrap(),
        "artisan module:make Shop Cart --lang=php --plain --disabled --no-interaction\n"
    );
}

fn range() -> String {
    let version = env!("CARGO_PKG_VERSION");
    let mut parts = version.split('.');
    match (parts.next(), parts.next()) {
        (Some("0"), Some(minor)) => format!("0.{minor}"),
        (Some(major), _) => major.to_owned(),
        _ => version.to_owned(),
    }
}
