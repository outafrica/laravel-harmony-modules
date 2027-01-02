# Empty Laravel Rust and Laravel Go main apps with this package, for parity.sh and without-php.sh, which source it.
# They build this checkout, as the package's release may not be out yet: Cargo through [patch.crates-io] in
# $work/.cargo/config.toml, and Go through a replace line in each go.mod that a build starts from. The files that
# module:make writes stay as a user would get them.
#
# Needs: $work (a new folder), $package (this checkout, as Composer or git archive leaves it).

# The versions this release writes by default, and the package's own.
default() { python3 -I -c 'import json, sys; print(json.load(open(sys.argv[1]))["versions"][sys.argv[2]])' "$package/resources/generator.json" "$1"; }
version=$(sed -n 's/^version = "\(.*\)"$/\1/p' "$package/rust/Cargo.toml" | head -1)

mkdir -p "$work/.cargo"
cat > "$work/.cargo/config.toml" <<EOF
[patch.crates-io]
laravel-harmony-modules = { path = "$package/rust" }
EOF
local_go() { for folder in "$@"; do (cd "$folder" && go mod edit -replace "github.com/outafrica/laravel-harmony-modules/go=$package/go"); done; }

# in_app <folder> <command>...: runs a command in a Rust or Go main app's folder, with only the app's own settings.
in_app() {
    folder=$1 && shift
    (cd "$folder" && env -i PATH="$PATH" HOME="$HOME" APP_ENV=local APP_KEY=base64:a2tra2tra2tra2tra2tra2tra2tra2tra2tra2tra2s= \
        APP_BASE_PATH="$folder" DATABASE_URL="sqlite://$folder/database.sqlite" ${CARGO_TARGET_DIR:+CARGO_TARGET_DIR="$CARGO_TARGET_DIR"} \
        ${APP_SETTINGS[@]+"${APP_SETTINGS[@]}"} "$@")
}

# rust_root <folder>: a Laravel Rust app whose Cargo.toml has the marks for its modules, built, as $folder/app.
# Its main.rs adds src/modules.rs when there is one, which module:make writes.
rust_root() {
    mkdir -p "$1/src" "$1/public" && touch "$1/database.sqlite"
    cat > "$1/Cargo.toml" <<EOF
[package]
name = "app"
version = "0.1.0"
edition = "2024"
rust-version = "$(default rust)"
publish = false

[dependencies]
laravel-harmony-modules = "${version%.*}"
laravel-rust = { version = "$(default laravel-rust)", features = ["database-sqlite"] }
# Your modules. module:make and module:delete keep the lines up to the end mark.
# End of your modules.
EOF
    rust_main "$1"
}

rust_main() {
    if [ -f "$1/src/modules.rs" ]; then
        cat > "$1/src/main.rs" <<'EOF'
mod modules;

fn main() -> std::process::ExitCode {
    laravel::Application::configure()
        .with_providers(|providers| {
            providers.add(modules::modules());
        })
        .run()
}
EOF
    else
        cat > "$1/src/main.rs" <<'EOF'
fn main() -> std::process::ExitCode {
    laravel::Application::configure()
        .with_providers(|providers| {
            providers.add(laravel_harmony_modules::Modules::default());
        })
        .run()
}
EOF
    fi
    (cd "$1" && cargo build -q)
    ln -sf "${CARGO_TARGET_DIR:-$1/target}/debug/app" "$1/app"
}

# go_root <folder>: a Laravel Go app, built, as $folder/app. Its main.go passes allModules() to modules.New when there
# is a modules.go, which module:make writes.
go_root() {
    mkdir -p "$1/public" && touch "$1/database.sqlite"
    cat > "$1/go.mod" <<EOF
module app

go $(default go)

require (
	github.com/outafrica/laravel-harmony-modules/go v$version
	go.laravel.com $(default laravel-go)
)
EOF
    local_go "$1"
    go_main "$1"
}

go_main() {
    if [ -f "$1/modules.go" ]; then list='allModules()...'; else list=''; fi
    cat > "$1/main.go" <<EOF
package main

import (
	modules "github.com/outafrica/laravel-harmony-modules/go"
	laravel "go.laravel.com"
	"go.laravel.com/db"
	"go.laravel.com/db/sqlite"
)

func main() {
	laravel.Run(laravel.Options{
		Drivers:  []db.Driver{sqlite.Driver},
		Packages: []laravel.Package{modules.New($list)},
	})
}
EOF
    (cd "$1" && go build -mod=mod -o app .)
}

# make_in <folder> <arguments>...: runs module:make in the app, from its folder, with only its own settings.
make_in() {
    folder=$1 && shift
    in_app "$folder" ./app module:make "$@" > "$work/output" 2>&1 ||
        { cat "$work/output"; return 1; }
}
