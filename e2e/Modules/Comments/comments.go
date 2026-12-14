// Package comments is a module written in Go for the tests. It only has migrations.
package comments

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
		table("2026_12_12_090001_create_comments_table", "comments"),
		table("2026_12_12_110001_create_comment_votes_table", "comment_votes"),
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
