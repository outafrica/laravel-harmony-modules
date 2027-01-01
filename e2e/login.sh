#!/bin/bash
# Checks the shared login of laravel-harmony, with the companions that module:make generates. It runs
# laravel-harmony's own tests: logins, logouts, "remember me", API tokens, attacks and rolling back
# modules by name, in every pair of languages. Their PHP app gets this checkout of the package instead
# of the commit it pins, and its Rust and Go modules move into generated ones.
#
#   e2e/login.sh                          SQLite
#   e2e/login.sh mysql pgsql-uuid redis   See databases.sh in laravel-harmony/e2e for the names
#
# LARAVEL_HARMONY is the folder of a laravel-harmony checkout. It starts its own database servers.
set -e
exec </dev/null
e2e=$(cd "$(dirname "$0")" && pwd)
harmony=${LARAVEL_HARMONY:-$e2e/../../laravel-harmony}
[ -d "$harmony/e2e" ] || { echo "Set LARAVEL_HARMONY to a checkout of github.com/outafrica/laravel-harmony"; exit 1; }
work=$(cd "$(mktemp -d "${TMPDIR:-/tmp}/login-e2e.XXXXXX")" && pwd -P)
trap 'rm -rf "$work"' EXIT
quietly() { "$@" > "$work/output" 2>&1 || { cat "$work/output"; exit 1; }; }

# Both packages as Composer gets them, with the changes that are staged, and laravel-harmony's tests.
mkdir "$work/modules" "$work/harmony" "$work/tests"
git -C "$e2e/.." archive "$(git -C "$e2e/.." write-tree)" | tar -x -C "$work/modules"
git -C "$harmony" archive "$(git -C "$harmony" write-tree)" | tar -x -C "$work/harmony"
(cd "$harmony" && git checkout-index -a --prefix="$work/tests/")

cd "$work/tests/e2e/app"
# Their Rust and Go modules and companions move out: module:make and module:companion make them again. Shop and
# the PHP companion stay, and so do their scripts, which already run on this package.
mkdir -p "$work/old/.runtime"
mv Modules/Payments Modules/Refunds Modules/Blog Modules/Comments "$work/old/"
mv Modules/.runtime/rust Modules/.runtime/go "$work/old/.runtime/"
rm composer.lock
composer config repositories.harmony "{\"type\": \"path\", \"url\": \"$work/harmony\", \"options\": {\"symlink\": false}}"
composer config repositories.modules "{\"type\": \"path\", \"url\": \"$work/modules\", \"options\": {\"symlink\": false}}"
cp .env.example .env
quietly composer require --no-interaction "outafrica/laravel-harmony-modules:@dev"
quietly php artisan key:generate
# Generated modules and companions name the releases of both packages on crates.io and the Go proxy, which may not be
# out yet, so Cargo and Go build these checkouts instead: each crate from where laravel-harmony's Rust app takes it,
# so that both get the same one. Go's replace lines go into each go.mod that a build or test starts from.
mkdir -p "$work/.cargo"
cat > "$work/.cargo/config.toml" <<EOF
[patch.crates-io]
laravel-harmony-modules = { path = "$PWD/vendor/outafrica/laravel-harmony-modules/rust" }
laravel-harmony = { path = "$work/tests/rust" }
EOF
local_go() {
    for folder in "$@"; do
        (cd "$folder" && go mod edit -replace "github.com/outafrica/laravel-harmony-modules/go=$work/modules/go" \
            -replace "github.com/outafrica/laravel-harmony/go=$work/harmony/go")
    done
}

# As when an app installs laravel-harmony later: module:companion connects what is there already.
mv vendor/outafrica/laravel-harmony/rust "$work/rust" && mv vendor/outafrica/laravel-harmony/go "$work/go"
quietly env SESSION_DRIVER=file php -r '
    require "vendor/autoload.php";
    $app = require "bootstrap/app.php";
    $app->booting(fn () => config(["auth.guards.web.driver" => "session"]));
    $kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
    $status = $kernel->call("module:make", ["name" => ["Payments"], "--lang" => "rust"]) + $kernel->call("module:make", ["name" => ["Blog"], "--lang" => "go"]);
    echo $kernel->output();
    exit($status);'
grep -q 'laravel-harmony = ' Modules/.runtime/rust/Cargo.toml && { echo "FAIL  the login was connected without its package"; exit 1; }
php artisan module:serve > "$work/output" 2>&1 && { echo "FAIL  it started without the shared login"; exit 1; }
mv "$work/rust" "$work/go" vendor/outafrica/laravel-harmony/
quietly php artisan module:companion
local_go Modules/.runtime/go Modules/Blog

# The modules of laravel-harmony's tests, in the generated ones.
rm Modules/Payments/database/migrations/*
cp "$work/old/Payments/database/migrations/"* Modules/Payments/database/migrations/
cp "$work/old/Payments/src/lib.rs" Modules/Payments/src/lib.rs
# laravel-harmony as module:companion gives it to the companion: the installed version.
grep '^laravel-harmony = ' Modules/.runtime/rust/Cargo.toml >> Modules/Payments/Cargo.toml
cat >> Modules/Payments/Cargo.toml <<'TOML'
serde = { version = "1", features = ["derive"] }
sha2 = "0.11"
tokio = { version = "1", features = ["time"] }
TOML
rm Modules/Blog/module.go
cp "$work/old/Blog/blog.go" Modules/Blog/
# Their second module in each language, whose migrations run before and after the first one's.
quietly php artisan module:make Refunds --lang=rust --plain --no-interaction
quietly php artisan module:make Comments --lang=go --plain --no-interaction
local_go Modules/Comments
cp "$work/old/Refunds/database/migrations/"* Modules/Refunds/database/migrations/
cp "$work/old/Refunds/src/lib.rs" Modules/Refunds/src/lib.rs
rm Modules/Comments/module.go
cp "$work/old/Comments/comments.go" Modules/Comments/
# Their serve.sh builds the Go companion with a plain go build, which needs every sum.
(cd Modules/.runtime/go && quietly go mod tidy)

../databases.sh "${@:-sqlite}"
(cd Modules/.runtime/rust && cargo fmt --check -p companion && cargo clippy -q -- -D warnings)
(cd Modules/.runtime/go && go vet . && test -z "$(gofmt -l .)")
echo "generated code is clean"
