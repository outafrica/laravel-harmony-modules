package modules

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"os"
	"os/exec"
	"os/signal"
	"slices"
	"strings"
	"sync"
	"syscall"
	"time"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/console"
	"go.laravel.com/db"
)

// mainApp is what the commands of a main app share: its modules folder, the
// modules in it, and the companions that run those in other languages.
type mainApp struct {
	env *config.Env
	// base is the app's own folder, with its go.mod.
	base       string
	folder     string
	store      string
	found      []found
	own        modules
	companions map[string]*companion
	// problem is why the companions can't be described, if they can't.
	problem error
}

// languages are those of the modules that run in a companion, sorted.
func (m *mainApp) languages() []string {
	var list []string
	for _, module := range m.found {
		if _, ok := m.companions[module.Language]; ok && !slices.Contains(list, module.Language) {
			list = append(list, module.Language)
		}
	}
	slices.Sort(list)

	return list
}

// companion returns the companion of a language, or why there is none.
func (m *mainApp) companion(language string) (*companion, error) {
	if m.problem != nil {
		return nil, m.problem
	}
	c, ok := m.companions[language]
	if !ok {
		return nil, fmt.Errorf("there's no companion for %s here; it runs modules in %s", language, strings.Join(m.languages(), " and "))
	}

	return c, c.check()
}

// module finds a module by name, in any case, among those in the folder and
// those compiled in.
func (m *mainApp) module(name string) (found, bool) {
	for _, module := range m.found {
		if strings.EqualFold(module.Name, name) {
			return module, true
		}
	}
	for _, own := range m.own {
		if strings.EqualFold(own.Name, name) {
			return found{Name: own.Name, Language: "go", Prefix: strings.ToLower(own.Name)}, true
		}
	}

	return found{}, false
}

// compiled says whether a module is compiled into this app.
func (m *mainApp) compiled(name string) bool {
	return slices.ContainsFunc(m.own, func(own Module) bool { return strings.EqualFold(own.Name, name) })
}

// serve runs the companions until one stops or the app is asked to stop.
type serve struct{ app *mainApp }

func (*serve) Name() string { return "module:serve" }
func (*serve) Description() string {
	return "Run the companions that answer web requests for modules in other languages"
}

func (*serve) Arguments() []laravel.Argument {
	return []laravel.Argument{{Name: "LANGUAGE", Description: "The companions to run, such as rust (default: those that have modules)", Many: true}}
}

func (s *serve) Run(ctx context.Context, c *console.Console) error {
	languages := c.Args
	if len(languages) == 0 {
		languages = s.app.languages()
	}
	if len(languages) == 0 {
		return errors.New("there are no modules in another language in " + s.app.folder)
	}
	ctx, stop := signal.NotifyContext(ctx, syscall.SIGINT, syscall.SIGTERM)
	defer stop()

	var processes []*exec.Cmd
	for _, language := range languages {
		companion, err := s.app.companion(language)
		if err != nil {
			return err
		}
		if err := companion.compile(context.WithoutCancel(ctx), s.app.env, os.Stdout, os.Stderr); err != nil {
			return fmt.Errorf("the %s companion could not be built: %w", language, err)
		}
		// Not CommandContext: this command stops them itself, and waits.
		process := companion.server(context.WithoutCancel(ctx), s.app.env)
		process.Stdout, process.Stderr = c.Stdout(), c.Stderr()
		processes = append(processes, process)
	}

	stopped := make(chan string, len(processes))
	var running sync.WaitGroup
	defer func() {
		// Ask every companion to stop before waiting for any, so that they
		// finish their requests at the same time.
		for _, process := range processes {
			if process.Process != nil {
				signalAll(process, syscall.SIGTERM)
			}
		}
		done := make(chan struct{})
		go func() { running.Wait(); close(done) }()
		select {
		case <-done:
		case <-time.After(35 * time.Second): // Rust and Go give a request 30 seconds.
			for _, process := range processes {
				if process.Process != nil {
					signalAll(process, syscall.SIGKILL)
				}
			}
			<-done
		}
		// The PHP companion's workers may outlive the server they belong to.
		for _, process := range processes {
			if process.Process != nil {
				killGroup(process)
			}
		}
	}()
	for i, process := range processes {
		c.Infof("Starting the %s companion on port %d.", languages[i], s.app.companions[languages[i]].port)
		if err := process.Start(); err != nil {
			return fmt.Errorf("the %s companion could not start: %w", languages[i], err)
		}
		running.Add(1)
		go func() {
			defer running.Done()
			err := process.Wait()
			stopped <- fmt.Sprintf("The %s companion stopped: %v.", languages[i], err)
		}()
	}

	select {
	case <-ctx.Done():
		return nil
	case why := <-stopped:
		c.Error(why)

		return console.Exit(1)
	}
}

// execute runs any command in a companion, such as queue:work.
type execute struct{ app *mainApp }

func (*execute) Name() string { return "module:exec" }
func (*execute) Description() string {
	return "Run a command in the companion of the modules in another language, such as: module:exec rust -- queue:work"
}

func (*execute) Arguments() []laravel.Argument {
	return []laravel.Argument{
		{Name: "LANGUAGE", Description: "The companion's language, such as rust", Required: true},
		{Name: "COMMAND", Description: "The command and its options", Required: true, Many: true},
	}
}

func (e *execute) Run(ctx context.Context, c *console.Console) error {
	return e.app.run(ctx, c, c.Args[0], c.Args[1:]...)
}

// run runs a command in the companion of a language, with this terminal.
func (m *mainApp) run(ctx context.Context, c *console.Console, language string, arguments ...string) error {
	companion, err := m.companion(language)
	if err != nil {
		return err
	}
	if err := companion.compile(ctx, m.env, os.Stdout, os.Stderr); err != nil {
		return fmt.Errorf("the %s companion could not be built: %w", language, err)
	}
	process := companion.process(ctx, m.env, arguments...)
	process.Stdin, process.Stdout, process.Stderr = os.Stdin, c.Stdout(), c.Stderr()
	if err := process.Run(); err != nil {
		if _, ok := errors.AsType[*exec.ExitError](err); ok {
			return console.Exit(exitCode(err))
		}

		return err
	}

	return nil
}

// toggle enables or disables modules.
type toggle struct {
	app    *mainApp
	enable bool
}

func (s *toggle) Name() string {
	if s.enable {
		return "module:enable"
	}

	return "module:disable"
}

func (s *toggle) Description() string {
	if s.enable {
		return "Enable modules, and continue their queues"
	}

	return "Disable modules: their addresses answer 404, and their queues are paused"
}

func (*toggle) Arguments() []laravel.Argument {
	return []laravel.Argument{{Name: "MODULE", Description: "The modules' names, such as Blog", Required: true, Many: true}}
}

func (s *toggle) Flags(*flag.FlagSet) {}

func (s *toggle) Run(ctx context.Context, c *console.Console) error {
	failed := false
	for _, name := range c.Args {
		module, ok := s.app.module(name)
		if !ok {
			c.Errorf("There's no module `%s` here.", name)
			failed = true

			continue
		}
		if err := setStatus(ctx, s.app.store, module.Name, s.enable); err != nil {
			return err
		}
		if s.enable {
			c.Successf("Module [%s] enabled.", module.Name)
		} else {
			c.Successf("Module [%s] disabled.", module.Name)
		}
		if !s.queue(ctx, c, module) {
			failed = true
		}
	}
	if failed {
		return console.Exit(1)
	}

	return nil
}

// queue pauses or continues the module's queue, named after it in lower
// case, so that workers leave its jobs waiting while it's disabled.
func (s *toggle) queue(ctx context.Context, c *console.Console, module found) bool {
	command := "queue:pause"
	if s.enable {
		command = "queue:continue"
	}
	queue := strings.ToLower(module.Name)
	var process *exec.Cmd
	switch {
	case module.Language == "go":
		self, err := os.Executable()
		if err != nil {
			c.Warnf("The queue `%s` could not be changed: %v.", queue, err)

			return false
		}
		process = exec.CommandContext(ctx, self, command, queue, "--no-interaction")
	case s.app.companions[module.Language] != nil:
		companion, err := s.app.companion(module.Language)
		if err == nil {
			err = companion.compile(ctx, s.app.env, os.Stdout, os.Stderr)
		}
		if err != nil {
			c.Warnf("The queue `%s` could not be changed: %v.", queue, err)

			return false
		}
		process = companion.process(ctx, s.app.env, command, queue, "--no-interaction")
	default:
		return true
	}
	output, err := process.CombinedOutput()
	if err != nil {
		c.Warnf("The queue `%s` could not be changed: %s", queue, strings.TrimSpace(string(output)))

		return false
	}
	if text := strings.TrimSpace(string(output)); text != "" {
		c.Line(text)
	}

	return true
}

// listing shows every module, its language, address and status.
type listing struct{ app *mainApp }

func (*listing) Name() string { return "module:list" }
func (*listing) Description() string {
	return "List the modules, their languages, addresses and statuses"
}
func (*listing) Arguments() []laravel.Argument { return nil }

func (l *listing) Run(ctx context.Context, c *console.Console) error {
	var conn *db.DB
	if strings.HasPrefix(l.app.store, "table:") {
		conn = db.From(ctx)
	}
	names := map[string]bool{}
	var rows [][]string
	add := func(module found) error {
		if names[strings.ToLower(module.Name)] {
			return nil
		}
		names[strings.ToLower(module.Name)] = true
		on, err := enabled(ctx, conn, l.app.store, module.Name, l.app.compiled(module.Name))
		if err != nil {
			return err
		}
		state := "Disabled"
		if on {
			state = "Enabled"
		}
		rows = append(rows, []string{module.Name, module.Language, "/" + module.Prefix, state})

		return nil
	}
	for _, module := range l.app.found {
		if err := add(module); err != nil {
			return err
		}
	}
	for _, own := range l.app.own {
		module, _ := l.app.module(own.Name)
		if err := add(module); err != nil {
			return err
		}
	}
	c.Table([]string{"Module", "Language", "Address", "Status"}, rows)

	return nil
}
