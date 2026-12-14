// Package blog is a module written in Go for the tests. It only has migrations.
package blog

import (
	"context"

	laravel "go.laravel.com"
	"go.laravel.com/db"
	"go.laravel.com/schema"
)

type Module struct{}

func New() Module { return Module{} }

func (Module) Register(app *laravel.Registrar) error {
	app.Migrations(
		table("2026_12_12_100001_create_posts_table", "posts"),
	)

	return nil
}

func table(migration, name string) db.Migration {
	return db.Migration{
		Name: migration,
		Run: func(ctx context.Context) error {
			return schema.Create(ctx, name, func(table *schema.Blueprint) { table.ID() })
		},
		Down: func(ctx context.Context) error { return schema.Drop(ctx, name) },
	}
}
