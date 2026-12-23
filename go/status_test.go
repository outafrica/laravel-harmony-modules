package modules

import (
	"context"
	"os"
	"path/filepath"
	"testing"

	"go.laravel.com/db"
	"go.laravel.com/db/sqlite"
)

func TestEnabledReadsTheMainAppsTable(t *testing.T) {
	ctx := context.Background()
	conn, err := db.Open(db.Config{URL: "sqlite://" + filepath.Join(t.TempDir(), "database.sqlite")}, sqlite.Driver)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = conn.Close() })
	if _, err := conn.Exec(ctx, "create table module_statuses (name varchar primary key, enabled boolean not null, updated_at timestamp)"); err != nil {
		t.Fatal(err)
	}
	if _, err := conn.Exec(ctx, "insert into module_statuses (name, enabled) values ('Blog', 1), ('Shop', 0)"); err != nil {
		t.Fatal(err)
	}

	for name, want := range map[string]bool{"Blog": true, "blog": true, "Shop": false, "Unknown": false} {
		got, err := enabled(ctx, conn, "table:module_statuses", name, false)
		if err != nil || got != want {
			t.Errorf("enabled(%q) = %v, %v; want %v", name, got, err, want)
		}
	}

	if _, err := enabled(ctx, conn, "table:module_statuses; drop table x", "Blog", false); err == nil {
		t.Error("a store that is not a table name was used")
	}
}

func TestEnabledReadsTheMainAppsFile(t *testing.T) {
	file := filepath.Join(t.TempDir(), "modules_statuses.json")
	if err := os.WriteFile(file, []byte(`{"Blog": true, "Shop": false}`), 0o600); err != nil {
		t.Fatal(err)
	}

	for name, want := range map[string]bool{"Blog": true, "BLOG": true, "Shop": false, "Unknown": false} {
		got, err := enabled(context.Background(), nil, "file:"+file, name, false)
		if err != nil || got != want {
			t.Errorf("enabled(%q) = %v, %v; want %v", name, got, err, want)
		}
	}

	if got, err := enabled(context.Background(), nil, "file:"+file+".missing", "Blog", false); err != nil || got {
		t.Errorf("a missing file gave %v, %v; want every module disabled", got, err)
	}
}

func TestWithoutAStoreEveryModuleIsEnabled(t *testing.T) {
	t.Setenv("MODULES_STATUSES", "")
	// A main app made in another test keeps its statuses here.
	previous, _ := mainApps.Load().(mainStatuses)
	mainApps.Store(mainStatuses{})
	t.Cleanup(func() { mainApps.Store(previous) })
	got, err := Enabled("Blog")(context.Background())
	if err != nil || !got {
		t.Errorf("Enabled = %v, %v; want true", got, err)
	}
}
