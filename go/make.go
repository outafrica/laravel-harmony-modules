package modules

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"slices"
	"strings"

	laravel "go.laravel.com"
	"go.laravel.com/console"
)

// Version is this release of the package. A module made in a Go main app
// requires it, and asks for the Rust crate of the same release.
const Version = "0.5.0"

// run is how the comments in the files say to run a command, in a Go main app.
const run = "go run ."

// makeModule is module:make in a Go main app. A module in Go is compiled into
// the app: it is listed in the app's go.mod and modules.go. A module in Rust
// runs in the Rust companion, which this writes as PHP's module:make does. A
// module in PHP is made by PHP's own module:make, in the PHP companion.
//
// The files of a module and of the Rust companion are PHP's, byte for byte,
// from copies of PHP's stubs: only the migration's timestamp and $RUN$, the
// command the comments name, differ.
type makeModule struct {
	app                    *mainApp
	lang                   string
	plain, force, disabled bool
}

func (*makeModule) Name() string { return "module:make" }
func (*makeModule) Description() string {
	return "Make modules: in Go, compiled into this app; in Rust, run by the Rust companion; or in PHP, run by the PHP companion"
}

func (*makeModule) Arguments() []laravel.Argument {
	return []laravel.Argument{{Name: "NAME", Description: "The modules' names, such as Blog", Required: true, Many: true}}
}

func (m *makeModule) Flags(flags *flag.FlagSet) {
	flags.StringVar(&m.lang, "lang", "go", "The `language` to write them in: go, rust or php")
	flags.BoolVar(&m.plain, "plain", false, "Without routes, migrations, seeders or assets")
	flags.BoolVar(&m.force, "force", false, "Delete a module that has the name first, and make it again")
	flags.BoolVar(&m.disabled, "disabled", false, "Make them disabled")
}

func (m *makeModule) Run(ctx context.Context, c *console.Console) error {
	language := strings.ToLower(m.lang)
	if language == "php" {
		return m.inPHP(ctx, c)
	}
	if language != "go" && language != "rust" {
		c.Errorf("The language [%s] is not supported. Use go, rust or php.", language)

		return console.Exit(1)
	}
	g := newGenerator(m.app)
	failed, made := false, false
	for _, name := range c.Args {
		module, err := g.make(name, language, m.plain, m.force)
		if err != nil {
			c.Error(err.Error())
			failed = true

			continue
		}
		if err := setStatus(ctx, m.app.store, module, !m.disabled); err != nil {
			return err
		}
		c.Successf("Module [%s] created successfully.", module)
		made = true
	}
	if made {
		if language == "go" {
			if main, err := os.ReadFile(filepath.Join(m.app.base, "main.go")); err != nil || !strings.Contains(string(main), "allModules()") {
				c.Info("Pass allModules()... to modules.New in main.go, once: modules.go lists the app's modules in Go.")
			}
			c.Info("Rebuild the app to load the module.")
		} else {
			c.Info("module:serve builds the Rust companion with the module when it starts.")
		}
	}
	if failed {
		return console.Exit(1)
	}

	return nil
}

// inPHP runs PHP's own module:make in the PHP companion, with the environment
// module:serve gives it.
func (m *makeModule) inPHP(ctx context.Context, c *console.Console) error {
	companion, err := m.app.companion("php")
	if err != nil {
		return err
	}
	arguments := append([]string{"module:make"}, c.Args...)
	arguments = append(arguments, "--lang=php")
	for _, option := range []struct {
		set  bool
		name string
	}{{m.plain, "--plain"}, {m.force, "--force"}, {m.disabled, "--disabled"}} {
		if option.set {
			arguments = append(arguments, option.name)
		}
	}
	arguments = append(arguments, "--no-interaction")
	process := companion.process(ctx, m.app.env, arguments...)
	process.Stdin, process.Stdout, process.Stderr = os.Stdin, c.Stdout(), c.Stderr()
	err = process.Run()
	var exit *exec.ExitError
	switch {
	case err == nil:
		return nil
	case errors.As(err, &exit):
		return console.Exit(exit.ExitCode())
	case errors.Is(err, exec.ErrNotFound):
		c.Error("PHP is not installed: a module in PHP is made by php artisan module:make in the PHP companion. Install PHP, or set MODULES_PHP_COMPANION to its program.")

		return console.Exit(1)
	default:
		return err
	}
}

// generator writes the files, with the versions and packages this project
// uses.
type generator struct {
	app      *mainApp
	versions versions
	// login are the lines that add laravel-harmony to a module or companion,
	// in Rust and in Go, when the app uses it.
	login map[string]string
}

var validName = regexp.MustCompile(`^[A-Za-z_][A-Za-z0-9_]*$`)

// newGenerator takes the versions from the app's own go.mod, for Go, and
// those this release of the package is tested with for Rust, as PHP's
// modules.versions defaults.
func newGenerator(app *mainApp) *generator {
	content, _ := os.ReadFile(filepath.Join(app.base, "go.mod"))
	root := string(content)
	defaults := data().versions
	or := func(value, fallback string) string {
		if value == "" {
			return fallback
		}

		return value
	}
	v := versions{
		"go":                         or(readVersion("go", root), defaults["go"]),
		"laravel-go":                 or(readVersion("laravel-go", root), defaults["laravel-go"]),
		"rust":                       defaults["rust"],
		"laravel-rust":               defaults["laravel-rust"],
		"laravel-harmony-modules":    cargoRangeOf(Version),
		"laravel-harmony-modules-go": "v" + Version,
	}
	login := map[string]string{}
	if harmony := readVersion("laravel-harmony-go", root); harmony != "" {
		v["laravel-harmony-go"] = harmony
		v["laravel-harmony"] = cargoRangeOf(strings.TrimPrefix(harmony, "v"))
		login["rust"] = `laravel-harmony = { version = "` + v["laravel-harmony"] + `", features = ["redis"] }` + "\n"
		login["go"] = "\nrequire github.com/outafrica/laravel-harmony/go " + harmony + "\n"
	}

	return &generator{app: app, versions: v, login: login}
}

func (g *generator) replacements() []replace {
	return []replace{
		{"rust_version", g.versions["rust"]},
		{"laravel_rust", g.versions["laravel-rust"]},
		{"go_version", g.versions["go"]},
		{"laravel_go", g.versions["laravel-go"]},
		{"modules_rust", g.versions["laravel-harmony-modules"]},
		{"modules_go", g.versions["laravel-harmony-modules-go"]},
	}
}

// make checks everything first, then writes the module and adds it where it
// runs. It returns the module's name.
func (g *generator) make(given, language string, plain, force bool) (string, error) {
	name := studly(given)
	if !validName.MatchString(name) {
		return "", fmt.Errorf(`The module name [%s] is not valid. Use letters, digits, "-", "_" or spaces, starting with a letter.`, given)
	}
	if strings.EqualFold(name, "api") {
		return "", fmt.Errorf("A module in %s can't be called [%s], because the app passes on all requests below its name, and /api is the address of every API.", language, given)
	}
	path := filepath.Join(g.app.folder, name)
	if _, err := os.Stat(filepath.Join(path, "module.json")); err == nil && !force {
		return "", fmt.Errorf("Module [%s] already exists!", name)
	}
	others := g.modules(language, name)
	if err := g.check(language, others); err != nil {
		return "", err
	}

	if force {
		if err := os.RemoveAll(path); err != nil {
			return "", err
		}
	}
	if err := g.module(name, language, path, plain); err != nil {
		return "", err
	}
	others[name] = path
	if language == "go" {
		return name, g.root(others)
	}

	return name, g.companion(others)
}

// modules are the other modules in a language, by name.
func (g *generator) modules(language, except string) map[string]string {
	list, _ := discover(g.app.folder)
	modules := map[string]string{}
	for _, module := range list {
		if module.Language == language && !strings.EqualFold(module.Name, except) {
			modules[module.Name] = filepath.Join(g.app.folder, module.Name)
		}
	}

	return modules
}

func (g *generator) companionFolder() (string, error) {
	if g.app.problem != nil {
		return "", g.app.problem
	}
	c, ok := g.app.companions["rust"]
	if !ok {
		return "", errors.New("this app has no Rust companion")
	}

	return c.folder, nil
}

// check stops when the module can't be added: the companion's Cargo.toml has
// no list of modules, or a module or the companion asks for another version
// than this project's.
func (g *generator) check(language string, others map[string]string) error {
	file, source := "go.mod", func(key string) string {
		if isPackage(key) {
			return "this app's " + strings.TrimSuffix(key, "-go")
		}

		return "the app's go.mod"
	}
	type manifest struct{ owner, path string }
	var manifests []manifest
	if language == "rust" {
		file, source = "Cargo.toml", func(string) string { return "this release of laravel-harmony-modules" }
		folder, err := g.companionFolder()
		if err != nil {
			return err
		}
		cargo := filepath.Join(folder, file)
		if content, err := os.ReadFile(cargo); err == nil {
			if _, _, ok := cargoList(string(content)); !ok {
				return fmt.Errorf("%s has no list of modules. Add these two lines under [dependencies], and module:make keeps the lines between them:\n%s\n%s", cargo, listStart, listEnd)
			}
		}
		manifests = append(manifests, manifest{"The companion", cargo})
	}
	names := make([]string, 0, len(others))
	for name := range others {
		names = append(names, name)
	}
	slices.Sort(names)
	for _, name := range names {
		manifests = append(manifests, manifest{"Module [" + name + "]", filepath.Join(others[name], file)})
	}
	var lines []string
	for _, m := range manifests {
		if content, err := os.ReadFile(m.path); err == nil {
			for _, difference := range g.versions.differences(language, string(content), source) {
				lines = append(lines, m.owner+" "+difference)
			}
		}
	}
	if len(lines) > 0 {
		return errors.New(strings.Join(lines, "\n"))
	}

	return nil
}

// module writes the files of a new module, as PHP's
// CompanionGenerator::module() writes them.
func (g *generator) module(name, language, path string, plain bool) error {
	table := snake(singular(name)) + "_items"
	migration := timestamp() + "_create_" + table + "_table"
	replaces := append([]replace{
		{"name", name},
		{"lower", strings.ToLower(name)},
		{"run", run},
		{"language", language},
		{"table", table},
		{"migration", migration},
		{"go_package", goPackage(name)},
		{"login", g.login[language]},
		{"lower_name", strings.ToLower(name)},
		{"studly_name", name},
	}, g.replacements()...)

	type file struct{ path, stub string }
	files := []file{{"module.json", "language-json"}}
	if !plain {
		files = append(files, file{"vite.config.js", "vite"}, file{"resources/assets/js/app.js", "assets/js/app"}, file{"resources/assets/sass/app.scss", "assets/sass/app"})
	}
	if language == "rust" {
		lib := "rust/lib"
		if plain {
			lib = "rust/lib-plain"
		}
		files = append(files, file{"Cargo.toml", "rust/cargo"}, file{"build.rs", "rust/build"}, file{"src/lib.rs", lib})
		if !plain {
			files = append(files, file{"database/migrations/" + migration + ".rs", "rust/migration"}, file{"database/seeders/mod.rs", "rust/seeders"})
		}
	} else {
		module := "go/module"
		if plain {
			module = "go/module-plain"
		}
		files = append(files, file{"go.mod", "go/mod"}, file{"module.go", module})
		if !plain {
			files = append(files, file{"database/seeders/seeders.go", "go/seeders"})
		}
	}
	for _, f := range files {
		if err := write(filepath.Join(path, f.path), render(stub(f.stub), replaces...)); err != nil {
			return err
		}
	}

	if language == "go" && !plain {
		// A Go module's first migration, and the list of its migrations, as module:make-migration writes them.
		function := camel("create_" + table + "_table")
		folder := filepath.Join(path, "database", "migrations")
		err := write(filepath.Join(folder, migration+".go"), render(stub("go/migration-create"),
			replace{"name", name}, replace{"run", run}, replace{"table", table}, replace{"function", function}))
		if err != nil {
			return err
		}
		entry := fmt.Sprintf("\t{Name: %q, Run: %s, Down: %sDown},\n", migration, function, function)

		return write(filepath.Join(folder, "migrations.go"), render(stub("go/migrations"), replace{"name", name}, replace{"run", run}, replace{"entry", entry}))
	}
	if language == "rust" && plain {
		return write(filepath.Join(path, "database", "migrations", ".gitkeep"), "")
	}

	return nil
}

// companion writes the Rust companion with these modules, as PHP's
// CompanionGenerator::companion() writes it, making it when it isn't there.
func (g *generator) companion(modules map[string]string) error {
	folder, err := g.companionFolder()
	if err != nil {
		return err
	}
	replaces := g.replacements()
	if err := linkPublic(folder, filepath.Join(g.app.base, "public")); err != nil {
		return err
	}
	for file, name := range map[string]string{".gitignore": "companion/rust/gitignore", "src/main.rs": "companion/rust/main"} {
		if _, err := os.Stat(filepath.Join(folder, file)); errors.Is(err, os.ErrNotExist) {
			if err := write(filepath.Join(folder, file), render(stub(name), replaces...)); err != nil {
				return err
			}
		}
	}
	content := render(stub("companion/rust/cargo"), replaces...)
	if existing, err := os.ReadFile(filepath.Join(folder, "Cargo.toml")); err == nil {
		content = string(existing)
	}
	content = g.versions.packages("rust", content)
	start, end, ok := cargoList(content)
	if !ok {
		return fmt.Errorf("%s has no list of modules", filepath.Join(folder, "Cargo.toml"))
	}
	names := sortedNames(modules)
	var lines, listed strings.Builder
	for _, name := range names {
		fmt.Fprintf(&lines, "module-%s = { path = %q }\n", strings.ToLower(name), relative(folder, modules[name]))
		fmt.Fprintf(&listed, "\n        .with(%q, module_%s::%sServiceProvider)", name, strings.ToLower(name), name)
	}
	if err := write(filepath.Join(folder, "Cargo.toml"), content[:start]+g.login["rust"]+lines.String()+content[end:]); err != nil {
		return err
	}
	list := "companion/rust/modules"
	if g.login["rust"] != "" {
		list = "companion/rust/modules-login"
	}

	return write(filepath.Join(folder, "src", "modules.rs"), render(stub(list), replace{"modules", listed.String()}))
}

// rootModules is the app's modules.go. main.go passes allModules() to
// modules.New.
const rootModules = `// Code generated by module:make. DO NOT EDIT.

package main

import (
	modules "github.com/outafrica/laravel-harmony-modules/go"$IMPORTS$
)

// allModules are the app's modules in Go. main.go passes them to modules.New.
func allModules() []modules.Module {
	return []modules.Module{$MODULES$}
}
`

// root lists the app's modules in Go: in its go.mod, which Go keeps by path,
// and in modules.go.
func (g *generator) root(modules map[string]string) error {
	content, err := os.ReadFile(filepath.Join(g.app.base, "go.mod"))
	if err != nil {
		return fmt.Errorf("there's no go.mod in %s: a module in Go is listed in the app's go.mod", g.app.base)
	}
	var lines, imports, listed strings.Builder
	for _, name := range sortedNames(modules) {
		pkg := goPackage(name)
		fmt.Fprintf(&lines, "\nrequire modules/%s v0.0.0\n\nreplace modules/%s => %s\n", pkg, pkg, goFolder(relative(g.app.base, modules[name])))
		fmt.Fprintf(&imports, "\n\t\"modules/%s\"", pkg)
		fmt.Fprintf(&listed, "\n\t\tmodules.Module{Name: %q, Package: %s.New()},", name, pkg)
	}
	if listed.Len() > 0 {
		listed.WriteString("\n\t")
	}
	if err := write(filepath.Join(g.app.base, "go.mod"), rootGoMod(string(content), lines.String())); err != nil {
		return err
	}

	return write(filepath.Join(g.app.base, "modules.go"), render(rootModules, replace{"imports", imports.String()}, replace{"modules", listed.String()}))
}

// goFolder is a path as a go.mod replacement reads it: Go takes it for a folder
// only when it starts with ./, ../ or /.
func goFolder(path string) string {
	if strings.HasPrefix(path, "/") || strings.HasPrefix(path, "./") || strings.HasPrefix(path, "../") || filepath.IsAbs(path) {
		return path
	}

	return "./" + path
}

func sortedNames(modules map[string]string) []string {
	names := make([]string, 0, len(modules))
	for name := range modules {
		names = append(names, name)
	}
	slices.Sort(names)

	return names
}

// write writes a file unless it already holds this.
func write(path, content string) error {
	if existing, err := os.ReadFile(path); err == nil && string(existing) == content {
		return nil
	}
	if err := os.MkdirAll(filepath.Dir(path), 0o755); err != nil {
		return err
	}

	return os.WriteFile(path, []byte(content), 0o644)
}

// linkPublic links the companion's public folder to the app's, as PHP's
// CompanionGenerator::linkPublic() does, so that Laravel Rust's Vite helper
// reads the app's build manifest. A link, or a folder with files, that is
// there already stays.
func linkPublic(folder, public string) error {
	link := filepath.Join(folder, "public")
	if info, err := os.Lstat(link); err == nil {
		if info.Mode()&os.ModeSymlink != 0 {
			return nil
		}
		if info.IsDir() {
			entries, err := os.ReadDir(link)
			if err != nil || len(entries) > 0 {
				return err
			}
			if err := os.Remove(link); err != nil {
				return err
			}
		}
	}
	if err := os.MkdirAll(folder, 0o755); err != nil {
		return err
	}

	return os.Symlink(relative(folder, public), link)
}

// relative is the path from one folder to another, so that the app can move
// as a whole, as PHP's CompanionGenerator::relative() gives it.
func relative(from, to string) string {
	fromAbs, err1 := filepath.Abs(from)
	toAbs, err2 := filepath.Abs(to)
	if err1 != nil || err2 != nil {
		return filepath.ToSlash(to)
	}
	path, err := filepath.Rel(fromAbs, toAbs)
	if err != nil {
		return filepath.ToSlash(to)
	}

	return filepath.ToSlash(path)
}
