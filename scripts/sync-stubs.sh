#!/bin/sh
# Copies the stubs that module:make in a Rust or Go main app needs from src/Commands/stubs into rust/stubs and
# go/stubs. crates.io only packages files under rust/, and Go only embeds files under go/, so each gets its own copy.
# src/Commands/stubs stays the one to change: run this after changing one of these stubs, and commit the copies.
# It also copies resources/generator.json, which scripts/generator-data.php writes, as generator.json.
# CI runs it and fails when a copy differs.
set -eu
cd "$(dirname "$0")/.."

stubs='language-json.stub vite.stub assets/js/app.stub assets/sass/app.stub
rust/build.stub rust/cargo.stub rust/lib-plain.stub rust/lib.stub rust/migration-alter.stub rust/migration-drop.stub
rust/migration-plain.stub rust/migration.stub rust/seeders.stub
go/migration-alter.stub go/migration-create.stub go/migration-drop.stub go/migration-plain.stub go/migrations.stub
go/mod.stub go/module-plain.stub go/module.stub go/seeders.stub
companion/rust/cargo.stub companion/rust/gitignore.stub companion/rust/main.stub companion/rust/modules-login.stub
companion/rust/modules.stub
companion/go/gitignore.stub companion/go/main.stub companion/go/mod.stub companion/go/modules-login.stub
companion/go/modules.stub'

for package in rust go; do
    rm -rf "$package/stubs"
    for stub in $stubs; do
        mkdir -p "$package/stubs/$(dirname "$stub")"
        cp "src/Commands/stubs/$stub" "$package/stubs/$stub"
    done
    cp resources/generator.json "$package/stubs/generator.json"
done
