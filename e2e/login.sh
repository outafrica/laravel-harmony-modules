#!/bin/bash
# Checks the shared login of laravel-harmony, with the companions that module:make generates. It runs
# laravel-harmony's own tests: logins, logouts, "remember me", API tokens, attacks and rolling back
# modules by name, in every pair of languages. Their PHP app gets this package, and its Rust and Go
# modules move into generated ones.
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
mkdir "$work/old"
mv Modules "$work/old/"
rm app/ForwardToModule.php routes/modules.php composer.lock
sed -i.bak '/routes\/modules.php/d' bootstrap/app.php
composer config repositories.harmony "{\"type\": \"path\", \"url\": \"$work/harmony\", \"options\": {\"symlink\": false}}"
composer config repositories.modules "{\"type\": \"path\", \"url\": \"$work/modules\", \"options\": {\"symlink\": false}}"
composer config allow-plugins.wikimedia/composer-merge-plugin true
cp .env.example .env
quietly composer require --no-interaction "outafrica/laravel-harmony-modules:@dev"
quietly php artisan key:generate
quietly php artisan vendor:publish --tag=config --provider='Nwidart\Modules\LaravelModulesServiceProvider'
sed -i.bak "s|'environment' => \[\]|'environment' => ['CARGO_TARGET_DIR' => env('CARGO_TARGET_DIR'), 'CARGO_PROFILE_DEV_DEBUG' => 'false', 'PROHIBIT_DESTRUCTIVE_COMMANDS' => env('PROHIBIT_DESTRUCTIVE_COMMANDS')]|" config/modules.php
# rollback.php sets these for each command: E2E_ENV=production, and PROHIBIT_DESTRUCTIVE_COMMANDS for every language.
sed -i.bak "s|'env' => env('APP_ENV', 'production')|'env' => env('E2E_ENV') ?: env('APP_ENV', 'production')|" config/app.php
perl -pi -e 's/^(\s*)DB::prohibitDestructiveCommands\((.*)\);$/$&\n$1\\Nwidart\\Modules\\Facades\\Module::prohibitDestructiveCommands($2);/' app/Providers/AppServiceProvider.php
# Their stand-ins for module:migrate and module:migrate-rollback. This package has the real ones.
printf '<?php\n' > routes/console.php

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

# The modules of laravel-harmony's tests, in the generated ones.
rm Modules/Payments/database/migrations/*
cp "$work/old/Modules/Payments/database/migrations/"* Modules/Payments/database/migrations/
sed 's|laravel::db::migrations!|laravel_harmony_modules::migrations!|; s|app.migrations().add(migrations());|migrations().register(app);|' "$work/old/Modules/Payments/src/lib.rs" > Modules/Payments/src/lib.rs
cat >> Modules/Payments/Cargo.toml <<'TOML'
laravel-harmony = { path = "../../vendor/outafrica/laravel-harmony/rust" }
serde = { version = "1", features = ["derive"] }
sha2 = "0.11"
tokio = { version = "1", features = ["time"] }
TOML
rm Modules/Blog/module.go
cp "$work/old/Modules/Blog/blog.go" Modules/Blog/
# Their second module in each language, whose migrations run before and after the first one's.
quietly php artisan module:make Refunds --lang=rust --plain --no-interaction
quietly php artisan module:make Comments --lang=go --plain --no-interaction
cp "$work/old/Modules/Refunds/database/migrations/"* Modules/Refunds/database/migrations/
sed 's|laravel::db::migrations!|laravel_harmony_modules::migrations!|; s|app.migrations().add(migrations());|migrations().register(app);|' "$work/old/Modules/Refunds/src/lib.rs" > Modules/Refunds/src/lib.rs
rm Modules/Comments/module.go
cp "$work/old/Modules/Comments/comments.go" Modules/Comments/
# Theirs give Laravel's db.Migration a Down, which only a branch of Laravel Go has. Ours give it in a
# Migrations method, as module:make writes them.
for file in Modules/Blog/blog.go Modules/Comments/comments.go; do
    grep -q 'Down:' "$file" || continue
    perl -0pi -e '
        my ($type) = /^type (\w+) struct/m;
        s/\tapp\.Migrations\((.*?)\)\n(?=\n|\t(?:app\.|return))//s or die "no app.Migrations in $ARGV\n";
        my $list = $1;
        s/db\.Migration/modules.Migration/g;
        $list =~ s/db\.Migration/modules.Migration/g;
        s|"go.laravel.com/db"|modules "github.com/outafrica/laravel-harmony-modules/go"|;
        $_ .= "\nfunc (*$type) Migrations() []modules.Migration {\n\treturn []modules.Migration{$list}\n}\n";
    ' "$file"
    gofmt -s -w "$file"
done

# Their scripts prepare and serve the app. These do it as the README of this package says.
cat > ../setup.sh <<'SH'
#!/bin/bash
set -e
cd "$(dirname "$0")/app"
[ "${HARMONY_USER_IDS:-number}" = number ] && export HARMONY_ALLOWED_USERS=${HARMONY_ALLOWED_USERS:-harmony_allowed_users}
touch database/database.sqlite
[ -f storage/oauth-private.key ] || php artisan passport:keys -q
php artisan migrate:fresh --seed --force -q
# Every module of a language in one batch, which rollback.php needs.
../serve.sh exec rust migrate --force
../serve.sh exec go migrate --force
SH
cat > ../serve.sh <<'SH'
#!/bin/bash
cd "$(dirname "$0")/app"
# "serve.sh exec rust migrate --force" runs a command in a companion as the app does, with no one to answer.
if [ "$1" = exec ]; then
    shift
    export APP_ENV=${E2E_ENV:-local}
    exec php -r '
        require "vendor/autoload.php";
        (require "bootstrap/app.php")->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $input = new Symfony\Component\Console\Input\ArrayInput([]);
        $input->setInteractive(false);
        exit(Nwidart\Modules\Companion::for($argv[1])->run(array_slice($argv, 2), $input, new Symfony\Component\Console\Output\ConsoleOutput));' -- "$@"
fi
php artisan module:serve & modules=$!
cd public
PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8700 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php & app=$!
trap 'kill $modules $(pgrep -P $app) $app; wait' EXIT
trap exit INT TERM
wait
SH
# forward.py has its own copy here, which run.sh uses.
printf '#!/bin/bash\necho "ok    see run.sh"\n' > ../forward.py
# Their stand-in says "no module" for a module that doesn't exist, and this package "does not exist".
sed -i.bak "s|'no module'|'does not exist'|" ../rollback.php
# Neither Laravel Rust 0.3.0 nor Laravel Go 0.5.0 can prohibit its own migrate:fresh. Their companions get
# that from branches of both, which this package doesn't build with, so that check doesn't run.
perl -0pi -e 's/    \[\$output, \$status\] = in\(\$language, \[.migrate:fresh.*?\n    check\(.*?\n//s or die "no migrate:fresh check in rollback.php\n"' ../rollback.php
export SANCTUM_EXPIRATION=600 # As in their serve.sh
../databases.sh "${@:-sqlite}"
(cd Modules/.runtime/rust && cargo fmt --check -p companion && cargo clippy -q -- -D warnings)
(cd Modules/.runtime/go && go vet . && test -z "$(gofmt -l .)")
echo "generated code is clean"
