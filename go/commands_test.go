package modules

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"testing"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/db/sqlite"
	"go.laravel.com/laraveltest"
	"go.laravel.com/schema"
)

// blog has two migrations that can be rolled back, and two seeders.
type blog struct{}

func (blog) Register(*laravel.Registrar) error { return nil }

func (blog) Migrations() []Migration {
	return []Migration{table("2026_01_01_000000_create_posts_table", "posts"), table("2026_01_02_000000_create_votes_table", "votes")}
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

// shop has one migration, which it adds to the app itself, so it has no Down,
// and no seeders.
type shop struct{}

func (shop) Register(app *laravel.Registrar) error {
	migration := table("2026_01_01_100000_create_orders_table", "orders")
	app.Migrations(db.Migration{Name: migration.Name, Run: migration.Run})

	return nil
}

func table(name, table string) Migration {
	return Migration{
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

	return laraveltest.New(t, laravel.Options{
		Config:   cfg,
		Drivers:  []db.Driver{sqlite.Driver},
		Packages: []laravel.Package{New(Module{"Blog", blog{}}, Module{"Shop", shop{}}).ProhibitDestructiveCommands(prohibit)},
	})
}

func TestRollbackUndoesTheLatestBatchOfOneModule(t *testing.T) {
	c := client(t, config.Testing, false)
	c.Command("module:migrate Blog").AssertSuccessful()
	c.Command("module:migrate Shop").AssertSuccessful()

	c.Command("module:migrate-rollback Blog").AssertSuccessful().AssertErrorOutputContains("2 migrations rolled back.")
	c.Command("module:migrate-status Blog --json").AssertOutputContains(`"ran":false,"batch":null},{"name":"2026_01_02_000000_create_votes_table","ran":false`)
	c.Command("module:migrate-status Shop --json").AssertOutputContains(`"ran":true,"batch":2`)
	c.Command("module:migrate-rollback Blog").AssertSuccessful().AssertErrorOutputContains("No migrations to roll back.")
}

func TestAMigrationWithoutDownIsNeverHalfRolledBack(t *testing.T) {
	c := client(t, config.Testing, false)
	c.Command("module:migrate Shop").AssertSuccessful()

	c.Command("module:migrate-rollback Shop").AssertFailed().
		AssertErrorOutputContains("nothing was rolled back, because the migration `2026_01_01_100000_create_orders_table` has no Down function")
	c.Command("module:migrate-status Shop --json").AssertOutputContains(`"ran":true,"batch":1`)
}

func TestAProhibitedRollbackNeverRuns(t *testing.T) {
	c := client(t, config.Production, true)
	c.Command("module:migrate Blog --force").AssertSuccessful()

	c.Command("module:migrate-rollback Blog --force").AssertExitCode(1).
		AssertErrorOutputContains("This command is prohibited from running in this environment.")
	c.Command("module:migrate-status Blog --json").AssertOutputContains(`"ran":true,"batch":1},{"name":"2026_01_02_000000_create_votes_table","ran":true`)
}

func TestModulesMigrationsRunWithLaravelsMigrate(t *testing.T) {
	c := client(t, config.Testing, false)

	c.Command("migrate").AssertSuccessful()
	c.Command("module:migrate-status Blog --json").AssertOutputContains(`"ran":true,"batch":1},{"name":"2026_01_02_000000_create_votes_table","ran":true,"batch":1}`)
	c.Command("module:migrate-status Shop --json").AssertOutputContains(`"ran":true,"batch":1`)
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

func TestCommandsDescribeThemselvesInTheCommandList(t *testing.T) {
	c := client(t, config.Testing, false)

	descriptions := map[string]string{
		"module:migrate":          "Run one module's pending migrations",
		"module:migrate-rollback": "Undo the latest batch of one module's migrations",
		"module:migrate-reset":    "Undo every one of a module's migrations",
		"module:migrate-status":   "List one module's migrations and whether each has run",
		"module:seed":             "Run one module's seeders",
	}
	list := c.Command("help").AssertSuccessful()
	for name, description := range descriptions {
		list.AssertOutputContains(name).AssertOutputContains(description)
		c.Command(name + " --help").AssertSuccessful().AssertOutputContains(description)
	}
}

func TestAnUnknownModuleIsRefusedWithTheModulesThatExist(t *testing.T) {
	c := client(t, config.Testing, false)

	c.Command("module:migrate Missing").AssertFailed().
		AssertErrorOutputContains("there's no module `Missing` here; the modules are `Blog`, `Shop`")
}

// companions makes a modules folder with a Rust module, Payments, its
// companion folder, a statuses file, and a companion program that says what
// it was asked to run and exits with 3. It returns the modules folder.
func companions(t *testing.T) string {
	folder := t.TempDir()
	if err := os.MkdirAll(filepath.Join(folder, "Payments"), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.MkdirAll(filepath.Join(folder, ".runtime", "rust"), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(folder, "Payments", "module.json"), []byte(`{"name": "Payments", "language": "rust", "routes": {"prefix": "payments"}}`), 0o644); err != nil {
		t.Fatal(err)
	}
	program := filepath.Join(t.TempDir(), "companion")
	script := `#!/bin/sh
case "$1" in
    queue:pause|queue:continue) echo "$1 $2 $3"; exit 0 ;;
    env) echo "host=$SERVER_HOST port=$SERVER_PORT secret=${#MODULES_COMPANION_SECRET} statuses=$MODULES_STATUSES cookie=$SESSION_COOKIE cloud=$PORT folder=$(basename "$PWD")"; exit 0 ;;
esac
echo "companion got: $*"
exit 3
`
	if err := os.WriteFile(program, []byte(script), 0o755); err != nil {
		t.Fatal(err)
	}
	t.Setenv("MODULES_PATH", folder)
	t.Setenv("MODULES_RUST_COMPANION", program)
	t.Setenv("MODULES_STATUSES", "file:"+filepath.Join(t.TempDir(), "modules_statuses.json"))

	return folder
}

func TestAModuleInAnotherLanguageIsHandedToItsCompanion(t *testing.T) {
	companions(t)
	c := client(t, config.Testing, false)

	c.Command("module:migrate Payments --force").AssertExitCode(3).
		AssertOutputContains("companion got: module:migrate Payments --force")
	c.Command("module:migrate-status Payments --json").AssertExitCode(3).
		AssertOutputContains("companion got: module:migrate-status Payments --json")
}

func TestANameOutsideTheModulesFolderIsNotHandedOver(t *testing.T) {
	companions(t)
	c := client(t, config.Testing, false)

	for _, name := range []string{"../Payments", "Payments/..", "/Payments"} {
		c.Command("module:migrate " + name).AssertFailed().AssertOutputMissing("companion got").
			AssertErrorOutputContains("there's no module")
	}
}

func TestMigrationNamesListsEveryModule(t *testing.T) {
	c := client(t, config.Testing, false)

	c.Command("module:migration-names").AssertSuccessful().AssertOutputContains(
		`{"Blog":["2026_01_01_000000_create_posts_table","2026_01_02_000000_create_votes_table"],"Shop":["2026_01_01_100000_create_orders_table"]}`)
}
