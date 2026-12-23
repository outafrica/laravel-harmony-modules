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
	// serve answers web requests, when that isn't command with "serve", in
	// the companion folder's serveIn.
	serve   []string
	serveIn string
	port    int
	timeout time.Duration
	// environment is what the companion gets on top of the main app's own.
	environment map[string]string
	// extra names the main app's settings that the PHP companion gets on top
	// of phpPasses.
	extra []string
}

// companionFor returns the companion of a language, as the main app's
// environment and settings describe it.
func companionFor(language string, env *config.Env, cfg *config.Config, folder string) (*companion, error) {
	upper := strings.ToUpper(language)
	defaults := map[string]int{"rust": 8701, "go": 8702, "php": 8703}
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
	if language == "php" {
		// A Laravel app with no build step. MODULES_PHP_COMPANION is the PHP
		// program, and PHP's own server answers, from the public folder.
		program := env.String("MODULES_PHP_COMPANION", "php")
		c.command = []string{program, "artisan"}
		c.serve = []string{program, "-S", "127.0.0.1:" + strconv.Itoa(port), "../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php"}
		c.serveIn = "public"
	} else if program, ok := env.Lookup("MODULES_" + upper + "_COMPANION"); ok {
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
	if language == "php" {
		c.environment["MODULES_PATH"] = folder
		c.environment["LOG_CHANNEL"] = "stderr"
		c.environment["PHP_CLI_SERVER_WORKERS"] = env.String("PHP_CLI_SERVER_WORKERS", "4")
		c.extra = strings.Split(env.String("MODULES_PHP_ENV", ""), ",")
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
		name, value, _ := strings.Cut(pair, "=")
		// PORT is Laravel Cloud's, for the main app.
		if own[name] || name == "PORT" {
			continue
		}
		if c.language == "php" {
			if name == "DATABASE_URL" {
				variables = append(variables, phpDatabase(value)...)
			}
			if !c.passes(name) {
				continue
			}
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

// phpPasses are the settings of the main app that Laravel PHP takes as they
// are. It refuses some of Go's and Rust's, so it gets these and no others.
var phpPasses = regexp.MustCompile(`^(APP_|MODULES_|SESSION_|HARMONY_).+|^(LOG_LEVEL|REDIS_URL|CACHE_STORE|CACHE_PREFIX|PATH|HOME|TMPDIR|LANG)$`)

// passes says whether the PHP companion gets a setting of the main app: one
// of phpPasses, or one named in MODULES_PHP_ENV.
func (c *companion) passes(name string) bool {
	return phpPasses.MatchString(name) || slices.ContainsFunc(c.extra, func(extra string) bool { return strings.TrimSpace(extra) == name })
}

// phpDatabase is the main app's DATABASE_URL as Laravel PHP reads it: a
// connection, and for SQLite the file, which Laravel PHP doesn't take from a
// URL the way Go and Rust write it.
func phpDatabase(address string) []string {
	scheme, rest, ok := strings.Cut(address, "://")
	if !ok {
		return nil
	}
	switch scheme {
	case "sqlite", "sqlite3":
		path, _, _ := strings.Cut(rest, "?")
		// Laravel Rust's URLs encode the path.
		if decoded, err := url.PathUnescape(path); err == nil {
			path = decoded
		}
		if absolute, err := filepath.Abs(path); err == nil && path != ":memory:" {
			path = absolute
		}

		return []string{"DB_CONNECTION=sqlite", "DB_DATABASE=" + path}
	case "postgres", "postgresql", "pgsql":
		return []string{"DB_CONNECTION=pgsql", "DB_URL=" + address}
	case "mysql", "mariadb":
		return []string{"DB_CONNECTION=" + scheme, "DB_URL=" + address}
	}

	return []string{"DB_URL=" + address}
}

// server returns the command that answers web requests.
func (c *companion) server(ctx context.Context, env *config.Env) *exec.Cmd {
	if c.serve == nil {
		return c.process(ctx, env, "serve")
	}
	cmd := c.start(ctx, env, c.serve)
	cmd.Dir = filepath.Join(c.folder, c.serveIn)
	// PHP's server passes no signal on to its workers, so they share a
	// process group, which module:serve stops as one.
	ownGroup(cmd)

	return cmd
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
		return fmt.Errorf("modules: the %s companion is not in %s; %s, or set MODULES_%s_COMPANION_PATH",
			c.language, c.folder, howToMake(c.language), strings.ToUpper(c.language))
	}

	return nil
}

// howToMake says how a companion is made.
func howToMake(language string) string {
	if language == "php" {
		return `make it as the guide "Run PHP modules in a Go or Rust app" shows`
	}

	return "make it with php artisan module:companion"
}

// exitCode is the exit code of a command that ran, or 1.
func exitCode(err error) int {
	if exit, ok := errors.AsType[*exec.ExitError](err); ok {
		return max(exit.ExitCode(), 1)
	}

	return 1
}
