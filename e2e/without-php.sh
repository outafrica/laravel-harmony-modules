#!/bin/bash
# Makes modules with module:make in a Rust main app and in a Go main app, on a machine without PHP, builds both apps
# and serves a page of each module: one compiled into the app, and one in the companion that module:serve builds.
# Needs Rust and Go, and no php on the PATH.
set -e
exec </dev/null
if command -v php > /dev/null; then
    echo "php is on the PATH, at $(command -v php): this check is for a machine without PHP."
    exit 1
fi
e2e=$(cd "$(dirname "$0")" && pwd)
work=$(mktemp -d "${TMPDIR:-/tmp}/modules-without-php.XXXXXX")
trap 'rm -rf "$work"' EXIT

package="$work/package"
mkdir "$package"
git -C "$e2e/.." archive "$(git -C "$e2e/.." write-tree)" | tar -x -C "$package"
. "$e2e/roots.sh"
failed=0

# expect_no_php <folder>: module:make --lang=php says that it needs PHP, and writes nothing.
expect_no_php() {
    mkdir -p "$1/Modules/.runtime/php"
    if in_app "$1" ./app module:make Shop --lang=php > "$work/output" 2>&1; then
        echo "FAIL  $2: module:make --lang=php succeeded without PHP"; failed=1
    elif grep -q "PHP is not installed" "$work/output" && [ ! -e "$1/Modules/Shop" ]; then
        echo "ok    $2: module:make --lang=php says that it needs PHP"
    else
        echo "FAIL  $2: module:make --lang=php without PHP"; cat "$work/output"; failed=1
    fi
}

# Rust: Payments is compiled in, and Blog runs in the Go companion.
rust_app="$work/rust"
rust_root "$rust_app"
make_in "$rust_app" Payments
make_in "$rust_app" Blog --lang=go
local_go "$rust_app/Modules/.runtime/go"
expect_no_php "$rust_app" "the Rust app"
rust_main "$rust_app"
APP_SETTINGS=(SERVER_PORT=8801 MODULES_GO_PORT=8802)
in_app "$rust_app" python3 -I "$e2e/serve.py" "the Rust app" 8801 8802 "/payments=Payments works." "/blog=Blog works." || failed=1

# Go: Blog is compiled in, and Payments runs in the Rust companion.
go_app="$work/go"
go_root "$go_app"
make_in "$go_app" Blog
make_in "$go_app" Payments --lang=rust
expect_no_php "$go_app" "the Go app"
go_main "$go_app"
APP_SETTINGS=(SERVER_PORT=8803 MODULES_RUST_PORT=8804)
in_app "$go_app" python3 -I "$e2e/serve.py" "the Go app" 8803 8804 "/blog=Blog works." "/payments=Payments works." || failed=1

[ "$failed" = 0 ] && echo "module:make works in a Rust and a Go main app without PHP"
exit "$failed"
