//! What only a companion does: answer nobody but the main app.

use laravel::http::{Middleware, MiddlewareConfig, Next, Request, Response};
use subtle::ConstantTimeEq;

const HEADER: &str = "x-module-secret";

/// Put the check before everything else, and trust the main app, which runs on the same machine.
pub(crate) fn protect(middleware: &mut MiddlewareConfig, secret: Option<String>) {
    middleware
        .trust_proxies(["127.0.0.1"])
        .prepend(OnlyTheMainApp(secret.filter(|secret| !secret.is_empty())));
}

#[derive(Clone)]
struct OnlyTheMainApp(Option<String>);

impl Middleware for OnlyTheMainApp {
    async fn handle(&self, mut request: Request, next: Next) -> laravel::Result<Response> {
        let allowed = match (&self.0, request.header(HEADER)) {
            (Some(secret), Some(sent)) => secret.as_bytes().ct_eq(sent.as_bytes()).into(),
            _ => false,
        };
        if !allowed {
            // The main app takes this status as "not my companion".
            laravel::abort!(421);
        }
        // A module that shows or logs the headers must not give the secret away.
        request.headers_mut().remove(HEADER);

        Ok(next.run(request).await)
    }
}
