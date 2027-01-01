//! The commands of a main app for its modules in other languages: `module:serve`, `module:exec`,
//! `module:enable`, `module:disable` and `module:list`.

use std::process::{ExitStatus, Stdio};
use std::sync::Arc;
use std::time::Duration;

use laravel::console::{Console, clap};
use laravel::container::Inject;
use laravel::db::{Connection, DatabaseManager};

use crate::main_app::{Found, MainApp, set_status};

/// The main app, when this app is one. A companion has none.
pub(crate) struct Main(pub(crate) Option<Arc<MainApp>>);

impl Main {
    pub(crate) fn app(&self) -> laravel::Result<&MainApp> {
        self.0
            .as_deref()
            .ok_or_else(|| laravel::Error::msg("a companion has no modules of its own to run"))
    }
}

/// The default connection, when the statuses are in a table.
pub(crate) async fn connection(store: &str) -> laravel::Result<Option<Connection>> {
    if !store.starts_with("table:") {
        return Ok(None);
    }
    let manager = laravel::container::resolve::<DatabaseManager>().await?;
    Ok(Some(manager.default_connection()?))
}

fn exit_code(status: ExitStatus) -> u8 {
    status.code().and_then(|code| u8::try_from(code).ok()).unwrap_or(1)
}

impl MainApp {
    /// Runs a command in the companion of a language, with this terminal, and returns its status.
    pub(crate) async fn run(&self, language: &str, arguments: &[String]) -> laravel::Result<u8> {
        let companion = self.companion(language)?;
        companion.compile().await?;
        let status = companion.process(arguments).status().await?;
        Ok(exit_code(status))
    }
}

/// Run the companions that answer web requests for modules in other languages.
///
/// It stops when a companion stops, or when it is asked to stop; then it asks every companion to
/// stop, and allows them 35 seconds.
#[derive(clap::Parser)]
#[command(name = "module:serve")]
pub(crate) struct Serve {
    /// The companions to run, such as go (default: those that have modules).
    languages: Vec<String>,
}

#[laravel::console::command]
impl Serve {
    async fn handle(self, main: Inject<Main>, console: &mut Console) -> laravel::Result<u8> {
        let app = main.app()?;
        let languages = if self.languages.is_empty() {
            app.languages()
        } else {
            self.languages
        };
        if languages.is_empty() {
            return Err(laravel::Error::msg(format!(
                "there are no modules in another language in {}",
                app.folder.display()
            )));
        }
        let mut companions = Vec::new();
        for language in &languages {
            let companion = app.companion(language)?;
            companion.compile().await?;
            companions.push(companion);
        }

        let mut children = Vec::new();
        for companion in companions {
            console.info(format!(
                "Starting the {} companion on port {}.",
                companion.language, companion.port
            ));
            let mut process = companion.server();
            process.stdin(Stdio::null()).kill_on_drop(true);
            let child = process.spawn().map_err(|error| {
                laravel::Error::msg(format!("the {} companion could not start: {error}", companion.language))
            })?;
            children.push((companion.language.clone(), child));
        }

        let stopped = wait_for_any(&mut children);
        let status = tokio::select! {
            why = stopped => {
                console.error(why);
                1
            }
            () = asked_to_stop() => 0,
        };
        stop(&mut children).await;
        Ok(status)
    }
}

/// Waits for the first companion to stop, and says which and why.
async fn wait_for_any(children: &mut [(String, tokio::process::Child)]) -> String {
    let waits = children.iter_mut().map(|(language, child)| {
        Box::pin(async move {
            let status = child.wait().await;
            match status {
                Ok(status) => format!("The {language} companion stopped: {status}."),
                Err(error) => format!("The {language} companion stopped: {error}."),
            }
        })
    });
    futures_select_all(waits.collect()).await
}

/// The first of the futures to finish.
async fn futures_select_all<F: Future<Output = String> + Unpin>(mut futures: Vec<F>) -> String {
    std::future::poll_fn(move |cx| {
        for future in &mut futures {
            if let std::task::Poll::Ready(why) = std::pin::Pin::new(future).poll(cx) {
                return std::task::Poll::Ready(why);
            }
        }
        std::task::Poll::Pending
    })
    .await
}

/// SIGINT or SIGTERM.
async fn asked_to_stop() {
    let mut terminate = match tokio::signal::unix::signal(tokio::signal::unix::SignalKind::terminate()) {
        Ok(signal) => signal,
        Err(_) => return std::future::pending().await,
    };
    tokio::select! {
        _ = tokio::signal::ctrl_c() => {}
        _ = terminate.recv() => {}
    }
}

/// Asks every companion to stop before waiting for any, so that they finish their requests at the
/// same time. Rust and Go give a request 30 seconds. The PHP companion's workers are in its process
/// group, so they get the signals too.
async fn stop(children: &mut [(String, tokio::process::Child)]) {
    let target = |language: &str, child: &tokio::process::Child| {
        let pid = child.id().and_then(|pid| i32::try_from(pid).ok())?;
        Some(if language == "php" { -pid } else { pid })
    };
    let targets: Vec<Option<i32>> = children
        .iter()
        .map(|(language, child)| target(language, child))
        .collect();
    for pid in targets.iter().flatten() {
        // SAFETY: kill only sends a signal to a process, or process group, this command started.
        unsafe { libc::kill(*pid, libc::SIGTERM) };
    }
    for ((language, child), pid) in children.iter_mut().zip(targets) {
        if tokio::time::timeout(Duration::from_secs(35), child.wait())
            .await
            .is_err()
        {
            let _ = child.kill().await;
        }
        if language == "php"
            && let Some(group) = pid
        {
            // The workers may outlive the server they belong to.
            // SAFETY: as above.
            unsafe { libc::kill(group, libc::SIGKILL) };
        }
    }
}

/// Run a command in the companion of the modules in another language, such as:
/// module:exec go -- queue:work
#[derive(clap::Parser)]
#[command(name = "module:exec")]
pub(crate) struct Exec {
    /// The companion's language, such as go.
    language: String,
    /// The command and its options.
    #[arg(required = true, trailing_var_arg = true, allow_hyphen_values = true)]
    command: Vec<String>,
}

#[laravel::console::command]
impl Exec {
    async fn handle(self, main: Inject<Main>) -> laravel::Result<u8> {
        main.app()?.run(&self.language, &self.command).await
    }
}

/// Enable modules, and continue their queues.
#[derive(clap::Parser)]
#[command(name = "module:enable")]
pub(crate) struct Enable {
    /// The modules' names, such as Blog.
    #[arg(required = true)]
    modules: Vec<String>,
}

#[laravel::console::command]
impl Enable {
    async fn handle(self, main: Inject<Main>, console: &mut Console) -> laravel::Result<u8> {
        toggle(main.app()?, &self.modules, true, console).await
    }
}

/// Disable modules: their addresses answer 404, and their queues are paused.
#[derive(clap::Parser)]
#[command(name = "module:disable")]
pub(crate) struct Disable {
    /// The modules' names, such as Blog.
    #[arg(required = true)]
    modules: Vec<String>,
}

#[laravel::console::command]
impl Disable {
    async fn handle(self, main: Inject<Main>, console: &mut Console) -> laravel::Result<u8> {
        toggle(main.app()?, &self.modules, false, console).await
    }
}

async fn toggle(app: &MainApp, names: &[String], enable: bool, console: &mut Console) -> laravel::Result<u8> {
    let connection = connection(&app.store).await?;
    let mut failed = false;
    for name in names {
        let Some(module) = app.module(name) else {
            console.error(format!("There's no module `{name}` here."));
            failed = true;
            continue;
        };
        set_status(connection.as_ref(), &app.store, &module.name, enable).await?;
        console.success(format!(
            "Module [{}] {}.",
            module.name,
            if enable { "enabled" } else { "disabled" }
        ));
        if !queue(app, &module, enable, console).await {
            failed = true;
        }
    }
    Ok(u8::from(failed))
}

/// Pauses or continues the module's queue, named after it in lower case, so that workers leave its
/// jobs waiting while it's disabled.
async fn queue(app: &MainApp, module: &Found, enable: bool, console: &mut Console) -> bool {
    let command = if enable { "queue:continue" } else { "queue:pause" };
    let queue = module.name.to_lowercase();
    let arguments = [command.to_owned(), queue.clone(), "--no-interaction".to_owned()];
    let mut process = if app.compiled(&module.name) {
        match std::env::current_exe() {
            Ok(program) => {
                let mut process = tokio::process::Command::new(program);
                process.args(&arguments);
                process
            }
            Err(error) => {
                console.warn(format!("The queue `{queue}` could not be changed: {error}."));
                return false;
            }
        }
    } else if app.companions.contains_key(&module.language) {
        let companion = match app.companion(&module.language) {
            Ok(companion) => companion,
            Err(error) => {
                console.warn(format!("The queue `{queue}` could not be changed: {error}."));
                return false;
            }
        };
        if let Err(error) = companion.compile().await {
            console.warn(format!("The queue `{queue}` could not be changed: {error}."));
            return false;
        }
        companion.process(&arguments)
    } else {
        return true;
    };
    match process.stdin(Stdio::null()).output().await {
        Ok(output) => {
            let mut text = String::from_utf8_lossy(&output.stdout).into_owned();
            text.push_str(&String::from_utf8_lossy(&output.stderr));
            let text = text.trim();
            if !output.status.success() {
                console.warn(format!("The queue `{queue}` could not be changed: {text}"));
                return false;
            }
            if !text.is_empty() {
                console.line(text);
            }
            true
        }
        Err(error) => {
            console.warn(format!("The queue `{queue}` could not be changed: {error}."));
            false
        }
    }
}

/// List the modules, their languages, addresses and statuses.
#[derive(clap::Parser)]
#[command(name = "module:list")]
pub(crate) struct List {}

#[laravel::console::command]
impl List {
    async fn handle(self, main: Inject<Main>, console: &mut Console) -> laravel::Result<u8> {
        let app = main.app()?;
        let connection = connection(&app.store).await?;
        let mut seen = std::collections::HashSet::new();
        let mut rows = Vec::new();
        let compiled = app.own.iter().filter_map(|own| app.module(own));
        for module in app.found.iter().cloned().chain(compiled) {
            if !seen.insert(module.name.to_lowercase()) {
                continue;
            }
            let on = crate::status::status(
                connection.as_ref(),
                &app.store,
                &module.name,
                app.compiled(&module.name),
            )
            .await?;
            let state = if on { "Enabled" } else { "Disabled" };
            rows.push([
                module.name.clone(),
                module.language.clone(),
                format!("/{}", module.prefix),
                state.to_owned(),
            ]);
        }
        console.table(["Module", "Language", "Address", "Status"], rows);
        Ok(0)
    }
}
