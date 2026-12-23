package modules

import (
	"net"
	"net/http"
	"os"
	"path/filepath"
	"slices"
	"strconv"
	"testing"
)

// phpCompanion adds Shop, a PHP module, to the modules of companions, with a
// PHP companion folder and a php program that says what it was asked.
func phpCompanion(t *testing.T) string {
	t.Helper()
	folder := companions(t)
	for _, dir := range []string{"Shop", filepath.Join(".runtime", "php", "public")} {
		if err := os.MkdirAll(filepath.Join(folder, dir), 0o755); err != nil {
			t.Fatal(err)
		}
	}
	if err := os.WriteFile(filepath.Join(folder, "Shop", "module.json"), []byte(`{"name": "Shop", "language": "php", "routes": {"prefix": "shop"}}`), 0o644); err != nil {
		t.Fatal(err)
	}
	program := filepath.Join(t.TempDir(), "php")
	script := `#!/bin/sh
if [ "$1" = -S ]; then echo "server: $* in $(basename "$(dirname "$PWD")")/$(basename "$PWD") workers=$PHP_CLI_SERVER_WORKERS"; exit 0; fi
case "$2" in
    queue:pause|queue:continue) echo "php $*"; exit 0 ;;
    env) echo "db=$DB_CONNECTION file=$DB_DATABASE url=$DB_URL go=$DATABASE_URL log=$LOG_CHANNEL modules=$MODULES_PATH secret=${#MODULES_COMPANION_SECRET} other=$ONLY_FOR_GO extra=$PASSPORT_PUBLIC_KEY key=${#APP_KEY} folder=$(basename "$PWD")"; exit 0 ;;
esac
echo "php got: $*"
exit 3
`
	if err := os.WriteFile(program, []byte(script), 0o755); err != nil {
		t.Fatal(err)
	}
	t.Setenv("MODULES_PHP_COMPANION", program)

	return folder
}

func TestAPHPModuleIsForwardedToThePHPCompanion(t *testing.T) {
	phpCompanion(t)
	statuses(t, `{"Shop": true}`)
	var secret string
	listener, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	server := &http.Server{Handler: http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		secret = r.Header.Get("X-Module-Secret")
		_, _ = w.Write([]byte("php saw " + r.URL.RequestURI()))
	})}
	go func() { _ = server.Serve(listener) }()
	t.Cleanup(func() { _ = server.Close() })
	t.Setenv("MODULES_PHP_PORT", strconv.Itoa(listener.Addr().(*net.TCPAddr).Port))

	mainClient(t).Get("/shop/cart?item=1").AssertOK().AssertSee("php saw /shop/cart?item=1")
	if len(secret) != 64 {
		t.Errorf("the PHP companion got the secret %q", secret)
	}
}

func TestAPHPModulesCommandsRunWithArtisanInThePHPCompanion(t *testing.T) {
	phpCompanion(t)
	c := mainClient(t)

	c.Command("module:migrate Shop --force").AssertExitCode(3).
		AssertOutputContains("php got: artisan module:migrate Shop --force")
	c.Command("module:migrate-rollback Shop --force").AssertExitCode(3).
		AssertOutputContains("php got: artisan module:migrate-rollback Shop --force")
	c.Command("module:exec php -- queue:work --queue=shop").AssertExitCode(3).
		AssertOutputContains("php got: artisan queue:work --queue=shop")
}

func TestDisablingAPHPModulePausesItsQueueInThePHPCompanion(t *testing.T) {
	phpCompanion(t)
	c := mainClient(t)

	c.Command("module:disable Shop").AssertSuccessful().AssertOutputContains("php artisan queue:pause shop --no-interaction")
	c.Command("module:enable Shop").AssertSuccessful().AssertOutputContains("php artisan queue:continue shop --no-interaction")
	c.Command("module:list").AssertSuccessful().AssertOutputContains("Shop").AssertOutputContains("php")
}

func TestThePHPCompanionGetsOnlyTheSettingsLaravelPHPTakes(t *testing.T) {
	folder := phpCompanion(t)
	t.Setenv("ONLY_FOR_GO", "yes")
	t.Setenv("PASSPORT_PUBLIC_KEY", "key")
	t.Setenv("MODULES_PHP_ENV", "PASSPORT_PUBLIC_KEY")
	t.Setenv("DATABASE_URL", "sqlite:///tmp/my%20app/database.sqlite")
	t.Setenv("APP_KEY", "base64:a2tra2tra2tra2tra2tra2tra2tra2tra2tra2tra2s=")

	mainClient(t).Command("module:exec php env").AssertSuccessful().
		AssertOutputContains("db=sqlite file=/tmp/my app/database.sqlite url= go= log=stderr modules=" + folder + " secret=64 other= extra=key key=51 folder=php")
}

func TestThePHPCompanionServesFromItsPublicFolder(t *testing.T) {
	phpCompanion(t)

	mainClient(t).Command("module:serve php").AssertExitCode(1).
		AssertErrorOutputContains("Starting the php companion on port 8703.").
		AssertOutputContains("server: -S 127.0.0.1:8703 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php in php/public workers=4")
}

func TestAPHPModuleWithoutThePHPCompanionSaysHowToMakeIt(t *testing.T) {
	folder := phpCompanion(t)
	if err := os.RemoveAll(filepath.Join(folder, ".runtime", "php")); err != nil {
		t.Fatal(err)
	}

	mainClient(t).Command("module:migrate Shop").AssertFailed().
		AssertErrorOutputContains(`make it as the guide "Run PHP modules in a Go or Rust app" shows, or set MODULES_PHP_COMPANION_PATH`)
}

func TestTheDatabaseIsWrittenAsLaravelPHPReadsIt(t *testing.T) {
	for address, want := range map[string][]string{
		"sqlite:///tmp/a.sqlite?mode=rwc":       {"DB_CONNECTION=sqlite", "DB_DATABASE=/tmp/a.sqlite"},
		"mysql://u:p@db:3306/app":               {"DB_CONNECTION=mysql", "DB_URL=mysql://u:p@db:3306/app"},
		"postgres://u:p@db/app?sslmode=disable": {"DB_CONNECTION=pgsql", "DB_URL=postgres://u:p@db/app?sslmode=disable"},
		"not a url":                             nil,
	} {
		if got := phpDatabase(address); !slices.Equal(got, want) {
			t.Errorf("%s: want %v, got %v", address, want, got)
		}
	}
}
