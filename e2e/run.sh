#!/bin/bash
# Makes a new Laravel app with this package, makes modules in PHP, Rust and Go with module:make, and
# checks that migrating, rolling back, resetting and seeding one module leaves the others alone.
# Uses SQLite, or the database in DB_CONNECTION, DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME and
# DB_PASSWORD. Every table in it is deleted.
set -e
exec </dev/null
e2e=$(cd "$(dirname "$0")" && pwd)
work=$(mktemp -d "${TMPDIR:-/tmp}/modules-e2e.XXXXXX")
trap 'rm -rf "$work"' EXIT

# With E2E_COVERAGE set to a folder, the Rust and Go companions are built to measure coverage, and
# the results are written there as go.out and rust.lcov.
coverage=${E2E_COVERAGE:-}
if [ -n "$coverage" ]; then
    mkdir -p "$coverage/go" "$coverage/rust"
    export GOCOVERDIR=$coverage/go GOFLAGS="-cover -coverpkg=.,github.com/outafrica/laravel-harmony-modules/go/..."
    export LLVM_PROFILE_FILE=$coverage/rust/%p-%m.profraw RUSTFLAGS="-C instrument-coverage"
fi

# The package as Composer gets it, with the changes that are staged.
mkdir "$work/package"
git -C "$e2e/.." archive "$(git -C "$e2e/.." write-tree)" | tar -x -C "$work/package"

composer create-project -q --no-interaction --no-scripts laravel/laravel "$work/my app" "^13.0"
cd "$work/my app"
# Shows what a command printed only when it fails.
quietly() { "$@" > "$work/output" 2>&1 || { cat "$work/output"; exit 1; }; }
composer config repositories.local "{\"type\": \"path\", \"url\": \"$work/package\", \"options\": {\"symlink\": false}}"
composer config allow-plugins.wikimedia/composer-merge-plugin true
composer config --json extra.merge-plugin.include '["Modules/*/composer.json"]'
composer require -q --no-interaction --no-scripts "outafrica/laravel-harmony-modules:@dev"
# Generated modules and companions name this package's release on crates.io and the Go proxy, which may not be out yet,
# so Cargo and Go build this checkout instead. Cargo takes it from vendor, as the Rust app below does, so both get the
# same crate. Go's replace line goes into each go.mod that a build or test starts from, and module:make keeps it.
mkdir -p "$work/.cargo"
cat > "$work/.cargo/config.toml" <<EOF
[patch.crates-io]
laravel-harmony-modules = { path = "$PWD/vendor/outafrica/laravel-harmony-modules/rust" }
EOF
local_go() { for folder in "$@"; do (cd "$folder" && go mod edit -replace "github.com/outafrica/laravel-harmony-modules/go=$work/package/go"); done; }
cp .env.example .env && php artisan key:generate -q
touch database/database.sqlite

export DB_CONNECTION=${DB_CONNECTION:-sqlite}
[ "$DB_CONNECTION" != sqlite ] || export DB_DATABASE="$PWD/database/database.sqlite"
quietly php artisan vendor:publish --tag=config --provider='Nwidart\Modules\LaravelModulesServiceProvider'
# A companion gets none of these variables by itself. They let several runs share one build.
sed -i.bak "s|'environment' => \[\]|'environment' => ['CARGO_TARGET_DIR' => env('CARGO_TARGET_DIR'), 'CARGO_PROFILE_DEV_DEBUG' => 'false', 'RUSTFLAGS' => env('RUSTFLAGS'), 'LLVM_PROFILE_FILE' => env('LLVM_PROFILE_FILE'), 'GOFLAGS' => env('GOFLAGS'), 'GOCOVERDIR' => env('GOCOVERDIR')]|" config/modules.php

quietly php artisan module:make Shop --no-interaction
quietly php artisan module:make Payments Refunds --lang=rust --no-interaction
quietly php artisan module:make Blog Comments --lang=go --no-interaction
local_go Modules/.runtime/go Modules/Blog Modules/Comments
# Without migrations, and with a name that Go reserves. They only have to build.
quietly php artisan module:make Reports --lang=rust --plain --no-interaction
quietly php artisan module:make Type --lang=go --plain --no-interaction
local_go Modules/Type
mkdir -p Modules/Shop/database/migrations
cp "$e2e/shop/"*.php Modules/Shop/database/migrations/
# The second migrations of Refunds and Comments, for --step.
quietly php artisan module:make-migration create_refund_notes_table Refunds
quietly php artisan module:make-migration create_comment_votes_table Comments

quietly php artisan db:wipe --force
php "$e2e/check.php" "$PWD"

# Web requests. Deleting modules above took Payments and Blog away.
quietly php artisan module:make Payments --lang=rust --no-interaction
quietly php artisan module:make Blog --lang=go --no-interaction
local_go Modules/Blog
export MAIN_PORT=8790 MODULES_RUST_PORT=8791 MODULES_GO_PORT=8792 APP_URL=http://127.0.0.1:8790 SESSION_DRIVER=file CACHE_STORE=file
sed -i.bak "s|'timeout' => 60|'timeout' => 3|" config/modules.php
echo "Route::post('/form', fn () => 'form accepted');" >> routes/web.php
cp Modules/Payments/src/lib.rs "$work/lib.rs" && cp Modules/Blog/module.go "$work/module.go"
cat "$e2e/upload.rs" >> Modules/Payments/src/lib.rs
sed -i.bak 's|^        app.routing().web|        app.routing().api(\|route\| { route.post("/payments/upload", upload); route.get("/payments/assets", assets); });\n&|' Modules/Payments/src/lib.rs
cp "$e2e/upload.go" Modules/Blog/
sed -i.bak 's|^	app.Web(|	uploads(app)\n&|' Modules/Blog/module.go
# As npm run build would leave it: the companions read this manifest through their public folder.
mkdir -p public/build/assets
echo 'console.log("payments");' > public/build/assets/payments-1a.js
echo 'console.log("blog");' > public/build/assets/blog-2b.js
cat > public/build/manifest.json <<'JSON'
{
  "Modules/Payments/resources/assets/js/app.js": {"file": "assets/payments-1a.js", "src": "Modules/Payments/resources/assets/js/app.js", "isEntry": true},
  "Modules/Blog/resources/assets/js/app.js": {"file": "assets/blog-2b.js", "src": "Modules/Blog/resources/assets/js/app.js", "isEntry": true}
}
JSON
python3 "$e2e/forward.py"
rm -r public/build
rm Modules/Blog/upload.go
cp "$work/lib.rs" Modules/Payments/src/lib.rs && cp "$work/module.go" Modules/Blog/module.go

# The generated code passes both languages' own checks.
(cd Modules/.runtime/rust && cargo fmt --all --check && cargo clippy -q -- -D warnings)
(cd Modules/.runtime/go && go vet . modules/...)
test -z "$(gofmt -l Modules/*/*.go Modules/.runtime/go)" || { gofmt -d Modules; exit 1; }
echo "generated code is clean"

# module:test runs a Rust or Go module's tests with cargo test or go test.
quietly php artisan module:test Payments Blog

# As in production: programs that are already built, and no compiler to be found.
(cd Modules/.runtime/rust && cargo build -q)
(cd Modules/.runtime/go && go build -mod=mod -o companion .)
export MODULES_RUST_COMPANION="${CARGO_TARGET_DIR:-$PWD/Modules/.runtime/rust/target}/debug/companion"
export MODULES_GO_COMPANION="$PWD/Modules/.runtime/go/companion"
php=$(command -v php)
for name in Refunds Comments; do
    quietly env PATH=/usr/bin:/bin "$php" artisan module:migrate "$name" --force
    grep -q 'migrations ran' "$work/output" || { cat "$work/output"; exit 1; }
done
echo "programs that are already built work"

# A cache that every process shares, so that module:disable can pause a module's queue. The database was wiped above.
# Laravel Go and Laravel Rust store its expiration as a timestamp, and Laravel PHP as an integer, so not PHP's own.
quietly php artisan migrate --force --realpath --path="$e2e/cache"

# The PHP companion, made from the files of the guide "Run PHP modules in a Go or Rust app", where Shop, in PHP, runs
# for the Go and Rust apps below. Its route is below the module's prefix, as the main app forwards only those.
companion=Modules/.runtime/php
mkdir -p "$companion/bootstrap/cache" "$companion/public" "$companion/storage/logs" \
    "$companion/storage/framework/cache/data" "$companion/storage/framework/sessions" "$companion/storage/framework/views"
cp "$e2e/phpcompanion/composer.json" "$companion/" && cp "$e2e/phpcompanion/app.php" "$companion/bootstrap/"
cp artisan "$companion/" && cp public/index.php "$companion/public/"
(cd "$companion" && composer config repositories.local "{\"type\": \"path\", \"url\": \"$work/package\", \"options\": {\"symlink\": false}}" \
    && composer require -q --no-interaction --no-update "outafrica/laravel-harmony-modules:@dev" && quietly composer install --no-interaction)
echo "Route::get('/shop', fn () => 'Shop, in PHP, for '.request()->getHost().' over '.request()->getScheme());" >> Modules/Shop/routes/web.php

# A Laravel Go app that shares this app's modules: Blog is compiled in, and Payments runs in the Rust companion,
# which is already built. It runs from its own folder, as Laravel Go reads the .env where it runs and rejects some of
# PHP's settings, and gets only the settings it needs; MODULES_PATH and MODULES_STATUSES name this app's.
goapp="$work/go app" here=$PWD
mkdir "$goapp" && cp "$e2e/goapp/main.go" "$goapp/"
cat > "$goapp/go.mod" <<EOF
module goapp

go 1.27

require (
	github.com/outafrica/laravel-harmony-modules/go v0.0.0
	go.laravel.com v0.7.0
	modules/blog v0.0.0
)

replace github.com/outafrica/laravel-harmony-modules/go => "$PWD/vendor/outafrica/laravel-harmony-modules/go"

replace modules/blog => "$PWD/Modules/Blog"
EOF
(cd "$goapp" && go build -mod=mod -o app .)
case $DB_CONNECTION in
    sqlite) database_url="sqlite://$DB_DATABASE" ;;
    mysql) database_url="mysql://$DB_USERNAME:$DB_PASSWORD@$DB_HOST:$DB_PORT/$DB_DATABASE" ;;
    pgsql) database_url="postgres://$DB_USERNAME:$DB_PASSWORD@$DB_HOST:$DB_PORT/$DB_DATABASE?sslmode=disable" ;;
esac
(cd "$goapp" && env -i PATH="$PATH" HOME="$HOME" GO_APP="$goapp/app" APP_BASE_PATH="$goapp" MODULES_PATH="$here/Modules" \
    MODULES_STATUSES="file:$here/modules_statuses.json" APP_ENV=local APP_KEY="$(sed -n 's/^APP_KEY=//p' "$here/.env")" \
    APP_URL=http://127.0.0.1:8795 SERVER_PORT=8795 MODULES_RUST_PORT=8796 MODULES_PHP_PORT=8799 MODULES_RUST_COMPANION="$MODULES_RUST_COMPANION" CACHE_STORE=database \
    DATABASE_URL="$database_url" ${GOCOVERDIR:+GOCOVERDIR="$GOCOVERDIR"} ${LLVM_PROFILE_FILE:+LLVM_PROFILE_FILE="$LLVM_PROFILE_FILE"} \
    python3 "$e2e/goapp.py")

# A Laravel Rust app that shares this app's modules: Payments is compiled in, and Blog runs in the Go companion, which
# is already built. It runs from a folder without a .env, as Laravel Rust reads the one where it runs, and gets only
# the settings it needs.
rustapp="$work/rust app" here=$PWD
mkdir -p "$rustapp/src" && cp "$e2e/rustapp/main.rs" "$rustapp/src/"
cat > "$rustapp/Cargo.toml" <<EOF
[package]
name = "rustapp"
version = "0.1.0"
edition = "2024"
publish = false

[workspace]

[dependencies]
laravel-harmony-modules = { path = "$PWD/vendor/outafrica/laravel-harmony-modules/rust" }
$(grep '^laravel-rust ' Modules/.runtime/rust/Cargo.toml)
module-payments = { path = "$PWD/Modules/Payments" }
EOF
(cd "$rustapp" && cargo build -q)
case $DB_CONNECTION in
    sqlite) database_url="sqlite://$(python3 -c 'import sys, urllib.parse; print(urllib.parse.quote(sys.argv[1]))' "$DB_DATABASE")" ;;
    mysql) database_url="mysql://$DB_USERNAME:$DB_PASSWORD@$DB_HOST:$DB_PORT/$DB_DATABASE" ;;
    pgsql) database_url="postgres://$DB_USERNAME:$DB_PASSWORD@$DB_HOST:$DB_PORT/$DB_DATABASE?sslmode=disable" ;;
esac
(cd "$rustapp" && env -i PATH="$PATH" HOME="$HOME" RUST_APP="${CARGO_TARGET_DIR:-$rustapp/target}/debug/rustapp" \
    APP_BASE_PATH="$here" APP_ENV=local APP_KEY="$(sed -n 's/^APP_KEY=//p' "$here/.env")" \
    APP_URL=http://127.0.0.1:8797 SERVER_PORT=8797 MODULES_GO_PORT=8798 MODULES_PHP_PORT=8799 CACHE_STORE=database MODULES_GO_COMPANION="$MODULES_GO_COMPANION" \
    DATABASE_URL="$database_url" ${GOCOVERDIR:+GOCOVERDIR="$GOCOVERDIR"} ${LLVM_PROFILE_FILE:+LLVM_PROFILE_FILE="$LLVM_PROFILE_FILE"} \
    python3 "$e2e/rustapp.py")

if [ -n "$coverage" ]; then
    go tool covdata textfmt -i="$coverage/go" -o "$coverage/go.out"
    tools=$(rustc --print sysroot)/lib/rustlib/$(rustc -vV | sed -n 's/^host: //p')/bin
    "$tools/llvm-profdata" merge -sparse "$coverage"/rust/*.profraw -o "$work/rust.profdata"
    "$tools/llvm-cov" export -format=lcov -instr-profile="$work/rust.profdata" "$MODULES_RUST_COMPANION" > "$coverage/rust.lcov"
    echo "coverage written to $coverage"
fi
