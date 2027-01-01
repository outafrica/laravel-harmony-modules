// Package modules adds modules to a Laravel Go app by name, with commands for
// one module: module:migrate, module:migrate-rollback, module:migrate-reset,
// module:migrate-status and module:seed.
//
// In a main app, made with New, it also runs the app's modules in Rust in a
// companion beside the app: it forwards their addresses to it, and adds
// module:serve, module:exec, module:enable, module:disable and module:list.
// Companion makes the other side: the app that a main app forwards to.
package modules

import (
	"context"
	"crypto/subtle"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"net/http"
	"slices"
	"strconv"
	"strings"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/console"
	"go.laravel.com/db"
	"go.laravel.com/event"
	"go.laravel.com/factory"
	laravelmiddleware "go.laravel.com/middleware"
	"go.laravel.com/str"
	"go.laravel.com/web"
)

// Module is a module written in Go. Name is its folder's name.
//
// A Package with a Migrations method has migrations that can be rolled back,
// and one with a Seeders method has seeders, which module:seed runs:
//
//	func (Module) Migrations() []modules.Migration { return migrations.All }
//	func (Module) Seeders() []laravel.Seeder { return seeders.All }
type Module struct {
	Name    string
	Package laravel.Package
}

// Modules is the package that adds modules to an app.
type Modules struct {
	modules    modules
	companion  bool
	prohibited bool
}

type modules []Module

// New returns a package that adds the modules to the app.
func New(list ...Module) *Modules { return &Modules{modules: list} }

// Companion returns the modules of a companion: an app beside the main one,
// which passes web requests on to it. It only answers requests that carry the
// secret in MODULES_COMPANION_SECRET, which php artisan module:serve sets, and
// answers none without one. It believes what the main app says about the
// visitor.
func Companion(list ...Module) *Modules { return &Modules{modules: list, companion: true} }

// ProhibitDestructiveCommands makes module:migrate-rollback and
// module:migrate-reset refuse to run, even with --force, as PHP's
// Module::prohibitDestructiveCommands() does. Laravel Go's own migrate:fresh
// still runs.
func (m *Modules) ProhibitDestructiveCommands(prohibit bool) *Modules {
	m.prohibited = prohibit

	return m
}

func (m *Modules) Register(app *laravel.Registrar) error {
	if m.companion {
		secret := app.Env().String("MODULES_COMPANION_SECRET", "")
		app.Middleware(func(middleware *laravel.Middleware) {
			middleware.TrustedProxies = []string{"127.0.0.1"}
			middleware.Global.Prepend(onlyTheMainApp(secret))
		})
	}
	for _, module := range m.modules {
		app.Packages(module.Package)
		if own, ok := module.Package.(migrated); ok {
			app.Migrations(laravelMigrations(own.Migrations())...)
		}
	}
	shared := command{modules: m.modules, env: app.Env(), prohibited: m.prohibited}
	if !m.companion {
		main, err := m.main(app)
		if err != nil {
			return err
		}
		shared.app = main
	}
	app.Commands(&migrate{command: shared}, &rollback{command: shared}, &reset{command: shared}, &status{command: shared}, &seed{command: shared}, &names{command: shared})

	return nil
}

// main adds what a main app needs for modules in other languages: the
// forwarding to their companions, the statuses table when MODULES_STATUSES
// names one, and module:serve, module:exec, module:enable, module:disable and
// module:list.
func (m *Modules) main(app *laravel.Registrar) (*mainApp, error) {
	env, cfg := app.Env(), app.Config()
	folder := modulesFolder(env, cfg)
	list, err := discover(folder)
	if err != nil {
		return nil, err
	}
	main := &mainApp{env: env, base: cfg.App.BasePath, folder: folder, store: statusStore(env, cfg), found: list, own: m.modules, companions: map[string]*companion{}}
	// modules.Enabled reads it in this app, as it reads MODULES_STATUSES in a companion.
	own := map[string]bool{}
	for _, module := range m.modules {
		own[strings.ToLower(module.Name)] = true
	}
	mainApps.Store(mainStatuses{store: main.store, own: own})
	if table, ok := strings.CutPrefix(main.store, "table:"); ok {
		if !statusTable.MatchString(table) {
			return nil, fmt.Errorf("modules: MODULES_STATUSES names the table %q, which is not a table name", table)
		}
		app.Migrations(statusesMigration(table))
	}
	for _, language := range []string{"rust", "php"} {
		c, err := companionFor(language, env, cfg, folder)
		if err != nil {
			main.problem = err
		} else {
			main.companions[language] = c
		}
	}

	// The app's own modules answer 404 too while disabled, below their prefix.
	routes := slices.Clone(list)
	for _, own := range m.modules {
		if !slices.ContainsFunc(list, func(module found) bool { return strings.EqualFold(module.Name, own.Name) }) {
			routes = append(routes, found{Name: own.Name, Language: "go", Prefix: strings.ToLower(own.Name)})
		}
	}
	forward := newForward(routes, main.companions, main.store, secret(env), cfg.App.Debug, sharedLogin(cfg))
	app.Middleware(func(middleware *laravel.Middleware) {
		// Right after the host is checked: the companion runs the rest itself.
		index := slices.IndexFunc(middleware.Global, func(own web.Middleware) bool {
			_, ok := own.(laravelmiddleware.TrustHosts)

			return ok
		})
		middleware.Global = slices.Insert(middleware.Global, index+1, web.Middleware(forward))
	})
	app.Commands(&serve{app: main}, &execute{app: main}, &toggle{app: main, enable: true}, &toggle{app: main}, &listing{app: main}, &makeModule{app: main})

	return main, nil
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

// seeded is a module's Package that has seeders.
type seeded interface {
	Seeders() []laravel.Seeder
}

// command is what the commands share: they take one module, and hand a module
// in another language to its companion. Those with force ask in production.
type command struct {
	// app is the main app, which hands a module in another language to its
	// companion. A companion has none.
	app        *mainApp
	modules    modules
	env        *config.Env
	prohibited bool
	force      bool
}

func (*command) Arguments() []laravel.Argument {
	return []laravel.Argument{{Name: "MODULE", Description: "The module's name, such as Blog", Required: true}}
}

// forced adds --force to a command's flags.
func (m *command) forced(flags *flag.FlagSet) {
	flags.BoolVar(&m.force, "force", false, "Run without asking in production")
}

// find returns the module that the caller named. In another language, its
// companion runs the command called name, with the options, and find returns
// nil and that command's error.
func (m *command) find(ctx context.Context, c *console.Console, name string, options []string) (*Module, error) {
	module := c.Args[0]
	if index := slices.IndexFunc(m.modules, func(own Module) bool { return own.Name == module }); index >= 0 {
		return &m.modules[index], nil
	}
	if other, ok := m.other(module); ok {
		if m.force {
			options = append(options, "--force")
		}

		return nil, m.app.run(ctx, c, other.Language, append([]string{name, other.Name}, options...)...)
	}
	var names []string
	for _, own := range m.modules {
		names = append(names, own.Name)
	}

	return nil, fmt.Errorf("there's no module `%s` here; the modules are `%s`", module, strings.Join(names, "`, `"))
}

// confirmed asks in production, unless --force.
func (m *command) confirmed(ctx context.Context, c *console.Console) error {
	if ok, err := c.ConfirmToProceed(ctx, m.force); err != nil {
		return err
	} else if !ok {
		return console.Exit(1)
	}

	return nil
}

// migrations returns one module's migrations: those of its Migrations method,
// and any its Register method adds to the app, which have no Down. Two modules
// with a migration of the same name are an error. The migrator only sees one
// of them here, and would take its migration as already run.
func (m *command) migrations(cfg *config.Config, name string) ([]Migration, error) {
	registered, err := m.registered(cfg)
	if err != nil {
		return nil, err
	}
	for _, module := range m.modules {
		if module.Name == name {
			continue
		}
		for _, migration := range registered[module.Name] {
			if slices.ContainsFunc(registered[name], func(own Migration) bool { return own.Name == migration.Name }) {
				return nil, fmt.Errorf("the modules `%s` and `%s` both have a migration named `%s`", name, module.Name, migration.Name)
			}
		}
	}

	return registered[name], nil
}

// registered returns every module's migrations, by module name.
func (m *command) registered(cfg *config.Config) (map[string][]Migration, error) {
	registered := map[string][]Migration{}
	for _, module := range m.modules {
		var list []Migration
		if own, ok := module.Package.(migrated); ok {
			list = own.Migrations()
		}
		added, err := laravel.Migrations(laravel.Options{Config: cfg, Env: m.env, Packages: []laravel.Package{module.Package}})
		if err != nil {
			return nil, err
		}
		for _, migration := range added {
			list = append(list, Migration{Name: migration.Name, Run: migration.Run, NoTransaction: migration.NoTransaction})
		}
		registered[module.Name] = list
	}

	return registered, nil
}

// migrator calls act with the named module's migrations, once someone agrees
// in production. In another language, the module's companion runs the command
// called name instead, with the options.
func (m *command) migrator(ctx context.Context, c *console.Console, name string, options []string, act func(migrations []Migration) error) error {
	module, err := m.find(ctx, c, name, options)
	if module == nil {
		return err
	}
	migrations, err := m.migrations(config.From(ctx), module.Name)
	if err != nil {
		return err
	}
	if err := m.confirmed(ctx, c); err != nil {
		return err
	}

	return act(migrations)
}

// forbidden says whether the commands that undo migrations are prohibited,
// and says so when they are.
func (m *command) forbidden(c *console.Console) bool {
	if m.prohibited {
		c.Warn("This command is prohibited from running in this environment.")

		return true
	}

	return false
}

// undoer rolls back the migrations, and says which one it is starting.
func (*command) undoer(ctx context.Context, c *console.Console, migrations []Migration) undoer {
	return undoer{conn: db.From(ctx), migrations: migrations, starting: func(name string) { c.Step("Rolling back `" + name + "`...") }}
}

func rolledBack(c *console.Console, undone int) {
	if undone == 0 {
		c.Info("No migrations to roll back.")
	} else {
		c.Successf("%d %s rolled back.", undone, str.Plural("migration", undone))
	}
}

// migrate runs one module's pending migrations. Other modules' stay pending.
type migrate struct{ command }

func (*migrate) Name() string                { return "module:migrate" }
func (*migrate) Description() string         { return "Run one module's pending migrations" }
func (m *migrate) Flags(flags *flag.FlagSet) { m.forced(flags) }

func (m *migrate) Run(ctx context.Context, c *console.Console) error {
	return m.migrator(ctx, c, m.Name(), nil, func(migrations []Migration) error {
		migrator := db.Migrator{DB: db.From(ctx), Migrations: laravelMigrations(migrations)}
		migrator.Starting = func(name string) { c.Step("Migrating `" + name + "`...") }
		ran, err := migrator.Migrate(ctx)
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
	r.forced(flags)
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
	if r.forbidden(c) {
		return console.Exit(1)
	}
	var options []string
	if r.step > 0 {
		options = append(options, "--step="+strconv.Itoa(r.step))
	}

	return r.migrator(ctx, c, r.Name(), options, func(migrations []Migration) error {
		undone, err := r.undoer(ctx, c, migrations).rollback(ctx, r.step)
		if err != nil {
			return err
		}
		rolledBack(c, undone)

		return nil
	})
}

// reset undoes every one of a module's migrations that has run. Other
// modules' migrations stay, even those that ran in the same batches.
type reset struct{ command }

func (*reset) Name() string                { return "module:migrate-reset" }
func (*reset) Description() string         { return "Undo every one of a module's migrations" }
func (r *reset) Flags(flags *flag.FlagSet) { r.forced(flags) }

func (r *reset) Run(ctx context.Context, c *console.Console) error {
	if r.forbidden(c) {
		return console.Exit(1)
	}

	return r.migrator(ctx, c, r.Name(), nil, func(migrations []Migration) error {
		undoer := r.undoer(ctx, c, migrations)
		ran, err := undoer.ran(ctx)
		if err != nil {
			return err
		}
		undone := 0
		if ran > 0 {
			if undone, err = undoer.rollback(ctx, ran); err != nil {
				return err
			}
		}
		rolledBack(c, undone)

		return nil
	})
}

// status lists one module's migrations, and whether each has run.
type status struct {
	command
	json bool
}

func (*status) Name() string        { return "module:migrate-status" }
func (*status) Description() string { return "List one module's migrations and whether each has run" }

func (s *status) Flags(flags *flag.FlagSet) {
	flags.BoolVar(&s.json, "json", false, "Print the status as one JSON list, for php artisan module:migrate-status --json")
}

func (s *status) Run(ctx context.Context, c *console.Console) error {
	var options []string
	if s.json {
		options = append(options, "--json")
	}
	module, err := s.find(ctx, c, s.Name(), options)
	if module == nil {
		return err
	}
	migrations, err := s.migrations(config.From(ctx), module.Name)
	if err != nil {
		return err
	}
	statuses, err := db.Migrator{DB: db.From(ctx), Migrations: laravelMigrations(migrations)}.Status(ctx)
	if err != nil {
		return err
	}
	statuses = slices.DeleteFunc(statuses, func(status db.MigrationStatus) bool { return !status.Registered })

	if s.json {
		type entry struct {
			Name  string `json:"name"`
			Ran   bool   `json:"ran"`
			Batch *int   `json:"batch"`
		}
		list := make([]entry, len(statuses))
		for i, status := range statuses {
			list[i] = entry{Name: status.Name, Ran: status.Batch > 0}
			if status.Batch > 0 {
				list[i].Batch = &status.Batch
			}
		}
		encoded, err := json.Marshal(list)
		if err != nil {
			return err
		}
		c.Line(string(encoded))

		return nil
	}
	if len(statuses) == 0 {
		c.Info("No migrations found.")

		return nil
	}
	rows := make([][]string, len(statuses))
	for i, status := range statuses {
		rows[i] = []string{status.Name, "", c.Paint(console.Warning, "pending")}
		if status.Batch > 0 {
			rows[i] = []string{status.Name, strconv.Itoa(status.Batch), c.Paint(console.Success, "ran")}
		}
	}
	c.Table([]string{"Migration", "Batch", "Status"}, rows)

	return nil
}

// seed runs one module's seeders, in order, or the one that --class names.
// They run in one transaction, so a failure keeps nothing that they wrote.
type seed struct {
	command
	class string
}

func (*seed) Name() string        { return "module:seed" }
func (*seed) Description() string { return "Run one module's seeders" }

func (s *seed) Flags(flags *flag.FlagSet) {
	s.forced(flags)
	flags.StringVar(&s.class, "class", "", "Run the seeder with this `name`, instead of all of the module's seeders")
}

func (s *seed) Run(ctx context.Context, c *console.Console) error {
	var options []string
	if s.class != "" {
		options = append(options, "--class="+s.class)
	}
	module, err := s.find(ctx, c, s.Name(), options)
	if module == nil {
		return err
	}
	var seeders []laravel.Seeder
	if own, ok := module.Package.(seeded); ok {
		seeders = own.Seeders()
	}
	if s.class != "" {
		index := slices.IndexFunc(seeders, func(seeder laravel.Seeder) bool { return seeder.Name == s.class })
		if index < 0 {
			names := make([]string, len(seeders))
			for i, seeder := range seeders {
				names[i] = seeder.Name
			}

			return fmt.Errorf("seeder `%s` isn't in the module `%s`; its seeders are `%s`", s.class, module.Name, strings.Join(names, "`, `"))
		}
		seeders = seeders[index : index+1]
	}
	if len(seeders) == 0 {
		c.Info("The module `" + module.Name + "` has no seeders.")

		return nil
	}
	if err := s.confirmed(ctx, c); err != nil {
		return err
	}

	ctx = factory.WithFaker(ctx, factory.FakerOf(ctx))
	err = db.Transaction(db.From(ctx).Context(ctx), func(ctx context.Context) error {
		for _, seeder := range seeders {
			c.Step("Seeding `" + seeder.Name + "`...")
			run := ctx
			if seeder.WithoutEvents {
				run = event.Muted(run)
			}
			if err := seeder.Run(run); err != nil {
				return fmt.Errorf("seeder `%s` failed: %w", seeder.Name, err)
			}
		}

		return nil
	})
	if err != nil {
		return err
	}
	c.Success("Database seeded.")

	return nil
}

// other finds a module in another language, which its companion has, by
// the exact name of its folder. Only the main app hands a module over.
func (m *command) other(name string) (found, bool) {
	if m.app == nil {
		return found{}, false
	}
	for _, module := range m.app.found {
		if module.Name == name && module.Language != "go" {
			return module, true
		}
	}

	return found{}, false
}

// names prints the migration names of every module, so that php artisan
// module:migrate can check that no two migrations in any language share one.
type names struct{ command }

func (*names) Name() string { return "module:migration-names" }

// Arguments takes none: it lists every module.
func (*names) Arguments() []laravel.Argument { return nil }
func (*names) Description() string {
	return "List every module's migration names as JSON, for php artisan module:migrate"
}

func (n *names) Run(ctx context.Context, c *console.Console) error {
	registered, err := n.registered(config.From(ctx))
	if err != nil {
		return err
	}
	list := make(map[string][]string, len(registered))
	for module, migrations := range registered {
		list[module] = []string{}
		for _, migration := range migrations {
			list[module] = append(list[module], migration.Name)
		}
	}
	encoded, err := json.Marshal(list)
	if err != nil {
		return err
	}
	c.Line(string(encoded))

	return nil
}
