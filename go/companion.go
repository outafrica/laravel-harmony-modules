package modules

import (
	"context"
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"net/url"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"time"

	"go.laravel.com/config"
)

// companion is the app that runs a main app's modules in one other language,
// on a port of this machine. Its settings come from the main app's
// environment, under the same names as in PHP's config/modules.php.
type companion struct {
	language string
	folder   string
	build    []string
	command  []string
	port     int
	timeout  time.Duration
	// environment is what the companion gets on top of the main app's own.
	environment map[string]string
}

// companionFor returns the companion of a language, as the main app's
// environment and settings describe it.
func companionFor(language string, env *config.Env, cfg *config.Config, folder string) (*companion, error) {
	upper := strings.ToUpper(language)
	defaults := map[string]int{"rust": 8701, "go": 8702}
	port, ok := defaults[language]
	if !ok {
		return nil, fmt.Errorf("modules: a Go app can't run modules in %s yet", language)
	}
	port = env.Int("MODULES_"+upper+"_PORT", port)
	seconds := env.Int("MODULES_"+upper+"_TIMEOUT", 60)

	c := &companion{
		language: language,
		folder:   env.String("MODULES_"+upper+"_COMPANION_PATH", filepath.Join(folder, ".runtime", language)),
		port:     port,
		timeout:  time.Duration(seconds) * time.Second,
	}
	if program, ok := env.Lookup("MODULES_" + upper + "_COMPANION"); ok {
		c.command = []string{program}
	} else if language == "rust" {
		c.command = []string{"cargo", "run", "--quiet", "--"}
	} else {
		c.build = []string{"go", "build", "-mod=mod", "-o", "companion", "."}
		c.command = []string{"./companion"}
	}

	c.environment = map[string]string{
		"SERVER_HOST":              "127.0.0.1",
		"SERVER_PORT":              strconv.Itoa(port),
		"MODULES_COMPANION_SECRET": secret(env),
	}
	if store := statusStore(env, cfg); store != "" {
		c.environment["MODULES_STATUSES"] = store
	}
	if !sharedLogin(cfg) {
		// Each language can only read its own session, so they must not share a cookie.
		c.environment["SESSION_COOKIE"] = slug(cfg.App.Name) + "_" + language + "_session"
	}

	return c, nil
}

// secret is what the main app sends with every request, so that a companion
// answers nobody else. It follows from the app's key, as in PHP, but does not
// give it away.
func secret(env *config.Env) string {
	mac := hmac.New(sha256.New, []byte(env.String("APP_KEY")))
	mac.Write([]byte("laravel-harmony-modules companion"))

	return hex.EncodeToString(mac.Sum(nil))
}

// sharedLogin says whether the app uses laravel-harmony's shared login, which
// gives every language the same session cookie.
func sharedLogin(cfg *config.Config) bool {
	return cfg.Session.Driver == "harmony" || cfg.Session.Driver == "harmony-redis"
}

var notSlug = regexp.MustCompile(`[^a-z0-9]+`)

// slug is the app's name as Laravel's Str::slug(name, '_') makes it.
func slug(name string) string {
	return strings.Trim(notSlug.ReplaceAllString(strings.ToLower(name), "_"), "_")
}

// variables is the companion's environment: the main app's own, from the
// process and .env, as Go and Rust read the same names, with the companion's
// own settings on top.
func (c *companion) variables(env *config.Env) []string {
	// Settings that only .env holds must reach the companion too.
	_ = env.Export()
	own := map[string]bool{}
	for name := range c.environment {
		own[name] = true
	}
	var variables []string
	for _, pair := range os.Environ() {
		name, _, _ := strings.Cut(pair, "=")
		// PORT is Laravel Cloud's, for the main app.
		if own[name] || name == "PORT" {
			continue
		}
		// Laravel Go takes the path of an SQLite database as it is, and Laravel Rust decodes it.
		if path, ok := strings.CutPrefix(pair, "DATABASE_URL=sqlite://"); ok && c.language == "rust" {
			pair = "DATABASE_URL=sqlite://" + strings.ReplaceAll(url.PathEscape(path), "%2F", "/")
		}
		variables = append(variables, pair)
	}
	for name, value := range c.environment {
		variables = append(variables, name+"="+value)
	}
	slices.Sort(variables)

	return variables
}

// process returns the command that runs arguments in the companion.
func (c *companion) process(ctx context.Context, env *config.Env, arguments ...string) *exec.Cmd {
	return c.start(ctx, env, append(slices.Clone(c.command), arguments...))
}

// compile builds the companion, when it has a separate step for that.
func (c *companion) compile(ctx context.Context, env *config.Env, stdout, stderr *os.File) error {
	if len(c.build) == 0 {
		return nil
	}
	build := c.start(ctx, env, c.build)
	build.Stdout, build.Stderr = stdout, stderr

	return build.Run()
}

func (c *companion) start(ctx context.Context, env *config.Env, command []string) *exec.Cmd {
	program := command[0]
	// A path like ./companion is the companion folder's.
	if strings.Contains(program, "/") && !filepath.IsAbs(program) {
		program = filepath.Join(c.folder, program)
	}
	cmd := exec.CommandContext(ctx, program, command[1:]...)
	cmd.Dir = c.folder
	cmd.Env = c.variables(env)

	return cmd
}

// check says what is wrong with the companion's folder, if anything.
func (c *companion) check() error {
	if info, err := os.Stat(c.folder); err != nil || !info.IsDir() {
		return fmt.Errorf("modules: the %s companion is not in %s; make it with php artisan module:companion, or set MODULES_%s_COMPANION_PATH",
			c.language, c.folder, strings.ToUpper(c.language))
	}

	return nil
}

// exitCode is the exit code of a command that ran, or 1.
func exitCode(err error) int {
	if exit, ok := errors.AsType[*exec.ExitError](err); ok {
		return max(exit.ExitCode(), 1)
	}

	return 1
}
