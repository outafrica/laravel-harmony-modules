//! A Rust main app with a module in PHP, which runs in the PHP companion.

use std::path::PathBuf;
use std::sync::atomic::{AtomicUsize, Ordering};

use laravel::Application;
use laravel::config::Env;
use laravel::config::database::ConnectionConfig;
use laravel::testing::{MakesConsoleRequests, MakesHttpRequests};
use laravel_harmony_modules::Modules;
use tokio::io::{AsyncReadExt, AsyncWriteExt};

/// A folder with the PHP module `Store`, its companion folder, and a `php` program that records
/// what it ran and where.
struct Folder {
    root: PathBuf,
}

impl Folder {
    fn new() -> Self {
        static NEXT: AtomicUsize = AtomicUsize::new(0);
        let root = std::env::temp_dir().join(format!(
            "harmony-php-modules-{}-{}",
            std::process::id(),
            NEXT.fetch_add(1, Ordering::SeqCst)
        ));
        let _ = std::fs::remove_dir_all(&root);
        std::fs::create_dir_all(root.join("Modules/Store")).unwrap();
        std::fs::create_dir_all(root.join("Modules/.runtime/php/public")).unwrap();
        std::fs::write(
            root.join("Modules/Store/module.json"),
            r#"{"name": "Store", "language": "php", "routes": {"prefix": "store"}}"#,
        )
        .unwrap();
        let script = root.join("php");
        std::fs::write(
            &script,
            format!(
                "#!/bin/sh\nlog='{}'\nif [ \"$1\" = -S ]; then echo \"$* in $(basename \"$PWD\") workers=$PHP_CLI_SERVER_WORKERS\" >> \"$log\"; exit 0; fi\nif [ \"$2\" = env ]; then echo \"log=$LOG_CHANNEL modules=$MODULES_PATH secret=${{#MODULES_COMPANION_SECRET}} cargo=$CARGO_MANIFEST_DIR path=${{PATH:+set}} in $(basename \"$PWD\")\" >> \"$log\"; exit 0; fi\necho \"$* in $(basename \"$PWD\")\" >> \"$log\"\ncase \"$2\" in\n  queue:pause|queue:continue) exit 0;;\nesac\nexit 3\n",
                root.join("ran.log").display()
            ),
        )
        .unwrap();
        #[cfg(unix)]
        {
            use std::os::unix::fs::PermissionsExt;
            std::fs::set_permissions(&script, std::fs::Permissions::from_mode(0o755)).unwrap();
        }
        Self { root }
    }

    fn statuses(&self) -> PathBuf {
        self.root.join("modules_statuses.json")
    }

    fn ran(&self) -> String {
        std::fs::read_to_string(self.root.join("ran.log")).unwrap_or_default()
    }

    fn app(&self, port: u16) -> Application {
        let variables: Vec<(String, String)> = [
            ("APP_ENV", "testing".to_owned()),
            (
                "APP_KEY",
                "base64:a2tra2tra2tra2tra2tra2tra2tra2tra2tra2tra2s=".to_owned(),
            ),
            ("MODULES_PATH", self.root.join("Modules").display().to_string()),
            ("MODULES_STATUSES", format!("file:{}", self.statuses().display())),
            ("MODULES_PHP_PORT", port.to_string()),
            ("MODULES_PHP_COMPANION", self.root.join("php").display().to_string()),
        ]
        .into_iter()
        .map(|(name, value)| (name.to_owned(), value))
        .collect();
        Application::configure()
            .replace_env(Env::from_iter(variables))
            .with_config(|config, _| {
                let mut memory = ConnectionConfig::new("sqlite::memory:");
                memory.max_connections = 1;
                config.database.default = "primary".into();
                config.database.connections.insert("primary".into(), memory);
            })
            .with_providers(|providers| {
                providers.add(Modules::default());
            })
            .create()
    }
}

impl Drop for Folder {
    fn drop(&mut self) {
        let _ = std::fs::remove_dir_all(&self.root);
    }
}

/// A PHP companion on a free port that answers with the request it got.
async fn listen() -> u16 {
    let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
    let port = listener.local_addr().unwrap().port();
    tokio::spawn(async move {
        while let Ok((mut socket, _)) = listener.accept().await {
            tokio::spawn(async move {
                let mut request = Vec::new();
                let mut buffer = [0; 4096];
                while !request.windows(4).any(|w| w == b"\r\n\r\n") {
                    match socket.read(&mut buffer).await {
                        Ok(0) | Err(_) => return,
                        Ok(read) => request.extend_from_slice(&buffer[..read]),
                    }
                }
                let body = String::from_utf8_lossy(&request).to_lowercase();
                let answer = format!(
                    "HTTP/1.1 200 OK\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{body}",
                    body.len()
                );
                let _ = socket.write_all(answer.as_bytes()).await;
            });
        }
    });
    port
}

#[tokio::test]
async fn a_php_module_is_forwarded_to_the_php_companion_with_the_secret() {
    let folder = Folder::new();
    std::fs::write(folder.statuses(), r#"{"Store": true}"#).unwrap();
    let app = folder.app(listen().await);

    let response = app.get("/store/cart?item=1").await;
    response.assert_ok();
    let seen = response.text();
    assert!(seen.starts_with("get /store/cart?item=1 http/1.1"), "{seen}");
    let secret = seen
        .lines()
        .find_map(|line| line.strip_prefix("x-module-secret: "))
        .unwrap();
    assert_eq!(secret.trim().len(), 64, "{seen}");
}

#[tokio::test]
async fn a_php_modules_commands_run_with_artisan_in_the_php_companion() {
    let folder = Folder::new();
    let app = folder.app(8703);

    app.command("module:migrate Store --force").await.assert_exit_code(3);
    app.command("module:migrate-rollback Store --force")
        .await
        .assert_exit_code(3);
    app.command("module:exec php -- queue:work --queue=store")
        .await
        .assert_exit_code(3);
    assert_eq!(
        folder.ran(),
        "artisan module:migrate Store --force in php\nartisan module:migrate-rollback Store --force in php\nartisan queue:work --queue=store in php\n"
    );
}

#[tokio::test]
async fn disabling_a_php_module_pauses_its_queue_in_the_php_companion() {
    let folder = Folder::new();
    let app = folder.app(8703);

    app.command("module:disable Store").await.assert_successful();
    app.command("module:enable Store").await.assert_successful();
    assert_eq!(
        folder.ran(),
        "artisan queue:pause store --no-interaction in php\nartisan queue:continue store --no-interaction in php\n"
    );
}

#[tokio::test]
async fn the_php_companion_gets_only_the_settings_laravel_php_takes() {
    let folder = Folder::new();
    let app = folder.app(8703);

    app.command("module:exec php env").await.assert_successful();
    let modules = folder.root.join("Modules").display().to_string();
    assert_eq!(
        folder.ran(),
        format!("log=stderr modules={modules} secret=64 cargo= path=set in php\n")
    );
}

#[tokio::test]
async fn the_php_companion_serves_from_its_public_folder() {
    let folder = Folder::new();
    let app = folder.app(8799);

    app.command("module:serve php").await.assert_exit_code(1);
    assert_eq!(
        folder.ran(),
        "-S 127.0.0.1:8799 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php in public workers=4\n"
    );
}

#[tokio::test]
async fn a_php_module_without_the_php_companion_says_how_to_make_it() {
    let folder = Folder::new();
    std::fs::remove_dir_all(folder.root.join("Modules/.runtime/php")).unwrap();
    let app = folder.app(8703);

    let result = app.command("module:migrate Store").await;
    result.assert_failed();
    let output = format!("{}{}", result.output(), result.error_output());
    assert!(
        output.contains("make it as the guide \"Run PHP modules in a Go or Rust app\" shows"),
        "{output}"
    );
}
