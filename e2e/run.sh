#!/bin/bash
# Makes a new Laravel app with this package, gives it modules in PHP, Rust and Go, and checks that
# migrating and rolling back one module leaves the others alone.
# Uses SQLite, or the database in DB_CONNECTION, DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME and
# DB_PASSWORD. Every table in it is deleted.
set -e
exec </dev/null
e2e=$(cd "$(dirname "$0")" && pwd)
work=$(mktemp -d "${TMPDIR:-/tmp}/modules-e2e.XXXXXX")
trap 'rm -rf "$work"' EXIT

(cd "$e2e/rust" && cargo build -q)
(cd "$e2e/go" && go build -o "$work/go-companion" .)

composer create-project -q --no-interaction --no-scripts laravel/laravel "$work/app" "^13.0"
cd "$work/app"
# Shows what a command printed only when it fails.
quietly() { "$@" > "$work/output" 2>&1 || { cat "$work/output"; exit 1; }; }
composer config repositories.local "{\"type\": \"path\", \"url\": \"$(dirname "$e2e")\", \"options\": {\"symlink\": true}}"
composer config allow-plugins.wikimedia/composer-merge-plugin true
composer config --json extra.merge-plugin.include '["Modules/*/composer.json"]'
composer require -q --no-interaction --no-scripts "outafrica/laravel-harmony-modules:@dev"
cp .env.example .env && php artisan key:generate -q
touch database/database.sqlite

export DB_CONNECTION=${DB_CONNECTION:-sqlite}
case $DB_CONNECTION in
    sqlite) export DB_DATABASE=$work/app/database/database.sqlite; url="sqlite://$DB_DATABASE" ;;
    mysql) url="mysql://$DB_USERNAME:$DB_PASSWORD@$DB_HOST:$DB_PORT/$DB_DATABASE" ;;
    pgsql) url="postgres://$DB_USERNAME:$DB_PASSWORD@$DB_HOST:$DB_PORT/$DB_DATABASE?sslmode=disable" ;;
esac
export COMPANION_DATABASE_URL=$url E2E_RUST="${CARGO_TARGET_DIR:-$e2e/rust/target}/debug/companion" E2E_GO="$work/go-companion"
quietly php artisan vendor:publish --tag=config --provider='Nwidart\Modules\LaravelModulesServiceProvider'
cp "$e2e/companions.php" companions.php
sed -i.bak "s|'companions' => \[|'companions' => require(base_path('companions.php')),\n    'unused' => [|" config/modules.php

quietly php artisan module:make Shop --no-interaction
rm -f Modules/Shop/database/migrations/*
for name in Payments Refunds Blog Comments; do
    mkdir "Modules/$name" && cp "$e2e/Modules/$name/module.json" "Modules/$name/"
    quietly php artisan module:enable "$name"
done
cp "$e2e/Modules/Shop/"*.php Modules/Shop/database/migrations/

quietly php artisan db:wipe --force
php "$e2e/check.php" "$PWD"
