package modules

import (
	"context"
	"errors"
	"path/filepath"
	"testing"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/db/sqlite"
	"go.laravel.com/laraveltest"
	"go.laravel.com/schema"
)

// blog has two migrations and two seeders.
type blog struct{}

func (blog) Register(app *laravel.Registrar) error {
	app.Migrations(table("2026_01_01_000000_create_posts_table", "posts"), table("2026_01_02_000000_create_votes_table", "votes"))

	return nil
}

func (blog) Seeders() []laravel.Seeder {
	return []laravel.Seeder{
		{Name: "posts", Run: func(ctx context.Context) error { return db.Table("posts").Insert(ctx, db.Values{"id": 1}) }},
		{Name: "votes", Run: func(ctx context.Context) error { return db.Table("votes").Insert(ctx, db.Values{"id": 1}) }},
		{Name: "broken", Run: func(ctx context.Context) error {
			if err := db.Table("posts").Insert(ctx, db.Values{"id": 2}); err != nil {
				return err
			}

			return errors.New("broken on purpose")
		}},
	}
}

// shop has one migration and no seeders.
type shop struct{}

func (shop) Register(app *laravel.Registrar) error {
	app.Migrations(table("2026_01_01_100000_create_orders_table", "orders"))

	return nil
}

func table(name, table string) db.Migration {
	return db.Migration{
		Name: name,
		Run: func(ctx context.Context) error {
			return schema.Create(ctx, table, func(t *schema.Blueprint) { t.ID() })
		},
		Down: func(ctx context.Context) error { return schema.Drop(ctx, table) },
	}
}

func client(t *testing.T, environment config.Environment, prohibit bool) *laraveltest.Client {
	cfg := laraveltest.Config()
	cfg.App.Env = environment
	cfg.Database.URL = "sqlite://" + filepath.Join(t.TempDir(), "database.sqlite")
	cfg.Database.ProhibitDestructiveCommands = prohibit

	return laraveltest.New(t, laravel.Options{
		Config:   cfg,
		Drivers:  []db.Driver{sqlite.Driver},
		Packages: []laravel.Package{New(Module{"Blog", blog{}}, Module{"Shop", shop{}})},
	})
}

func TestResetUndoesEveryBatchOfOneModule(t *testing.T) {
	c := client(t, config.Testing, false)
	c.Command("module:migrate Blog").AssertSuccessful()
	c.Command("module:migrate Shop").AssertSuccessful()
	c.Command("module:migrate-rollback Blog --step=1").AssertSuccessful()
	c.Command("module:migrate Blog").AssertSuccessful()

	c.Command("module:migrate-reset Blog").AssertSuccessful().AssertErrorOutputContains("2 migrations rolled back.")
	c.Command("module:migrate-status Shop --json").AssertSuccessful().
		AssertOutputContains(`[{"name":"2026_01_01_100000_create_orders_table","ran":true,"batch":2}]`)
	c.Command("module:migrate-reset Blog").AssertSuccessful().AssertErrorOutputContains("No migrations to roll back.")
}

func TestAProhibitedResetNeverRuns(t *testing.T) {
	c := client(t, config.Production, true)
	c.Command("module:migrate Blog --force").AssertSuccessful()

	c.Command("module:migrate-reset Blog --force").AssertExitCode(1).
		AssertErrorOutputContains("This command is prohibited from running in this environment.")
	c.Command("module:migrate-status Blog --json").AssertOutputContains(`"ran":true,"batch":1},{"name":"2026_01_02_000000_create_votes_table","ran":true`)
}

func TestStatusListsOneModulesMigrations(t *testing.T) {
	c := client(t, config.Testing, false)
	c.Command("module:migrate-status Blog").AssertSuccessful().AssertOutputContains("2026_01_01_000000_create_posts_table").
		AssertOutputContains("pending").AssertOutputMissing("orders")

	c.Command("module:migrate Blog").AssertSuccessful()
	c.Command("module:migrate Shop").AssertSuccessful()
	c.Command("module:migrate-rollback Blog --step=1").AssertSuccessful()
	c.Command("module:migrate-status Blog").AssertSuccessful().AssertOutputContains("ran").AssertOutputContains("pending").
		AssertOutputMissing("orders")
	c.Command("module:migrate-status Blog --json").AssertSuccessful().AssertOutputContains(
		`[{"name":"2026_01_01_000000_create_posts_table","ran":true,"batch":1},{"name":"2026_01_02_000000_create_votes_table","ran":false,"batch":null}]`)
}

func TestSeedRunsTheModulesSeeders(t *testing.T) {
	c := client(t, config.Testing, false)
	c.Command("module:migrate Blog").AssertSuccessful()

	c.Command("module:seed Blog --class=posts").AssertSuccessful().AssertErrorOutputContains("Database seeded.")
	c.Command("module:seed Blog --class=posts").AssertFailed() // the row is there already
	c.Command("module:seed Blog --class=missing").AssertFailed().AssertErrorOutputContains("seeder `missing` isn't in the module `Blog`")
	c.Command("module:seed Blog --class=broken").AssertFailed().AssertErrorOutputContains("broken on purpose")
	c.Command("module:seed Shop").AssertSuccessful().AssertErrorOutputContains("The module `Shop` has no seeders.")
}

func TestSeedRunsEverySeederInOneTransaction(t *testing.T) {
	c := client(t, config.Testing, false)
	c.Command("module:migrate Blog").AssertSuccessful()

	// broken writes post 2 and fails, so nothing that ran before it is kept either.
	c.Command("module:seed Blog").AssertFailed()
	c.Command("module:seed Blog --class=posts").AssertSuccessful()
	c.Command("module:seed Blog --class=votes").AssertSuccessful()
}

func TestProductionAsksBeforeSeeding(t *testing.T) {
	c := client(t, config.Production, false)
	c.Command("module:migrate Blog --force").AssertSuccessful()

	c.Command("module:seed Blog --class=posts").AssertFailed()
	c.Command("module:seed Blog --class=posts --force").AssertSuccessful()
}
