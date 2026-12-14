use laravel::Application;
use laravel::config::Env;
use laravel::container::Registrar;
use laravel::foundation::ServiceProvider;
use laravel::http::Request;
use laravel::testing::MakesHttpRequests;
use laravel_harmony_modules::Modules;

/// Answers with what it can see of the request.
struct Echo;

impl ServiceProvider for Echo {
    fn register(&self, app: &mut Registrar) {
        app.routing().web(|route| {
            route.get("/echo", async |request: Request| {
                format!("ip {:?} secret {:?}", request.ip(), request.header("x-module-secret"))
            });
        });
    }
}

fn application(modules: Modules, secret: &str) -> Application {
    Application::configure()
        .replace_env(Env::from_iter([
            ("APP_ENV", "testing"),
            ("APP_KEY", "base64:a2tra2tra2tra2tra2tra2tra2tra2tra2tra2tra2s="),
            ("MODULES_COMPANION_SECRET", secret),
        ]))
        .with_providers(|providers| {
            providers.add(modules.with("Echo", Echo));
        })
        .create()
}

#[tokio::test]
async fn a_companion_only_answers_the_main_app() {
    for (set, sent) in [
        ("right", "wrong"),
        ("right", ""),
        ("right", "right2"),
        ("", ""),
        ("", "x"),
    ] {
        let app = application(Modules::companion(), set);
        for path in ["/echo", "/nothing"] {
            app.get(path).header("x-module-secret", sent).await.assert_status(421);
        }
        app.get("/echo").await.assert_status(421);
    }
}

#[tokio::test]
async fn a_companion_hides_the_secret_from_its_modules() {
    let app = application(Modules::companion(), "right");
    app.get("/echo")
        .header("x-module-secret", "right")
        .await
        .assert_ok()
        .assert_see("secret None");
}

#[tokio::test]
async fn an_app_with_its_own_modules_answers_everyone() {
    application(Modules::default(), "").get("/echo").await.assert_ok();
}
