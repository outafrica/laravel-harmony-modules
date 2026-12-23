// A Laravel Go app for the e2e: Blog, written in Go, is compiled in, and
// Payments, written in Rust, runs beside it in the companion that
// ./app module:serve starts. run.sh copies this file into a new folder.
package main

import (
	modules "github.com/outafrica/laravel-harmony-modules/go"
	laravel "go.laravel.com"
	"go.laravel.com/db"
	"go.laravel.com/db/mysql"
	"go.laravel.com/db/postgres"
	"go.laravel.com/db/sqlite"

	"modules/blog"
)

func main() {
	laravel.Run(laravel.Options{
		Drivers:  []db.Driver{sqlite.Driver, mysql.Driver, postgres.Driver},
		Packages: []laravel.Package{modules.New(modules.Module{Name: "Blog", Package: blog.New()})},
	})
}
