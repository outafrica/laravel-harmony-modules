package modules

import (
	"encoding/json"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"testing"

	laravel "go.laravel.com"
	"go.laravel.com/db"
	"go.laravel.com/db/sqlite"
	"go.laravel.com/laraveltest"
)

func TestTheVersionIsTheRustCrates(t *testing.T) {
	cargo, err := os.ReadFile("../rust/Cargo.toml")
	if err != nil {
		t.Fatal(err)
	}
	version := regexp.MustCompile(`(?m)^version = "([^"]+)"`).FindSubmatch(cargo)
	if version == nil || string(version[1]) != Version {
		t.Fatalf("Version is %s, but rust/Cargo.toml has %s: change both at a release", Version, version)
	}
}

func TestRenderFillsEachTokenOnceAndTheFirstValueWins(t *testing.T) {
	got := render("$NAME$ $LOWER_NAME$ $LOWER$ $UNKNOWN$ $", replace{"name", "Blog"}, replace{"lower_name", "blog"}, replace{"name", "Other"}, replace{"lower", "$NAME$"})
	if got != "Blog blog $NAME$ $UNKNOWN$ $" {
		t.Fatal(got)
	}
}

func TestSingularIsLaravels(t *testing.T) {
	// What Laravel's Str::singular() gives for each.
	for _, pair := range strings.Fields("Payments=Payment Blog=Blog Comments=Comment Refunds=Refund Categories=Category Statuses=Status People=Person Children=Child Media=Medium News=News Addresses=Address Boxes=Box Wolves=Wolf Series=Series Criteria=Criterion Regatta=Regatta Data=Data Type=Type BlogPosts=BlogPost PAYMENTS=PAYMENT payments=payment Sheep=Sheep Quizzes=Quiz Matrices=Matrix Analyses=Analysis Mice=Mouse Heroes=Hero Knives=Knife Movies=Movie Buses=Bus Octopi=Octopi Taxa=Taxon Bureaus=Bureau Shoes=Shoe Aliases=Alias") {
		plural, want, _ := strings.Cut(pair, "=")
		if got := singular(plural); got != want {
			t.Errorf("singular(%s) = %s, want %s", plural, got, want)
		}
	}
}

func TestNamesAreLaravels(t *testing.T) {
	for got, want := range map[string]string{
		studly("blog-posts"):             "BlogPosts",
		studly("blog_posts and more"):    "BlogPostsAndMore",
		snake("BlogPost"):                "blog_post",
		snake("blog"):                    "blog",
		snake("HTTPClient"):              "h_t_t_p_client",
		camel("create_blog_items_table"): "createBlogItemsTable",
		goPackage("Type"):                "typemodule",
		goPackage("Blog"):                "blog",
		relative("/app/Modules/.runtime/rust", "/app/public"): "../../../public",
		relative("/app", "/app/Modules/Payments"):             "Modules/Payments",
		goFolder("Modules/Blog"):                              "./Modules/Blog",
		goFolder("../shared/Blog"):                            "../shared/Blog",
		goFolder("/srv/Blog"):                                 "/srv/Blog",
	} {
		if got != want {
			t.Errorf("got %s, want %s", got, want)
		}
	}
	if !regexp.MustCompile(`^\d{4}_\d\d_\d\d_\d{6}$`).MatchString(timestamp()) {
		t.Error(timestamp())
	}
}

func testVersions() versions {
	return versions{
		"rust": "1.99", "laravel-rust": "0.7", "go": "1.27", "laravel-go": "v0.7.0",
		"laravel-harmony-modules": "0.9", "laravel-harmony-modules-go": "v0.9.0",
		"laravel-harmony": "0.3", "laravel-harmony-go": "v0.3.0",
	}
}

func source(key string) string { return "modules.versions." + key }

const (
	testCargo = "[package]\nname = \"module-blog\"\nrust-version = \"1.99\"\n\n[dependencies]\nlaravel-harmony-modules = \"0.9\"\nlaravel-rust = { version = \"0.7\", default-features = false, features = [\"database\"] }\nserde = \"1\"\n"
	testGoMod = "module modules/blog\n\ngo 1.27\n\nrequire (\n\tgithub.com/outafrica/laravel-harmony-modules/go v0.9.0\n\tgo.laravel.com v0.7.0\n)\n"
)

func TestDifferencesAreWordedAsPHPsAre(t *testing.T) {
	v := testVersions()
	if d := v.differences("rust", testCargo, source); len(d) > 0 {
		t.Error(d)
	}
	if d := v.differences("go", testGoMod, source); len(d) > 0 {
		t.Error(d)
	}
	for _, same := range []string{`"0.7"`, `"^0.7"`, `"0.7.2"`} {
		if d := v.differences("rust", "laravel-rust = "+same+"\n", source); len(d) > 0 {
			t.Error(same, d)
		}
	}
	for _, c := range []struct{ language, manifest, want string }{
		{"rust", strings.Replace(testCargo, `version = "0.7"`, `version = "0.8"`, 1), "asks for laravel-rust 0.8, but this project uses 0.7 (modules.versions.laravel-rust)."},
		{"rust", strings.Replace(testCargo, "1.99", "1.100", 1), "asks for rust-version 1.100, but this project uses 1.99 (modules.versions.rust)."},
		{"go", strings.Replace(testGoMod, "v0.7.0", "v0.8.0", 1), "asks for go.laravel.com v0.8.0, but this project uses v0.7.0 (modules.versions.laravel-go)."},
		{"go", strings.Replace(testGoMod, "go 1.27", "go 1.28", 1), "asks for go 1.28, but this project uses 1.27 (modules.versions.go)."},
		{"rust", strings.Replace(testCargo, `"0.9"`, `{ path = "../../vendor/outafrica/laravel-harmony-modules/rust" }`, 1), "takes laravel-harmony-modules from a folder, but this project uses version 0.9 from crates.io."},
	} {
		d := v.differences(c.language, c.manifest, source)
		if len(d) != 1 || d[0] != c.want {
			t.Errorf("%q: got %q, want %q", c.manifest, d, c.want)
		}
	}
	if d := v.differences("go", strings.Replace(testGoMod, "v0.9.0", "v0.8.0", 1), source); len(d) > 0 {
		t.Error("the Go packages aren't checked:", d)
	}
}

func TestPackagesMoveFromVendorToTheirReleases(t *testing.T) {
	v := testVersions()
	cargo := "[dependencies]\nlaravel-harmony-modules = { path = \"../../vendor/outafrica/laravel-harmony-modules/rust\" }\nlaravel-harmony = { path = \"../../vendor/outafrica/laravel-harmony/rust\", features = [\"redis\"] }\n"
	if got := v.packages("rust", cargo); got != "[dependencies]\nlaravel-harmony-modules = \"0.9\"\nlaravel-harmony = { version = \"0.3\", features = [\"redis\"] }\n" {
		t.Error(got)
	}
	goMod := "module companion\n\nrequire github.com/outafrica/laravel-harmony-modules/go v0.0.0\n\nreplace github.com/outafrica/laravel-harmony-modules/go => ../../../vendor/outafrica/laravel-harmony-modules/go\n"
	if got := v.packages("go", goMod); got != "module companion\n\nrequire github.com/outafrica/laravel-harmony-modules/go v0.9.0\n\n" {
		t.Errorf("%q", got)
	}
}

func TestTheAppsGoModKeepsItsOwnLines(t *testing.T) {
	mine := "module app\n\ngo 1.27\n\nrequire (\n\tgithub.com/outafrica/laravel-harmony/go v0.3.0\n\tmodules/blog v0.0.0\n)\n\nreplace modules/blog => ./Modules/Blog\n"
	got := rootGoMod(mine, "\nrequire modules/comments v0.0.0\n\nreplace modules/comments => Modules/Comments\n")
	if !strings.Contains(got, "github.com/outafrica/laravel-harmony/go v0.3.0") || strings.Contains(got, "modules/blog") ||
		!strings.HasSuffix(got, "\nrequire modules/comments v0.0.0\n\nreplace modules/comments => Modules/Comments\n") {
		t.Error(got)
	}
}

// goApp is a Go main app's folder, with its go.mod.
func goApp(t *testing.T, goMod string) (string, *laraveltest.Client) {
	t.Helper()
	root := t.TempDir()
	for _, folder := range []string{"public"} {
		if err := os.MkdirAll(filepath.Join(root, folder), 0o755); err != nil {
			t.Fatal(err)
		}
	}
	if err := os.WriteFile(filepath.Join(root, "go.mod"), []byte(goMod), 0o644); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(root, "main.go"), []byte("package main\n\n// modules.New(allModules()...)\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	cfg := laraveltest.Config()
	cfg.App.BasePath = root
	cfg.Database.URL = "sqlite://" + filepath.Join(t.TempDir(), "database.sqlite")

	return root, laraveltest.New(t, laravel.Options{
		Config:   cfg,
		Drivers:  []db.Driver{sqlite.Driver},
		Packages: []laravel.Package{New()},
	})
}

const appGoMod = "module app\n\ngo 1.27\n\nrequire (\n\tgithub.com/outafrica/laravel-harmony-modules/go v0.4.0\n\tgo.laravel.com v0.7.0\n)\n"

func read(t *testing.T, path string) string {
	t.Helper()
	content, err := os.ReadFile(path)
	if err != nil {
		t.Fatal(err)
	}

	return string(content)
}

func statusesIn(t *testing.T, root string) map[string]bool {
	t.Helper()
	var list map[string]bool
	if err := json.Unmarshal([]byte(read(t, filepath.Join(root, "modules_statuses.json"))), &list); err != nil {
		t.Fatal(err)
	}

	return list
}

func TestAModuleInGoIsListedInTheApp(t *testing.T) {
	root, c := goApp(t, appGoMod)
	c.Command("module:make Blog Type --disabled").AssertSuccessful()

	module := read(t, filepath.Join(root, "Modules/Blog/go.mod"))
	if !strings.HasPrefix(module, "module modules/blog\n\ngo 1.27\n") || !strings.Contains(module, "github.com/outafrica/laravel-harmony-modules/go v"+Version) || !strings.Contains(module, "go.laravel.com v0.7.0") {
		t.Error(module)
	}
	migrations := read(t, filepath.Join(root, "Modules/Blog/database/migrations/migrations.go"))
	if !strings.Contains(migrations, "go run . module:make-migration") || !strings.Contains(migrations, `_create_blog_items_table", Run: createBlogItemsTable, Down: createBlogItemsTableDown},`) {
		t.Error(migrations)
	}
	if !strings.Contains(read(t, filepath.Join(root, "Modules/Type/module.go")), "package typemodule") {
		t.Error("Type's package")
	}
	goMod := read(t, filepath.Join(root, "go.mod"))
	if !strings.HasSuffix(goMod, "go.laravel.com v0.7.0\n)\n\nrequire modules/blog v0.0.0\n\nreplace modules/blog => ./Modules/Blog\n\nrequire modules/typemodule v0.0.0\n\nreplace modules/typemodule => ./Modules/Type\n") {
		t.Error(goMod)
	}
	list := read(t, filepath.Join(root, "modules.go"))
	if !strings.Contains(list, "\t\"modules/blog\"\n\t\"modules/typemodule\"\n)") || !strings.Contains(list, "return []modules.Module{\n\t\tmodules.Module{Name: \"Blog\", Package: blog.New()},\n\t\tmodules.Module{Name: \"Type\", Package: typemodule.New()},\n\t}\n") {
		t.Error(list)
	}
	if got := statusesIn(t, root); !(len(got) == 2 && got["Blog"] == false && got["Type"] == false) {
		t.Error(got)
	}
}

func TestAModuleIsMadeAgainOnlyWithForce(t *testing.T) {
	root, c := goApp(t, appGoMod)
	c.Command("module:make Blog --plain").AssertSuccessful()
	if _, err := os.Stat(filepath.Join(root, "Modules/Blog/vite.config.js")); err == nil {
		t.Error("a plain module has no assets")
	}
	c.Command("module:make Blog").AssertExitCode(1).AssertErrorOutputContains("Module [Blog] already exists!")
	c.Command("module:make Blog --force").AssertSuccessful()
	if _, err := os.Stat(filepath.Join(root, "Modules/Blog/vite.config.js")); err != nil {
		t.Error(err)
	}
}

func TestNamesThatCantBeAModuleAreRefused(t *testing.T) {
	root, c := goApp(t, appGoMod)
	c.Command("module:make 1Blog").AssertExitCode(1).AssertErrorOutputContains("is not valid")
	c.Command("module:make api").AssertExitCode(1).AssertErrorOutputContains("/api is the address")
	c.Command("module:make Blog --lang=python").AssertExitCode(1).AssertErrorOutputContains("The language [python] is not supported.")
	if _, err := os.Stat(filepath.Join(root, "Modules")); err == nil {
		t.Error("nothing is written")
	}
}

func TestAModuleThatAsksForAnotherVersionStopsTheNext(t *testing.T) {
	root, c := goApp(t, appGoMod)
	c.Command("module:make Blog").AssertSuccessful()
	path := filepath.Join(root, "Modules/Blog/go.mod")
	if err := os.WriteFile(path, []byte(strings.Replace(read(t, path), "go.laravel.com v0.7.0", "go.laravel.com v0.6.0", 1)), 0o644); err != nil {
		t.Fatal(err)
	}
	c.Command("module:make Comments").AssertExitCode(1).
		AssertErrorOutputContains("Module [Blog] asks for go.laravel.com v0.6.0, but this project uses v0.7.0 (the app's go.mod).")
}

func TestAModuleInRustIsAddedToTheRustCompanion(t *testing.T) {
	root, c := goApp(t, appGoMod+"\nrequire github.com/outafrica/laravel-harmony/go v0.3.1\n")
	c.Command("module:make Payments --lang=rust").AssertSuccessful()

	companion := filepath.Join(root, "Modules/.runtime/rust")
	cargo := read(t, filepath.Join(companion, "Cargo.toml"))
	for _, want := range []string{
		`laravel-harmony-modules = "` + cargoRangeOf(Version) + `"`,
		"laravel-rust = { version = \"" + data().versions["laravel-rust"] + "\"",
		listStart + "\nlaravel-harmony = { version = \"0.3\", features = [\"redis\"] }\nmodule-payments = { path = \"../../Payments\" }\n" + listEnd,
	} {
		if !strings.Contains(cargo, want) {
			t.Errorf("%s doesn't contain %s", cargo, want)
		}
	}
	list := read(t, filepath.Join(companion, "src/modules.rs"))
	if !strings.Contains(list, "HarmonyServiceProvider") || !strings.Contains(list, "Modules::companion()\n        .with(\"Payments\", module_payments::PaymentsServiceProvider)\n}") {
		t.Error(list)
	}
	if link, err := os.Readlink(filepath.Join(companion, "public")); err != nil || link != "../../../public" {
		t.Error(link, err)
	}
	module := read(t, filepath.Join(root, "Modules/Payments/Cargo.toml"))
	if !strings.Contains(module, "laravel-harmony = { version = \"0.3\", features = [\"redis\"] }") {
		t.Error(module)
	}
	if !strings.Contains(read(t, filepath.Join(root, "Modules/Payments/database/seeders/mod.rs")), "go run . ") {
		t.Error("the seeders name go run .")
	}
	if _, err := os.Stat(filepath.Join(root, "modules.go")); err == nil {
		t.Error("the app's own list is untouched")
	}
}

func TestAModuleInPHPIsMadeByPHP(t *testing.T) {
	scripts := t.TempDir()
	log := filepath.Join(scripts, "ran.log")
	script := filepath.Join(scripts, "php.sh")
	if err := os.WriteFile(script, []byte("#!/bin/sh\necho \"$*\" >> '"+log+"'\nexit 0\n"), 0o755); err != nil {
		t.Fatal(err)
	}
	t.Setenv("MODULES_PHP_COMPANION", script)
	root, c := goApp(t, appGoMod)
	if err := os.MkdirAll(filepath.Join(root, "Modules/.runtime/php"), 0o755); err != nil {
		t.Fatal(err)
	}
	c.Command("module:make Shop Cart --lang=php --plain --disabled").AssertSuccessful()
	if got := read(t, log); got != "artisan module:make Shop Cart --lang=php --plain --disabled --no-interaction\n" {
		t.Error(got)
	}
}
