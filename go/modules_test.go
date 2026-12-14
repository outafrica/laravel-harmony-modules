package modules

import (
	"context"
	"strings"
	"testing"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/routing"
	"go.laravel.com/web"
)

type named []string

func (n named) Register(app *laravel.Registrar) error {
	for _, name := range n {
		app.Migrations(db.Migration{Name: name, Run: func(context.Context) error { return nil }})
	}

	return nil
}

func TestMigrationsOfOneModule(t *testing.T) {
	command := command{modules: modules{{"Blog", named{"one", "two"}}, {"Comments", named{"three"}}}}

	migrations, err := command.migrations(&config.Config{}, "Blog")
	if err != nil || len(migrations) != 2 || migrations[0].Name != "one" || migrations[1].Name != "two" {
		t.Errorf("got %d migrations and the error %v", len(migrations), err)
	}
}

func TestTwoModulesWithTheSameMigrationName(t *testing.T) {
	command := command{modules: modules{{"Blog", named{"one", "two"}}, {"Comments", named{"two"}}}}

	for _, name := range []string{"Blog", "Comments"} {
		_, err := command.migrations(&config.Config{}, name)
		if err == nil || !strings.Contains(err.Error(), "`Blog`") || !strings.Contains(err.Error(), "`Comments`") || !strings.Contains(err.Error(), "`two`") {
			t.Errorf("%s: got the error %v", name, err)
		}
	}
}

// echo answers with what it can see of the request.
type echo struct{}

func (echo) Register(app *laravel.Registrar) error {
	app.Bare(func(route *routing.Router, _ *config.Config) {
		route.Get("/echo", func(r *web.Request) *web.Response {
			return web.Text("ip " + r.IP() + " secret " + r.Header.Get("X-Module-Secret") + ".")
		})
	})

	return nil
}

func TestACompanionOnlyAnswersTheMainApp(t *testing.T) {
	for _, test := range []struct{ set, sent string }{{"right", "wrong"}, {"right", ""}, {"right", "right "}, {"", ""}, {"", "x"}} {
		client := laraveltest.New(t, laravel.Options{
			Env:      config.NewEnv(map[string]string{"APP_ENV": "testing", "MODULES_COMPANION_SECRET": test.set}),
			Packages: []laravel.Package{Companion(Module{"Echo", echo{}})},
		})
		if test.sent != "" {
			client = client.WithHeader("X-Module-Secret", test.sent)
		}
		client.Get("/echo").AssertStatus(421)
		client.Get("/nothing").AssertStatus(421)
	}
}

func TestACompanionBelievesTheMainAppAndHidesTheSecret(t *testing.T) {
	client := laraveltest.New(t, laravel.Options{
		Env:      config.NewEnv(map[string]string{"APP_ENV": "testing", "MODULES_COMPANION_SECRET": "right"}),
		Packages: []laravel.Package{Companion(Module{"Echo", echo{}})},
	})
	client.WithIP("127.0.0.1").WithHeader("X-Module-Secret", "right").WithHeader("X-Forwarded-For", "9.9.9.9").
		Get("/echo").AssertOK().AssertSee("ip 9.9.9.9 secret .")
}

func TestAnAppWithItsOwnModulesAnswersEveryone(t *testing.T) {
	laraveltest.New(t, laravel.Options{
		Env:      config.NewEnv(map[string]string{"APP_ENV": "testing"}),
		Packages: []laravel.Package{New(Module{"Echo", echo{}})},
	}).Get("/echo").AssertOK()
}
