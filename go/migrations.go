package modules

import (
	"cmp"
	"context"
	"database/sql/driver"
	"errors"
	"fmt"
	"slices"
	"strings"

	"go.laravel.com/db"
)

// Migration is one of a module's migrations. It is Laravel's db.Migration with
// Down, which module:migrate-rollback and module:migrate-reset run to undo it.
// A module gives its migrations from a Migrations method:
//
//	func (Module) Migrations() []modules.Migration { return migrations.All }
//
// Laravel's own migrate and this package's module:migrate run them with Run,
// as any other migration.
type Migration struct {
	// Name uniquely identifies the migration in the migrations table.
	Name string
	// Run makes the change.
	Run func(ctx context.Context) error
	// Down, when not nil, undoes what Run did. It runs the way Run does: in a
	// transaction that also deletes the migration's record, or without one
	// when NoTransaction is set.
	Down func(ctx context.Context) error
	// NoTransaction runs Run and Down outside a transaction, as with
	// db.Migration.
	NoTransaction bool
}

// migrated is a module's Package that has migrations of its own.
type migrated interface {
	Migrations() []Migration
}

// laravelMigrations returns the migrations as Laravel's, which have no Down.
func laravelMigrations(list []Migration) []db.Migration {
	out := make([]db.Migration, len(list))
	for i, migration := range list {
		out[i] = db.Migration{Name: migration.Name, Run: migration.Run, NoTransaction: migration.NoTransaction}
	}

	return out
}

// lockKey and lockName are the lock that Laravel Go's migrate holds, so that a
// rollback and a deploy's migrate never run at once. Laravel keeps both
// private (migrationLock and the name in Migrator.lock in db/migrate.go), so
// TestTheLockIsLaravels checks them against each new Laravel Go release.
const (
	lockKey  = 0x6c61726176656c // "laravel" in ASCII
	lockName = "left(concat('laravel_migrations:', database()), 64)"
)

// errUndoneElsewhere is a migration that another process rolled back while this
// one waited for SQLite's write lock.
var errUndoneElsewhere = errors.New("rolled back by another process")

// undoer rolls back a module's migrations. Its records stay in the migrations
// table that Laravel and every language share.
type undoer struct {
	conn       *db.DB
	migrations []Migration
	starting   func(name string)
}

// rollback undoes migrations with their Down functions, latest first, and
// returns how many it undid: the given number of steps, one migration each, or
// with 0 steps, every one of the module's migrations in its latest batch.
//
// If any of them has no Down, it returns an error before it undoes anything.
// If a Down fails, it stops and keeps what it has already undone. It holds the
// same lock as Laravel's migrate.
func (u undoer) rollback(ctx context.Context, steps int) (int, error) {
	if steps < 0 {
		return 0, fmt.Errorf("can't roll back %d steps", steps)
	}
	u.conn = u.conn.Writer()
	unlock, err := u.lock(ctx)
	if err != nil {
		return 0, err
	}
	defer unlock()

	ran, err := u.batches(ctx)
	if err != nil || len(ran) == 0 {
		return 0, err
	}
	undo := slices.DeleteFunc(slices.Clone(u.migrations), func(migration Migration) bool { return ran[migration.Name] == 0 })
	slices.SortFunc(undo, func(a, b Migration) int {
		return cmp.Or(cmp.Compare(ran[b.Name], ran[a.Name]), strings.Compare(b.Name, a.Name))
	})
	if steps > 0 {
		undo = undo[:min(steps, len(undo))]
	} else if len(undo) > 0 {
		latest := ran[undo[0].Name]
		undo = slices.DeleteFunc(undo, func(migration Migration) bool { return ran[migration.Name] != latest })
	}
	for _, migration := range undo {
		if migration.Down == nil {
			return 0, fmt.Errorf("nothing was rolled back, because the migration `%s` has no Down function", migration.Name)
		}
	}

	count := 0
	for _, migration := range undo {
		if u.starting != nil {
			u.starting(migration.Name)
		}
		switch err := u.undo(ctx, migration); {
		case errors.Is(err, errUndoneElsewhere):
		case err != nil:
			return count, fmt.Errorf("rolling back the migration `%s` failed: %w", migration.Name, err)
		default:
			count++
		}
	}

	return count, nil
}

// ran counts the module's migrations that have run.
func (u undoer) ran(ctx context.Context) (int, error) {
	batches, err := u.batches(ctx)
	if err != nil {
		return 0, err
	}
	count := 0
	for _, migration := range u.migrations {
		if batches[migration.Name] > 0 {
			count++
		}
	}

	return count, nil
}

// batches returns the batch each recorded migration ran in, by name. It is
// empty when there is no migrations table yet.
func (u undoer) batches(ctx context.Context) (map[string]int, error) {
	statuses, err := db.Migrator{DB: u.conn, Migrations: laravelMigrations(u.migrations)}.Status(ctx)
	if err != nil {
		return nil, err
	}
	batches := make(map[string]int, len(statuses))
	for _, status := range statuses {
		batches[status.Name] = status.Batch
	}

	return batches, nil
}

// undo rolls one migration back and deletes its record.
func (u undoer) undo(ctx context.Context, migration Migration) error {
	forget := func(ctx context.Context) error {
		_, err := db.Table("migrations").Where("migration", "=", migration.Name).Delete(ctx)

		return err
	}
	if migration.NoTransaction {
		ctx = u.conn.Context(ctx)
		if err := migration.Down(ctx); err != nil {
			return err
		}

		return forget(ctx)
	}

	// As Laravel's migrations do, SQLite turns foreign key checks off while
	// the schema changes, and checks once before the commit.
	return u.conn.Schema().WithoutForeignKeyConstraints(ctx, func(ctx context.Context) error {
		// On SQLite, another process may have rolled it back while this one
		// waited for the write lock.
		recorded, err := db.Table("migrations").Where("migration", "=", migration.Name).Exists(ctx)
		if err != nil || !recorded {
			return cmp.Or(err, errUndoneElsewhere)
		}
		if err := migration.Down(ctx); err != nil {
			return err
		}

		return forget(ctx)
	})
}

// lock takes Laravel's migration lock in a transaction of its own, on a
// connection of its own, and returns the function that releases it. SQLite has
// no lock that outlives a transaction, so there each migration's transaction
// holds the write lock instead.
func (u undoer) lock(ctx context.Context) (unlock func(), err error) {
	var acquire, release string
	switch u.conn.Dialect() {
	case db.Postgres:
		// A transaction lock keeps one server connection, even behind a
		// pooler such as PgBouncer. It sits idle while the migrations are
		// undone, so the idle-in-transaction timeout is turned off.
		acquire = fmt.Sprintf("select 1 from set_config('idle_in_transaction_session_timeout', '0', true), pg_advisory_xact_lock(%d)", lockKey)
	case db.MySQL, db.MariaDB:
		acquire, release = "select get_lock("+lockName+", 86400)", "select release_lock("+lockName+")"
	default:
		return func() {}, nil
	}
	pool := u.conn.Pool()
	if pool.Stats().MaxOpenConnections == 1 {
		return nil, errors.New("rolling back needs two or more database connections, one of them to hold the migration lock: set DB_MAX_CONNECTIONS to 2 or more")
	}
	conn, err := pool.Conn(ctx)
	if err != nil {
		return nil, err
	}
	tx, err := conn.BeginTx(context.WithoutCancel(ctx), nil)
	if err != nil {
		_ = conn.Close()

		return nil, err
	}
	// pg_advisory_xact_lock waits as long as it takes, and get_lock returns 0
	// when its wait of a day times out.
	acquired := int64(1)
	if err := tx.QueryRowContext(ctx, acquire).Scan(&acquired); err != nil || acquired != 1 {
		_ = tx.Rollback()
		_ = conn.Close()

		return nil, cmp.Or(err, errors.New("another migrate held the migration lock for a day"))
	}

	return func() {
		var err error
		if release != "" {
			_, err = tx.ExecContext(context.WithoutCancel(ctx), release)
		}
		_ = tx.Rollback()
		if err != nil {
			// The lock stays with the connection, so the pool mustn't keep it.
			_ = conn.Raw(func(any) error { return driver.ErrBadConn })
		}
		_ = conn.Close()
	}, nil
}
