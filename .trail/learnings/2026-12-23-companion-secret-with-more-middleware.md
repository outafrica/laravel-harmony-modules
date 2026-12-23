# The PHP companion's secret check and the app's own middleware

Laravel's `ApplicationBuilder::withMiddleware()` registers an `afterResolving` callback that builds a new
`Middleware` object and calls `setGlobalMiddleware()` with its list. A second `withMiddleware()` on the same
builder therefore replaces the first one's global middleware, so `OnlyTheMainApp`, prepended by
`PhpCompanion::configure()`, was gone as soon as an app added middleware, as the guide invites. Trusted proxies
survived, because `Middleware::trustProxies()` sets them statically on `TrustProxies`.

`configure()` now also puts `OnlyTheMainApp` first in a `booted` callback, when the HTTP kernel is resolved:
the kernel reads its middleware in `sendRequestThroughRouter()`, after bootstrapping, so that is late enough
for every builder call, and `prependMiddleware()` adds it only once. Found while moving laravel-harmony's e2e
onto this package, whose companion needs `statefulApi()`.

The test handles a real request through a second app made by `configure()`, so it must give the container
and the facades back to the test's app afterwards.
