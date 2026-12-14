// Package modules adds modules to a Laravel Go app by name, and runs or
// rolls back one module's migrations with module:migrate and
// module:migrate-rollback.
package modules

import (
	"context"
	"crypto/subtle"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"io/fs"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"slices"
	"strconv"
	"strings"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/console"
	"go.laravel.com/db"
	"go.laravel.com/str"
	"go.laravel.com/web"
)

// Module is a module written in Go. Name is its folder's name.
type Module struct {
	Name    string
	Package laravel.Package
}

type modules []Module

// companion is the modules of an app that only answers another app.
type companion struct{ modules }

// New returns a package that adds the modules to the app.
func New(list ...Module) laravel.Package { return modules(list) }

// Companion returns the modules of a companion: an app beside the main one,
// which passes web requests on to it. It only answers requests that carry the
// secret in MODULES_COMPANION_SECRET, which php artisan module:serve sets, and
// answers none without one. It believes what the main app says about the
// visitor.
func Companion(list ...Module) laravel.Package { return companion{list} }

func (c companion) Register(app *laravel.Registrar) error {
	secret := app.Env().String("MODULES_COMPANION_SECRET", "")
	app.Middleware(func(m *laravel.Middleware) {
		m.Proxies = []string{"127.0.0.1"}
		m.Global.Prepend(onlyTheMainApp(secret))
	})

	return c.modules.Register(app)
}

// onlyTheMainApp refuses a request without the secret.
type onlyTheMainApp string

func (secret onlyTheMainApp) Handle(r *web.Request, next web.Next) *web.Response {
	const header = "X-Module-Secret"
	if secret == "" || subtle.ConstantTimeCompare([]byte(secret), []byte(r.Header.Get(header))) != 1 {
		// The main app takes this status as "not my companion".
		return web.Abort(http.StatusMisdirectedRequest)
	}
	// A module that shows or logs the headers must not give the secret away.
	r.Header.Del(header)

	return next(r)
}

func (m modules) Register(app *laravel.Registrar) error {
	for _, module := range m {
		app.Packages(module.Package)
	}
	shared := command{modules: m, env: app.Env()}
	app.Commands(&migrate{shared}, &rollback{command: shared})

	return nil
}

// command is what the two commands share: they take one module, ask in
// production, and hand a module in another language to its companion.
type command struct {
	modules modules
	env     *config.Env
	force   bool
}

func (*command) Arguments() []laravel.Argument {
	return []laravel.Argument{{Name: "MODULE", Description: "The module's name, such as Blog", Required: true}}
}

func (m *command) Flags(flags *flag.FlagSet) {
	flags.BoolVar(&m.force, "force", false, "Run without asking in production")
}

// run calls act with the migrations of the module that the caller named.
// In a companion, the command called name runs instead, with the options.
func (m *command) run(ctx context.Context, c *console.Console, name string, options []string, act func(migrations []db.Migration) error) error {
	module := c.Args[0]
	if !slices.ContainsFunc(m.modules, func(own Module) bool { return own.Name == module }) {
		if language := language(module); language != "" && language != "go" {
			if m.force {
				options = append(options, "--force")
			}

			return handOver(ctx, c, append([]string{"exec", language, name, module}, options...))
		}
		var names []string
		for _, own := range m.modules {
			names = append(names, own.Name)
		}

		return fmt.Errorf("there's no module `%s` here; the modules are `%s`", module, strings.Join(names, "`, `"))
	}
	migrations, err := m.migrations(config.From(ctx), module)
	if err != nil {
		return err
	}
	if ok, err := c.ConfirmToProceed(ctx, m.force); err != nil {
		return err
	} else if !ok {
		return console.Exit(1)
	}

	return act(migrations)
}

// migrations returns what one module registers on its own. Two modules with a
// migration of the same name are an error. The migrator only sees one of them
// here, and would take its migration as already run.
func (m *command) migrations(cfg *config.Config, name string) ([]db.Migration, error) {
	registered := map[string][]db.Migration{}
	for _, module := range m.modules {
		migrations, err := laravel.Migrations(laravel.Options{Config: cfg, Env: m.env, Packages: []laravel.Package{module.Package}})
		if err != nil {
			return nil, err
		}
		registered[module.Name] = migrations
	}
	for _, module := range m.modules {
		if module.Name == name {
			continue
		}
		for _, migration := range registered[module.Name] {
			if slices.ContainsFunc(registered[name], func(own db.Migration) bool { return own.Name == migration.Name }) {
				return nil, fmt.Errorf("the modules `%s` and `%s` both have a migration named `%s`", name, module.Name, migration.Name)
			}
		}
	}

	return registered[name], nil
}

// migrate runs one module's pending migrations. Other modules' stay pending.
type migrate struct{ command }

func (*migrate) Name() string        { return "module:migrate" }
func (*migrate) Description() string { return "Run one module's pending migrations" }

func (m *migrate) Run(ctx context.Context, c *console.Console) error {
	return m.run(ctx, c, m.Name(), nil, func(migrations []db.Migration) error {
		ran, err := db.Migrator{
			DB:         db.From(ctx),
			Migrations: migrations,
			Starting:   func(name string) { c.Step("Migrating `" + name + "`...") },
		}.Migrate(ctx)
		switch {
		case err != nil:
			return err
		case ran == 0:
			c.Info("No pending migrations found.")
		default:
			c.Successf("%d %s ran.", ran, str.Plural("migration", ran))
		}

		return nil
	})
}

// rollback undoes the latest batch of one module's migrations. Other modules'
// migrations stay, even those that ran in the same batch.
type rollback struct {
	command
	step int
}

func (*rollback) Name() string        { return "module:migrate-rollback" }
func (*rollback) Description() string { return "Undo the latest batch of one module's migrations" }

func (r *rollback) Flags(flags *flag.FlagSet) {
	r.command.Flags(flags)
	flags.Func("step", "Undo this `number` of the module's migrations, instead of its latest batch", func(value string) error {
		step, err := strconv.Atoi(value)
		if err != nil || step < 1 {
			return errors.New("expected a whole number, 1 or more")
		}
		r.step = step

		return nil
	})
}

func (r *rollback) Run(ctx context.Context, c *console.Console) error {
	if config.From(ctx).Database.ProhibitDestructiveCommands {
		c.Warn("This command is prohibited from running in this environment.")

		return console.Exit(1)
	}
	var options []string
	if r.step > 0 {
		options = append(options, "--step="+strconv.Itoa(r.step))
	}

	return r.run(ctx, c, r.Name(), options, func(migrations []db.Migration) error {
		undone, err := db.Migrator{
			DB:         db.From(ctx),
			Migrations: migrations,
			Starting:   func(name string) { c.Step("Rolling back `" + name + "`...") },
		}.Rollback(ctx, r.step)
		switch {
		case err != nil:
			return err
		case undone == 0:
			c.Info("No migrations to roll back.")
		default:
			c.Successf("%d %s rolled back.", undone, str.Plural("migration", undone))
		}

		return nil
	})
}

// handOver runs the same command in the companion that has the module, which
// asks in production and respects the prohibition itself.
func handOver(ctx context.Context, c *console.Console, arguments []string) error {
	command := exec.CommandContext(ctx, os.Getenv("MODULES_RUNNER"), arguments...)
	command.Stdin, command.Stdout, command.Stderr = os.Stdin, c.Stdout(), c.Stderr()
	err := command.Run()
	if exit, ok := errors.AsType[*exec.ExitError](err); ok {
		return console.Exit(max(exit.ExitCode(), 1))
	}

	return err
}

// language reads the language of a module from its module.json. Only the main
// app knows the folder, so only it hands a module over.
func language(name string) string {
	folder := os.Getenv("MODULES_PATH")
	if folder == "" || !fs.ValidPath(name) || strings.Contains(name, "/") {
		return ""
	}
	content, err := os.ReadFile(filepath.Join(folder, name, "module.json"))
	if err != nil {
		return ""
	}
	module := struct{ Language string }{Language: "php"}
	if json.Unmarshal(content, &module) != nil {
		return ""
	}

	return module.Language
}
