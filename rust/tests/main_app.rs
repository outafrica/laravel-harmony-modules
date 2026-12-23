//! A Rust main app with a module in Go, which runs in a companion.

use std::path::{Path, PathBuf};
use std::sync::atomic::{AtomicUsize, Ordering};

use laravel::Application;
use laravel::config::Env;
use laravel::config::database::ConnectionConfig;
use laravel::container::Registrar;
use laravel::foundation::ServiceProvider;
use laravel::testing::{MakesConsoleRequests, MakesHttpRequests};
use laravel_harmony_modules::Modules;
use tokio::io::{AsyncReadExt, AsyncWriteExt};

/// A module compiled into the app, under `/pages`.
struct Pages;

impl ServiceProvider for Pages {
    fn register(&self, app: &mut Registrar) {
        app.routing().web(|route| {
            route.get("/pages/hello", async || "hello from pages");
        });
    }
}

/// A folder with the Go module `Shop` and its companion, a script that records what it ran.
struct Folder {
    root: PathBuf,
}

impl Folder {
    fn new() -> Self {
        static NEXT: AtomicUsize = AtomicUsize::new(0);
        let root = std::env::temp_dir().join(format!(
            "harmony-main-app-{}-{}",
            std::process::id(),
            NEXT.fetch_add(1, Ordering::SeqCst)
        ));
        let _ = std::fs::remove_dir_all(&root);
        std::fs::create_dir_all(root.join("Modules/Shop")).unwrap();
        std::fs::create_dir_all(root.join("Modules/.runtime/go")).unwrap();
        std::fs::write(
            root.join("Modules/Shop/module.json"),
            r#"{"name": "Shop", "language": "go", "routes": {"prefix": "shop", "also": ["checkout"]}}"#,
        )
        .unwrap();
        let script = root.join("companion.sh");
        std::fs::write(
            &script,
            format!(
                "#!/bin/sh\necho \"$*\" >> '{}'\ncase \"$1\" in\n  queue:pause|queue:continue) echo \"$1 $2 $3\"; exit 0;;\n  serve) sleep 0.3; exit 0;;\nesac\nexit 3\n",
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

    fn app(&self, port: u16, store: Option<&str>) -> Application {
        let file = format!("file:{}", self.statuses().display());
        let store = store.map_or(file, str::to_owned);
        let variables: Vec<(String, String)> = [
            ("APP_ENV", "testing".to_owned()),
            (
                "APP_KEY",
                "base64:a2tra2tra2tra2tra2tra2tra2tra2tra2tra2tra2s=".to_owned(),
            ),
            ("MODULES_PATH", path(&self.root.join("Modules"))),
            ("MODULES_STATUSES", store),
            ("MODULES_GO_PORT", port.to_string()),
            ("MODULES_GO_COMPANION", path(&self.root.join("companion.sh"))),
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
                providers.add(Modules::default().with("Pages", Pages));
            })
            .create()
    }
}

impl Drop for Folder {
    fn drop(&mut self) {
        let _ = std::fs::remove_dir_all(&self.root);
    }
}

fn path(path: &Path) -> String {
    path.display().to_string()
}

/// A companion on a free port that answers every request with the request it got, or with `status`.
async fn listen(status: u16) -> u16 {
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
                    "HTTP/1.1 {status} Answer\r\nContent-Length: {}\r\nSet-Cookie: XSRF-TOKEN=abc; Path=/\r\nX-Request-Id: from-companion\r\nConnection: close\r\n\r\n{body}",
                    body.len()
                );
                let _ = socket.write_all(answer.as_bytes()).await;
            });
        }
    });
    port
}

/// A port where nothing listens.
async fn closed() -> u16 {
    let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
    listener.local_addr().unwrap().port()
}

#[tokio::test]
async fn it_forwards_a_modules_addresses_to_its_companion() {
    let folder = Folder::new();
    std::fs::write(folder.statuses(), r#"{"Shop": true}"#).unwrap();
    let app = folder.app(listen(200).await, None);

    let response = app
        .get("/shop/cart?item=1&item=2")
        .header("x-forwarded-host", "evil.example")
        .header("x-module-secret", "forged")
        .await;
    response.assert_ok();
    let seen = response.text();
    assert!(seen.starts_with("get /shop/cart?item=1&item=2 http/1.1"), "{seen}");
    assert!(!seen.contains("evil.example") && !seen.contains("forged"), "{seen}");
    let secret = seen
        .lines()
        .find_map(|line| line.strip_prefix("x-module-secret: "))
        .unwrap();
    assert_eq!(secret.trim().len(), 64, "{seen}");
    assert!(seen.contains("x-forwarded-for: "), "{seen}");
    assert!(seen.contains("x-forwarded-proto: http"), "{seen}");
    assert_ne!(response.header("x-request-id"), Some("from-companion"));
    let cookie = response.header("set-cookie").unwrap_or_default();
    assert!(cookie.contains("Path=/shop"), "{cookie}");

    app.get("/api/shop/items").await.assert_ok();
    app.get("/checkout").await.assert_ok();
    app.get("/pages/hello").await.assert_ok().assert_see("hello from pages");
}

#[tokio::test]
async fn a_disabled_or_unlisted_module_answers_404() {
    let folder = Folder::new();
    let port = listen(200).await;

    // Nothing lists Shop, which is in Go; Pages is compiled in, so it counts as enabled.
    let app = folder.app(port, None);
    app.get("/shop").await.assert_status(404);
    app.get("/pages/hello").await.assert_ok();

    std::fs::write(folder.statuses(), r#"{"Shop": true, "Pages": false}"#).unwrap();
    let app = folder.app(port, None);
    app.get("/shop").await.assert_ok();
    app.get("/pages/hello").await.assert_status(404);
    for dots in ["/shop/../pages/hello", "/shop/%2e%2e/admin", "/shop/./x"] {
        app.get(dots).await.assert_status(404);
    }
}

#[tokio::test]
async fn a_companion_that_is_down_or_foreign_gives_503() {
    let folder = Folder::new();
    std::fs::write(folder.statuses(), r#"{"Shop": true}"#).unwrap();

    let app = folder.app(closed().await, None);
    app.get("/shop")
        .await
        .assert_status(503)
        .assert_see("Service Unavailable");

    let app = folder.app(listen(421).await, None);
    app.get("/shop").await.assert_status(503);
}

#[tokio::test]
async fn module_exec_runs_a_command_in_the_companion() {
    let folder = Folder::new();
    let app = folder.app(closed().await, None);

    app.command("module:exec go -- queue:work --once")
        .await
        .assert_exit_code(3);
    assert_eq!(folder.ran(), "queue:work --once\n");

    app.command("module:exec python -- list").await.assert_failed();
}

#[tokio::test]
async fn module_migrate_hands_a_go_module_to_its_companion() {
    let folder = Folder::new();
    let app = folder.app(closed().await, None);

    app.command("module:migrate Shop --force").await.assert_exit_code(3);
    assert_eq!(folder.ran(), "module:migrate Shop --force\n");
    app.command("module:migrate Missing").await.assert_failed();
}

#[tokio::test]
async fn modules_are_disabled_and_enabled_in_the_statuses_file() {
    let folder = Folder::new();
    let port = listen(200).await;
    std::fs::write(folder.statuses(), r#"{"shop": true}"#).unwrap();
    let app = folder.app(port, None);

    app.command("module:disable Shop")
        .await
        .assert_successful()
        .assert_output_contains("queue:pause shop --no-interaction");
    let statuses: serde_json::Value =
        serde_json::from_str(&std::fs::read_to_string(folder.statuses()).unwrap()).unwrap();
    assert_eq!(
        statuses,
        serde_json::json!({"shop": false}),
        "the stored name keeps its case"
    );
    app.get("/shop").await.assert_status(404);

    app.command("module:enable shop").await.assert_successful();
    app.get("/shop").await.assert_ok();
    assert_eq!(
        folder.ran(),
        "queue:pause shop --no-interaction\nqueue:continue shop --no-interaction\n"
    );

    app.command("module:disable Nothing").await.assert_exit_code(1);
}

#[tokio::test]
async fn modules_are_listed_and_toggled_in_a_table() {
    let folder = Folder::new();
    let app = folder.app(listen(200).await, Some("table:module_statuses"));

    app.get("/shop").await.assert_status(404);
    app.command("module:enable Shop").await.assert_successful();
    app.get("/shop").await.assert_ok();

    let list = app.command("module:list").await;
    list.assert_successful();
    let output = list.output();
    for expected in ["Shop", "go", "/shop", "Enabled", "Pages", "rust", "/pages"] {
        assert!(output.contains(expected), "{output}");
    }
}

#[tokio::test]
async fn module_serve_stops_when_its_companion_stops() {
    let folder = Folder::new();
    let app = folder.app(closed().await, None);

    app.command("module:serve").await.assert_exit_code(1);
    assert_eq!(folder.ran(), "serve\n");
}

#[tokio::test]
async fn module_serve_needs_modules_in_another_language() {
    let folder = Folder::new();
    std::fs::remove_dir_all(folder.root.join("Modules/Shop")).unwrap();
    let app = folder.app(closed().await, None);

    app.command("module:serve").await.assert_failed();
}
