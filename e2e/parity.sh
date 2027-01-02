#!/bin/bash
# Makes the same modules with PHP's module:make, in a Rust main app and in a Go main app, and checks that the modules
# and the companions are the same, but for the time in a migration's name and the command that comments name.
# Needs PHP, Composer, Rust and Go.
set -e
exec </dev/null
e2e=$(cd "$(dirname "$0")" && pwd)
work=$(mktemp -d "${TMPDIR:-/tmp}/modules-parity.XXXXXX")
trap 'rm -rf "$work"' EXIT

# The package as Composer gets it, with the changes that are staged.
package="$work/package"
mkdir "$package"
git -C "$e2e/.." archive "$(git -C "$e2e/.." write-tree)" | tar -x -C "$package"
. "$e2e/roots.sh"

# PHP: every module goes in a companion.
php_app="$work/php"
composer create-project -q --no-interaction --no-scripts laravel/laravel "$php_app" "^13.0"
(
    cd "$php_app"
    quietly() { "$@" > "$work/output" 2>&1 || { cat "$work/output"; exit 1; }; }
    composer config repositories.local "{\"type\": \"path\", \"url\": \"$package\", \"options\": {\"symlink\": false}}"
    composer config allow-plugins.wikimedia/composer-merge-plugin true
    composer config --json extra.merge-plugin.include '["Modules/*/composer.json"]'
    composer require -q --no-interaction --no-scripts "outafrica/laravel-harmony-modules:@dev"
    cp .env.example .env && php artisan key:generate -q
    quietly php artisan module:make Payments --lang=rust --no-interaction
    quietly php artisan module:make Refunds --lang=rust --plain --no-interaction
    quietly php artisan module:make Blog Type --lang=go --no-interaction
    quietly php artisan module:make Comments --lang=go --plain --no-interaction
)

# Rust: the modules in Rust are the app's own, and those in Go go in the Go companion.
rust_app="$work/rust"
rust_root "$rust_app"
make_in "$rust_app" Payments
make_in "$rust_app" Refunds --plain
make_in "$rust_app" Blog Type --lang=go
make_in "$rust_app" Comments --lang=go --plain

# Go: the modules in Go are the app's own, and those in Rust go in the Rust companion.
go_app="$work/go"
go_root "$go_app"
make_in "$go_app" Payments --lang=rust
make_in "$go_app" Refunds --lang=rust --plain
make_in "$go_app" Blog Type
make_in "$go_app" Comments --plain

failed=0
cd "$work"
for module in Payments Refunds Blog Type Comments; do
    python3 -I "$e2e/compare.py" "php/Modules/$module" "rust/Modules/$module" "go/Modules/$module" || failed=1
done
python3 -I "$e2e/compare.py" php/Modules/.runtime/go rust/Modules/.runtime/go || failed=1
python3 -I "$e2e/compare.py" php/Modules/.runtime/rust go/Modules/.runtime/rust || failed=1

# What each app lists as its own.
grep -q '^module-payments = { path = "Modules/Payments" }$' "$rust_app/Cargo.toml" && grep -q 'module_refunds::RefundsServiceProvider' "$rust_app/src/modules.rs" &&
    echo "ok    the Rust app lists Payments and Refunds" || { echo "FAIL  the Rust app's list"; cat "$rust_app/Cargo.toml" "$rust_app/src/modules.rs"; failed=1; }
grep -q '^replace modules/typemodule => ./Modules/Type$' "$go_app/go.mod" && grep -q 'Package: comments.New()' "$go_app/modules.go" &&
    echo "ok    the Go app lists Blog, Comments and Type" || { echo "FAIL  the Go app's list"; cat "$go_app/go.mod" "$go_app/modules.go"; failed=1; }

[ "$failed" = 0 ] && echo "module:make writes the same modules in PHP, Rust and Go"
exit "$failed"
