// The Go companion of the login tests. It is the one module:make writes, and honours
// PROHIBIT_DESTRUCTIVE_COMMANDS as laravel-harmony's own companions do.
package main

import (
	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/db/mysql"
	"go.laravel.com/db/postgres"
	"go.laravel.com/db/sqlite"
)

func main() {
	laravel.Run(configure(laravel.Options{
		Drivers: []db.Driver{sqlite.Driver, mysql.Driver, postgres.Driver},
		Configure: func(cfg *config.Config, env *config.Env) {
			cfg.Database.ProhibitDestructiveCommands = env.Bool("PROHIBIT_DESTRUCTIVE_COMMANDS", false)
		},
	}))
}
