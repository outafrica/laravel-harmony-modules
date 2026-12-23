package modules

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"regexp"
	"strings"
	"sync/atomic"

	"go.laravel.com/db"
)

// Enabled returns a check that is true while the main app has the module
// enabled. A scheduled task of the module runs only while it is enabled with:
//
//	schedule.Call(prune).Daily().When(modules.Enabled("Blog"))
//
// The check reads the status where the main app keeps it, which php artisan
// module:serve passes in MODULES_STATUSES: its database activator's table or
// its statuses file. With another activator, or outside a companion, the
// module counts as enabled. In a main app made with New, it reads the app's
// own statuses.
func Enabled(name string) func(ctx context.Context) (bool, error) {
	return func(ctx context.Context) (bool, error) {
		store, unlisted := os.Getenv("MODULES_STATUSES"), false
		if main, ok := mainApps.Load().(mainStatuses); ok && store == "" {
			store, unlisted = main.store, main.own[strings.ToLower(name)]
		}
		var conn *db.DB
		if strings.HasPrefix(store, "table:") {
			conn = db.From(ctx)
		}

		return enabled(ctx, conn, store, name, unlisted)
	}
}

// mainStatuses is where a main app keeps statuses, and the modules compiled
// into it, for Enabled in that app.
type mainStatuses struct {
	store string
	own   map[string]bool
}

var mainApps atomic.Value

// statusTable is a table name the main app could have: never anything else in SQL.
var statusTable = regexp.MustCompile(`^[A-Za-z0-9_]+(\.[A-Za-z0-9_]+)?$`)

type moduleStatus struct {
	Name    string `db:"name"`
	Enabled bool   `db:"enabled"`
}

// enabled reads a module's status. A module the store doesn't list is
// unlisted: disabled, as in PHP, where module:make records every module,
// except those compiled into a Go app, which no command records.
func enabled(ctx context.Context, conn *db.DB, store, name string, unlisted bool) (bool, error) {
	kind, where, _ := strings.Cut(store, ":")
	switch kind {
	case "table":
		if !statusTable.MatchString(where) {
			return false, fmt.Errorf("modules: MODULES_STATUSES names the table %q, which is not a table name", where)
		}
		statuses, err := db.Table(where).On(conn).Select("name", "enabled").Get[moduleStatus](ctx)
		if err != nil {
			return false, err
		}
		for _, status := range statuses {
			if strings.EqualFold(status.Name, name) {
				return status.Enabled, nil
			}
		}

		return unlisted, nil
	case "file":
		contents, err := os.ReadFile(where)
		if errors.Is(err, fs.ErrNotExist) {
			return unlisted, nil
		}
		if err != nil {
			return false, err
		}
		var statuses map[string]any
		if err := json.Unmarshal(contents, &statuses); err != nil {
			return false, fmt.Errorf("modules: the statuses file %s is not valid: %w", where, err)
		}
		// The exact name first, as the main app reads it.
		if status, ok := statuses[name]; ok {
			return status == true, nil
		}
		for stored, status := range statuses {
			if strings.EqualFold(stored, name) {
				return status == true, nil
			}
		}

		return unlisted, nil
	default:
		return true, nil
	}
}
