package modules

import (
	"context"
	"fmt"
	"os"
	"testing"
	"time"

	"go.laravel.com/db"
	"go.laravel.com/db/mysql"
	"go.laravel.com/db/postgres"
)

// TestTheLockIsLaravels checks that a rollback holds the lock that Laravel Go's
// migrate takes, whose key and name Laravel keeps private. It runs on the
// databases in MODULES_TEST_POSTGRES_URL and MODULES_TEST_MYSQL_URL, as CI
// sets them, and is skipped without them.
func TestTheLockIsLaravels(t *testing.T) {
	for name, variable := range map[string]string{"PostgreSQL": "MODULES_TEST_POSTGRES_URL", "MySQL": "MODULES_TEST_MYSQL_URL"} {
		t.Run(name, func(t *testing.T) {
			url := os.Getenv(variable)
			if url == "" {
				t.Skip(variable + " isn't set")
			}
			ctx := context.Background()
			conn, err := db.Open(db.Config{URL: url, MaxConnections: 4}, mysql.Driver, postgres.Driver)
			if err != nil {
				t.Fatal(err)
			}
			t.Cleanup(func() { _ = conn.Close() })

			unlock, err := undoer{conn: conn}.lock(ctx)
			if err != nil {
				t.Fatal(err)
			}
			migration := fmt.Sprintf("2026_01_01_000000_lock_test_%d", time.Now().UnixNano())
			t.Cleanup(func() { _, _ = db.Table("migrations").On(conn).Where("migration", "=", migration).Delete(ctx) })
			ran, done := make(chan struct{}), make(chan error, 1)
			go func() {
				_, err := db.Migrator{DB: conn, Migrations: []db.Migration{{Name: migration, Run: func(context.Context) error {
					close(ran)

					return nil
				}}}}.Migrate(ctx)
				done <- err
			}()

			select {
			case <-ran:
				unlock()
				t.Fatal("Laravel's migrate ran while a rollback held the lock")
			case <-time.After(2 * time.Second):
			}
			unlock()
			select {
			case err := <-done:
				if err != nil {
					t.Fatal(err)
				}
			case <-time.After(30 * time.Second):
				t.Fatal("Laravel's migrate didn't run once the lock was released")
			}
		})
	}
}
