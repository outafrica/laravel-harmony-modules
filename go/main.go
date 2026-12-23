package modules

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"time"

	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/schema"
)

// found is a module in the main app's modules folder, as its module.json
// describes it.
type found struct {
	Name     string
	Language string
	Prefix   string
	Also     []string
}

// modulesFolder is where the main app keeps its modules: MODULES_PATH, or
// Modules in the app's folder.
func modulesFolder(env *config.Env, cfg *config.Config) string {
	folder := env.String("MODULES_PATH", filepath.Join(cfg.App.BasePath, "Modules"))
	if absolute, err := filepath.Abs(folder); err == nil {
		return absolute
	}

	return folder
}

// discover reads every module.json in the folder, sorted by name. A folder
// without modules has none.
func discover(folder string) ([]found, error) {
	files, err := filepath.Glob(filepath.Join(folder, "*", "module.json"))
	if err != nil {
		return nil, err
	}
	var list []found
	for _, file := range files {
		var module struct {
			Name     string
			Language string
			Routes   struct {
				Prefix string
				Also   []string
			}
		}
		content, err := os.ReadFile(file)
		if err == nil {
			err = json.Unmarshal(content, &module)
		}
		if err != nil {
			return nil, fmt.Errorf("modules: %s: %w", file, err)
		}
		name := filepath.Base(filepath.Dir(file))
		language := strings.ToLower(module.Language)
		if language == "" {
			language = "php"
		}
		prefix := strings.Trim(module.Routes.Prefix, "/")
		if prefix == "" {
			prefix = strings.ToLower(name)
		}
		var also []string
		for _, path := range module.Routes.Also {
			if path = strings.Trim(path, "/"); path != "" {
				also = append(also, path)
			}
		}
		list = append(list, found{Name: name, Language: language, Prefix: prefix, Also: also})
	}
	slices.SortFunc(list, func(a, b found) int { return strings.Compare(a.Name, b.Name) })

	return list, nil
}

// statusStore is where the main app keeps module statuses: MODULES_STATUSES,
// which is table:<name> or file:<path>, or the statuses file in the app's
// folder, as PHP's file activator keeps it. A file's path is absolute, so a
// companion in another folder finds it.
func statusStore(env *config.Env, cfg *config.Config) string {
	store := env.String("MODULES_STATUSES", "file:"+filepath.Join(cfg.App.BasePath, "modules_statuses.json"))
	if path, ok := strings.CutPrefix(store, "file:"); ok {
		if absolute, err := filepath.Abs(path); err == nil {
			return "file:" + absolute
		}
	}

	return store
}

// setStatus enables or disables a module where the main app keeps statuses.
func setStatus(ctx context.Context, store, name string, enable bool) error {
	kind, where, _ := strings.Cut(store, ":")
	switch kind {
	case "table":
		if !statusTable.MatchString(where) {
			return fmt.Errorf("modules: MODULES_STATUSES names the table %q, which is not a table name", where)
		}
		statuses, err := db.Table(where).Select("name", "enabled").Get[moduleStatus](ctx)
		if err != nil {
			return err
		}
		// Names compare in lower case, as PHP's database activator does.
		for _, status := range statuses {
			if strings.EqualFold(status.Name, name) {
				_, err := db.Table(where).Where("name", "=", status.Name).Update(ctx, db.Values{"enabled": enable, "updated_at": time.Now()})

				return err
			}
		}

		return db.Table(where).Insert(ctx, db.Values{"name": name, "enabled": enable, "updated_at": time.Now()})
	case "file":
		statuses := map[string]any{}
		contents, err := os.ReadFile(where)
		if err != nil && !errors.Is(err, fs.ErrNotExist) {
			return err
		}
		if len(bytes.TrimSpace(contents)) > 0 {
			if err := json.Unmarshal(contents, &statuses); err != nil {
				return fmt.Errorf("modules: the statuses file %s is not valid: %w", where, err)
			}
		}
		key := name
		for stored := range statuses {
			if strings.EqualFold(stored, name) {
				key = stored
			}
		}
		statuses[key] = enable
		// Four spaces, as PHP writes it.
		encoded, err := json.MarshalIndent(statuses, "", "    ")
		if err != nil {
			return err
		}

		return os.WriteFile(where, append(encoded, '\n'), 0o644)
	default:
		return fmt.Errorf("modules: MODULES_STATUSES must be table:<name> or file:<path>, not %q", store)
	}
}

// statusesMigration creates the statuses table that PHP's
// module:statuses-table makes, when MODULES_STATUSES names a table.
func statusesMigration(table string) db.Migration {
	return db.Migration{
		Name: "2026_12_23_000000_create_" + table + "_table",
		Run: func(ctx context.Context) error {
			return schema.Create(ctx, table, func(t *schema.Blueprint) {
				t.String("name").Primary()
				t.Boolean("enabled")
				t.Timestamp("updated_at").Nullable()
			})
		},
	}
}
