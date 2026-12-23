package modules

import (
	"net"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"slices"
	"strconv"
	"strings"
	"testing"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/db/sqlite"
	"go.laravel.com/laraveltest"
	"go.laravel.com/routing"
	"go.laravel.com/web"
)

// pages is a module compiled into the app, with a page below its prefix.
type pages struct{}

func (pages) Register(app *laravel.Registrar) error {
	app.Web(func(route *routing.Router, _ *config.Config) {
		route.Get("/pages/hello", func(*web.Request) *web.Response { return web.Text("hello from Go") })
	})

	return nil
}

// mainClient is a Go app with Pages compiled in, and Payments in Rust.
func mainClient(t *testing.T) *laraveltest.Client {
	t.Helper()
	cfg := laraveltest.Config()
	cfg.Database.URL = "sqlite://" + filepath.Join(t.TempDir(), "database.sqlite")

	return laraveltest.New(t, laravel.Options{
		Config:   cfg,
		Drivers:  []db.Driver{sqlite.Driver},
		Packages: []laravel.Package{New(Module{"Pages", pages{}})},
	})
}

// listen starts a companion on a free port of this machine, for MODULES_RUST_PORT.
func listen(t *testing.T, handler http.HandlerFunc) {
	t.Helper()
	listener, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	server := httptest.NewUnstartedServer(handler)
	server.Listener.Close()
	server.Listener = listener
	server.Start()
	t.Cleanup(server.Close)
	t.Setenv("MODULES_RUST_PORT", strconv.Itoa(listener.Addr().(*net.TCPAddr).Port))
}

func statuses(t *testing.T, content string) {
	t.Helper()
	file := strings.TrimPrefix(os.Getenv("MODULES_STATUSES"), "file:")
	if err := os.WriteFile(file, []byte(content), 0o644); err != nil {
		t.Fatal(err)
	}
}

func TestAModuleInAnotherLanguageIsForwardedToItsCompanion(t *testing.T) {
	companions(t)
	statuses(t, `{"Payments": true}`)
	var sent http.Header
	listen(t, func(w http.ResponseWriter, r *http.Request) {
		sent = r.Header.Clone()
		http.SetCookie(w, &http.Cookie{Name: "XSRF-TOKEN", Value: "token", Path: "/"})
		_, _ = w.Write([]byte("rust saw " + r.Method + " " + r.URL.RequestURI() + " for " + r.Host))
	})
	c := mainClient(t)

	c.WithHeader("X-Module-Secret", "forged").WithHeader("X-Forwarded-Host", "evil.test").
		Get("/payments/orders?page=2&tag=a;b").AssertOK().AssertSee("rust saw GET /payments/orders?page=2&tag=a;b").
		AssertHeaderContains("Set-Cookie", "Path=/payments")
	if got := sent.Get("X-Module-Secret"); len(got) != 64 || got == "forged" {
		t.Errorf("the companion got the secret %q", got)
	}
	if got := sent.Get("X-Forwarded-Host"); got == "evil.test" {
		t.Errorf("the companion got the visitor's own X-Forwarded-Host")
	}
	c.Get("/api/payments/refunds").AssertOK().AssertSee("rust saw GET /api/payments/refunds")
	c.Get("/paymentsx").AssertNotFound()
}

func TestTheCompanionsHeadersReplaceTheMainAppsOwn(t *testing.T) {
	companions(t)
	statuses(t, `{"Payments": true}`)
	listen(t, func(w http.ResponseWriter, _ *http.Request) {
		// Laravel Rust and Laravel Go set these themselves, as the main app's SecurityHeaders does.
		w.Header().Set("X-Frame-Options", "DENY")
		w.Header().Set("X-Content-Type-Options", "nosniff")
		_, _ = w.Write([]byte("rust"))
	})

	res := mainClient(t).Get("/payments").AssertOK()
	for name, want := range map[string]string{"X-Frame-Options": "DENY", "X-Content-Type-Options": "nosniff"} {
		if got := res.Header.Values(name); !slices.Equal(got, []string{want}) {
			t.Errorf("%s is %q, want only the companion's %q", name, got, want)
		}
	}
}

func TestADisabledModuleAnswers404(t *testing.T) {
	companions(t)
	called := false
	listen(t, func(http.ResponseWriter, *http.Request) { called = true })
	c := mainClient(t)

	// Unlisted, as in PHP: disabled.
	c.Get("/payments").AssertNotFound()
	statuses(t, `{"Payments": false, "Pages": false}`)
	c.Get("/payments").AssertNotFound()
	c.Get("/pages/hello").AssertNotFound()
	statuses(t, `{"Payments": true}`)
	c.Get("/payments/./x").AssertNotFound()
	c.Get("/payments/%2e%2e/x").AssertNotFound()
	if called {
		t.Error("the companion got a request for a disabled module, or with dots")
	}
	// Compiled in and unlisted: enabled, as no command records it.
	c.Get("/pages/hello").AssertOK().AssertSee("hello from Go")
}

func TestACompanionThatIsDownOrForeignAnswers503(t *testing.T) {
	companions(t)
	statuses(t, `{"Payments": true}`)
	listen(t, func(w http.ResponseWriter, _ *http.Request) { w.WriteHeader(http.StatusMisdirectedRequest) })
	mainClient(t).Get("/payments").AssertStatus(http.StatusServiceUnavailable)

	listener, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	t.Setenv("MODULES_RUST_PORT", strconv.Itoa(listener.Addr().(*net.TCPAddr).Port))
	listener.Close()
	mainClient(t).Get("/payments").AssertStatus(http.StatusServiceUnavailable)
}

func TestTheCompanionGetsItsSettings(t *testing.T) {
	companions(t)
	t.Setenv("PORT", "9999")
	t.Setenv("MODULES_RUST_PORT", "8799")

	mainClient(t).Command("module:exec rust env").AssertSuccessful().
		AssertOutputContains("host=127.0.0.1 port=8799 secret=64 statuses=file:/").
		AssertOutputContains("_rust_session cloud= folder=rust")
}

func TestExecRunsACommandInTheCompanion(t *testing.T) {
	companions(t)
	c := mainClient(t)

	c.Command("module:exec rust -- queue:work --queue=payments").AssertExitCode(3).
		AssertOutputContains("companion got: queue:work --queue=payments")
	c.Command("module:exec python list").AssertFailed().AssertErrorOutputContains("there's no companion for python")
}

func TestDisableAndEnableChangeTheStatusAndTheQueue(t *testing.T) {
	companions(t)
	c := mainClient(t)

	c.Command("module:disable payments").AssertSuccessful().
		AssertErrorOutputContains("Module [Payments] disabled.").AssertOutputContains("queue:pause payments --no-interaction")
	content, _ := os.ReadFile(strings.TrimPrefix(os.Getenv("MODULES_STATUSES"), "file:"))
	if !strings.Contains(string(content), `"Payments": false`) {
		t.Errorf("the statuses file has %s", content)
	}
	c.Command("module:list").AssertSuccessful().AssertOutputContains("Payments").AssertOutputContains("Disabled").
		AssertOutputContains("Pages").AssertOutputContains("Enabled")

	c.Command("module:enable Payments").AssertSuccessful().AssertOutputContains("queue:continue payments --no-interaction")
	content, _ = os.ReadFile(strings.TrimPrefix(os.Getenv("MODULES_STATUSES"), "file:"))
	if !strings.Contains(string(content), `"Payments": true`) {
		t.Errorf("the statuses file has %s", content)
	}
	c.Command("module:disable Nothing").AssertFailed().AssertErrorOutputContains("There's no module `Nothing` here.")
}

func TestStatusesInATable(t *testing.T) {
	companions(t)
	t.Setenv("MODULES_STATUSES", "table:module_statuses")
	c := mainClient(t)

	c.Command("migrate").AssertSuccessful()
	c.Command("module:enable Payments").AssertSuccessful()
	c.AssertDatabaseHas("module_statuses", db.Values{"name": "Payments", "enabled": true})
	c.Command("module:disable PAYMENTS").AssertSuccessful()
	c.AssertDatabaseHas("module_statuses", db.Values{"name": "Payments", "enabled": false})
	c.AssertDatabaseCount("module_statuses", 1)
	c.Get("/payments").AssertNotFound()
}

func TestServeStopsWhenACompanionStops(t *testing.T) {
	companions(t)

	mainClient(t).Command("module:serve").AssertExitCode(1).
		AssertErrorOutputContains("Starting the rust companion on port 8701.").
		AssertErrorOutputContains("The rust companion stopped")
}

func TestServeNeedsModulesInAnotherLanguage(t *testing.T) {
	t.Setenv("MODULES_PATH", t.TempDir())

	mainClient(t).Command("module:serve").AssertFailed().AssertErrorOutputContains("there are no modules in another language")
}

func TestASQLitePathIsWrittenAsEachLanguageReadsIt(t *testing.T) {
	t.Setenv("DATABASE_URL", "sqlite:///tmp/my app/database.sqlite")
	env := config.NewEnv(map[string]string{})
	for language, want := range map[string]string{
		// Laravel Rust decodes the path, and Laravel Go takes it as it is.
		"rust": "DATABASE_URL=sqlite:///tmp/my%20app/database.sqlite",
		"go":   "DATABASE_URL=sqlite:///tmp/my app/database.sqlite",
	} {
		c := &companion{language: language, environment: map[string]string{}}
		variables := c.variables(env)
		if !slices.Contains(variables, want) {
			got := slices.DeleteFunc(variables, func(v string) bool { return !strings.HasPrefix(v, "DATABASE_URL=") })
			t.Errorf("%s: want %q, got %v", language, want, got)
		}
	}
}
