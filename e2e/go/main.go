// The companion that runs the test modules written in Go.
package main

import (
	"github.com/outafrica/laravel-harmony-modules/go"
	laravel "go.laravel.com"
	"go.laravel.com/db"
	"go.laravel.com/db/mysql"
	"go.laravel.com/db/postgres"
	"go.laravel.com/db/sqlite"
	"modules/blog"
	"modules/comments"
)

func main() {
	laravel.Run(laravel.Options{
		Packages: []laravel.Package{modules.New(
			modules.Module{Name: "Blog", Package: blog.New()},
			modules.Module{Name: "Comments", Package: comments.New()},
		)},
		Drivers: []db.Driver{sqlite.Driver, mysql.Driver, postgres.Driver},
	})
}
