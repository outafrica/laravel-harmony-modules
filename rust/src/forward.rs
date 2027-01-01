//! Sends a request for a module in another language to the companion that runs it.

use std::collections::HashMap;
use std::time::Duration;

use axum::body::Body;
use http::{HeaderMap, HeaderName, HeaderValue, Uri, header};
use hyper_util::client::legacy::Client;
use hyper_util::client::legacy::connect::HttpConnector;
use hyper_util::rt::TokioExecutor;
use laravel::db::DatabaseManager;
use laravel::http::{IntoResponse, Middleware, Next, Request, Response, StatusCode};

use crate::main_app::{Found, MainApp};

/// The forwarding middleware. [`crate::Modules`] puts it right after `TrustHosts`, before the
/// session starts: the companion reads the cookies itself, so this app never opens the session
/// that the companion is using.
pub(crate) struct Forward {
    /// Each address prefix, with its module.
    routes: HashMap<String, Route>,
    store: String,
    debug: bool,
    shared: bool,
    secret: String,
    client: Client<HttpConnector, Body>,
}

#[derive(Clone)]
struct Route {
    module: String,
    prefix: String,
    /// The companion's language, port and timeout. A module compiled into this app has none.
    companion: Option<(String, u16, Duration)>,
}

impl Forward {
    pub(crate) fn new(app: &MainApp) -> Self {
        let mut routes = HashMap::new();
        for Found {
            name,
            language,
            prefix,
            also,
        } in app.routed()
        {
            let companion = app.companions.get(&language);
            // A module in a language without a companion is left alone.
            if companion.is_none() && language != "rust" {
                continue;
            }
            let route = Route {
                module: name,
                prefix: prefix.clone(),
                companion: companion.map(|c| (c.language.clone(), c.port, c.timeout)),
            };
            for address in [prefix.clone(), format!("api/{prefix}")].into_iter().chain(also) {
                routes.insert(address, route.clone());
            }
        }
        // The default connector ignores HTTP_PROXY: the secret must not leave this machine.
        Self {
            routes,
            store: app.store.clone(),
            debug: app.debug,
            shared: app.shared,
            secret: app.secret.clone(),
            client: Client::builder(TokioExecutor::new()).build_http(),
        }
    }

    /// The module that owns the address: the one with the longest address that the path starts with,
    /// segment by segment, so that a module can own `auth/login` while another owns `auth`.
    fn find(&self, path: &str) -> Option<&Route> {
        find_in(&self.routes, path)
    }

    /// 503, with the reason only in debug. The reason is always logged.
    fn unavailable(&self, module: &str, reason: String) -> Response {
        tracing::warn!(module, error = %reason, "forwarding to a module failed");
        let body = if self.debug {
            reason
        } else {
            "Service Unavailable".to_owned()
        };
        (StatusCode::SERVICE_UNAVAILABLE, body).into_response()
    }
}

impl Middleware for Forward {
    async fn handle(&self, request: Request, next: Next) -> laravel::Result<Response> {
        let Some(route) = self.find(request.path()).cloned() else {
            return Ok(next.run(request).await);
        };
        if has_dots(request.uri().path()) {
            laravel::abort!(404);
        }
        let enabled = if self.store.starts_with("table:") {
            let manager = laravel::container::resolve::<DatabaseManager>().await?;
            crate::status::status(
                Some(&manager.default_connection()?),
                &self.store,
                &route.module,
                route.companion.is_none(),
            )
            .await?
        } else {
            crate::status::status(None, &self.store, &route.module, route.companion.is_none()).await?
        };
        if !enabled {
            laravel::abort!(404);
        }
        let Some((language, port, timeout)) = route.companion.clone() else {
            return Ok(next.run(request).await);
        };

        let ip = request.ip().to_string();
        let id = request.id().unwrap_or_default().to_owned();
        let origin = request.origin();
        let (scheme, host) = origin.split_once("://").unwrap_or(("http", &origin));
        let (scheme, host) = (scheme.to_owned(), host.to_owned());

        let mut request = request.into_http();
        let path = request.uri().path_and_query().map_or("/", |path| path.as_str());
        *request.uri_mut() = format!("http://127.0.0.1:{port}{path}").parse::<Uri>()?;
        *request.version_mut() = http::Version::HTTP_11;

        let headers = request.headers_mut();
        remove_connection_headers(headers);
        let untrusted: Vec<HeaderName> = headers
            .keys()
            .filter(|name| {
                let name = name.as_str();
                name == "forwarded" || name.starts_with("x-forwarded-") || name.starts_with("x-module-")
            })
            .cloned()
            .collect();
        for name in untrusted {
            headers.remove(name);
        }
        let forwarded_port = host
            .rsplit_once(':')
            .map(|(_, port)| port.to_owned())
            .filter(|port| port.parse::<u16>().is_ok())
            .unwrap_or_else(|| if scheme == "https" { "443" } else { "80" }.to_owned());
        for (name, value) in [
            ("host", host.clone()),
            ("x-forwarded-for", ip),
            ("x-forwarded-host", host),
            ("x-forwarded-proto", scheme),
            ("x-forwarded-port", forwarded_port),
            ("x-module-secret", self.secret.clone()),
            ("x-request-id", id),
        ] {
            headers.insert(HeaderName::from_static(name), HeaderValue::from_str(&value)?);
        }

        // A companion that sends nothing for its timeout has given up.
        let answer = match tokio::time::timeout(timeout, self.client.request(request)).await {
            Ok(Ok(answer)) => answer,
            Ok(Err(error)) => {
                return Ok(self.unavailable(
                    &route.module,
                    format!(
                        "The {language} companion does not answer on port {port}. Is module:serve running? {error}"
                    ),
                ));
            }
            Err(_) => {
                return Ok(self.unavailable(
                    &route.module,
                    format!(
                        "The {language} companion sent nothing for {} seconds.",
                        timeout.as_secs()
                    ),
                ));
            }
        };
        if answer.status() == StatusCode::MISDIRECTED_REQUEST {
            return Ok(self.unavailable(
                &route.module,
                format!(
                    "port {port} belongs to another app, or to a companion that started with another APP_KEY; start module:serve again, or set MODULES_{}_PORT",
                    language.to_uppercase()
                ),
            ));
        }
        let mut answer = answer.map(Body::new);
        let headers = answer.headers_mut();
        remove_connection_headers(headers);
        // This app sends the same request ID itself.
        headers.remove("x-request-id");
        if !self.shared {
            under_prefix(headers, &format!("/{}", route.prefix));
        }
        Ok(Response::new(answer))
    }
}

/// Whether the address has a `.` or `..` segment, which some servers resolve, so that it could
/// reach another module than the one it names. Encoded dots and backslashes count.
pub(crate) fn has_dots(path: &str) -> bool {
    let decoded = percent_decode(path);
    decoded
        .split(['/', '\\'])
        .any(|segment| segment == "." || segment == "..")
}

pub(crate) fn percent_decode(path: &str) -> String {
    let bytes = path.as_bytes();
    let mut decoded = Vec::with_capacity(bytes.len());
    let mut i = 0;
    while i < bytes.len() {
        if bytes[i] == b'%'
            && i + 2 < bytes.len()
            && bytes[i + 1].is_ascii_hexdigit()
            && bytes[i + 2].is_ascii_hexdigit()
        {
            let hex = std::str::from_utf8(&bytes[i + 1..i + 3]).unwrap_or("00");
            decoded.push(u8::from_str_radix(hex, 16).unwrap_or(0));
            i += 3;
            continue;
        }
        decoded.push(bytes[i]);
        i += 1;
    }
    String::from_utf8_lossy(&decoded).into_owned()
}

/// Moves the module's `XSRF-TOKEN` cookie below its address. PHP, Rust and Go all call this cookie
/// the same, and JavaScript sends it back with forms. Below the module's own address, the browser
/// prefers this one.
pub(crate) fn under_prefix(headers: &mut HeaderMap, prefix: &str) {
    let cookies: Vec<HeaderValue> = headers.get_all(header::SET_COOKIE).iter().cloned().collect();
    if cookies.is_empty() {
        return;
    }
    headers.remove(header::SET_COOKIE);
    for cookie in cookies {
        let moved = cookie.to_str().ok().and_then(|line| {
            let mut parts = line.split(';').map(str::trim);
            let name = parts.next()?.split_once('=')?.0;
            if name != "XSRF-TOKEN" {
                return None;
            }
            let mut kept = vec![line.split(';').next()?.trim().to_owned()];
            for attribute in parts {
                match attribute.split_once('=') {
                    Some((key, value)) if key.trim().eq_ignore_ascii_case("path") => {
                        if value.trim() != "/" && !value.trim().is_empty() {
                            return None;
                        }
                    }
                    _ => kept.push(attribute.to_owned()),
                }
            }
            kept.push(format!("Path={prefix}"));
            HeaderValue::from_str(&kept.join("; ")).ok()
        });
        headers.append(header::SET_COOKIE, moved.unwrap_or(cookie));
    }
}

/// Removes the headers that describe one connection, including any that `Connection` names.
fn remove_connection_headers(headers: &mut HeaderMap) {
    let named: Vec<HeaderName> = headers
        .get_all(header::CONNECTION)
        .iter()
        .filter_map(|value| value.to_str().ok())
        .flat_map(|value| value.split(','))
        .filter_map(|name| name.trim().parse().ok())
        .collect();
    for name in named {
        headers.remove(name);
    }
    for name in [
        "connection",
        "keep-alive",
        "proxy-authenticate",
        "proxy-authorization",
        "te",
        "trailer",
        "transfer-encoding",
        "upgrade",
    ] {
        headers.remove(name);
    }
}

fn find_in<'a>(routes: &'a HashMap<String, Route>, path: &str) -> Option<&'a Route> {
    let mut path = path.trim_matches('/');
    loop {
        if let Some(route) = routes.get(path) {
            return Some(route);
        }
        path = path.rsplit_once('/')?.0;
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn the_longest_address_wins() {
        let route = |module: &str| Route {
            module: module.to_owned(),
            prefix: module.to_owned(),
            companion: None,
        };
        let routes = HashMap::from([
            ("auth".to_owned(), route("Auth")),
            ("auth/login".to_owned(), route("Login")),
            ("api/auth".to_owned(), route("Auth")),
            ("admin/blog".to_owned(), route("Blog")),
        ]);
        let found = |path: &str| find_in(&routes, path).map(|r| r.module.as_str());
        assert_eq!(found("/auth/login"), Some("Login"));
        assert_eq!(found("/auth/login/"), Some("Login"));
        assert_eq!(found("/auth/login/two-factor"), Some("Login"));
        assert_eq!(found("/auth/logout"), Some("Auth"));
        assert_eq!(found("/auth"), Some("Auth"));
        assert_eq!(found("/api/auth/user"), Some("Auth"));
        assert_eq!(found("/admin/blog/posts"), Some("Blog"));
        assert_eq!(found("/admin"), None);
        assert_eq!(found("/authors"), None);
        assert_eq!(found("/"), None);
        assert_eq!(found(""), None);
    }

    #[test]
    fn dots_are_found_also_when_encoded() {
        for path in [
            "/blog/../admin",
            "/blog/./x",
            "/blog/%2e%2e/admin",
            "/blog\\..\\admin",
            "/blog/..",
        ] {
            assert!(has_dots(path), "{path}");
        }
        for path in ["/blog", "/blog/a.b", "/blog/...", "/blog/.well-known"] {
            assert!(!has_dots(path), "{path}");
        }
    }

    #[test]
    fn only_the_xsrf_cookie_at_the_root_moves() {
        let mut headers = HeaderMap::new();
        for cookie in [
            "XSRF-TOKEN=abc; Path=/; SameSite=Lax",
            "app_session=x; Path=/; HttpOnly",
            "XSRF-TOKEN=def; Path=/elsewhere",
        ] {
            headers.append(header::SET_COOKIE, HeaderValue::from_static(cookie));
        }
        under_prefix(&mut headers, "/payments");
        let cookies: Vec<&str> = headers
            .get_all(header::SET_COOKIE)
            .iter()
            .map(|v| v.to_str().unwrap())
            .collect();
        assert_eq!(
            cookies,
            [
                "XSRF-TOKEN=abc; SameSite=Lax; Path=/payments",
                "app_session=x; Path=/; HttpOnly",
                "XSRF-TOKEN=def; Path=/elsewhere"
            ]
        );
    }
}
