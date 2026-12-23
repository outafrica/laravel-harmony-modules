# Headers a Go main app sends with a companion's answer

Laravel Go's `SecurityHeaders` is the first global middleware, before `TrustHosts`, and the forwarding sits right
after `TrustHosts`, so it runs inside it. `SecurityHeaders` sets `X-Frame-Options` and `X-Content-Type-Options` on the
`web.Response` only when they are missing. A forwarded answer is a `web.WrapHandler` stream, whose header map is
empty when the middleware looks, so it sets both. Those are written to the `http.ResponseWriter` before the stream
runs, and `httputil.ReverseProxy` then adds the companion's headers with `Add`: two of each, and a module's own
`DENY` beside the main app's `SAMEORIGIN`.

`ModifyResponse` now deletes from the writer every header the companion sends, so the companion's win. Found by
laravel-harmony's e2e with a Go main app and a Rust companion. A PHP module sends neither header, so Go to PHP
never showed it. The Rust main app's forwarding has no such problem.
