package modules

import (
	"context"
	"strings"
	"testing"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/db"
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
