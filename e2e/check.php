<?php

// Migrates and rolls back one module at a time, and checks the tables and records after each step.
// run.sh runs it.

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

chdir($argv[1]);
require 'vendor/autoload.php';
(require 'bootstrap/app.php')->make(Kernel::class)->bootstrap();

// The table that each migration creates, in order.
$modules = [
    'Shop' => ['products', 'product_tags'],
    'Payments' => ['payment_items'],
    'Refunds' => ['refund_items', 'refund_notes'],
    'Blog' => ['blog_items'],
    'Comments' => ['comment_items', 'comment_votes'],
];
$failed = 0;

function check(string $what, bool $passed, string $detail = ''): void
{
    global $failed;
    echo $passed ? 'ok    ' : 'FAIL  ', $what, "\n", $passed ? '' : "$detail\n";
    $failed += $passed ? 0 : 1;
}

function artisan(string $command, array $environment = []): array
{
    $process = proc_open("php artisan $command", [['file', '/dev/null', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes, null, $environment + getenv());

    return [stream_get_contents($pipes[1]), proc_close($process)];
}

/** The tables that exist and whose migration is recorded. Anything half done is an error. */
function ran(): array
{
    global $modules;
    $recorded = Schema::hasTable('migrations') ? DB::table('migrations')->pluck('migration')->all() : [];
    $ran = [];
    foreach (array_merge(...array_values($modules)) as $table) {
        if ((preg_grep("/^[\\d_]+_create_{$table}_table$/", $recorded) !== []) !== Schema::hasTable($table)) {
            return ["half done: $table"];
        }
        if (Schema::hasTable($table)) {
            $ran[] = $table;
        }
    }
    sort($ran);

    return $ran;
}

function tables(string ...$names): array
{
    global $modules;
    $tables = array_merge(...array_map(fn ($name) => $modules[$name], $names));
    sort($tables);

    return $tables;
}

$names = array_keys($modules);
foreach ($names as $index => $name) {
    [$output, $status] = artisan("module:migrate $name", ['APP_ENV' => 'production']);
    check("$name: in production, module:migrate changes nothing when no one confirms", $status !== 0 && ran() === ($index ? tables(...array_slice($names, 0, $index)) : []), $output);
    [$output, $status] = artisan("module:migrate $name --force", ['APP_ENV' => 'production']);
    check("$name: module:migrate runs only its migrations", $status === 0 && ran() === tables(...array_slice($names, 0, $index + 1)), $output.json_encode(ran()));
}

foreach ($names as $name) {
    $others = array_values(array_diff($names, [$name]));
    [$output, $status] = artisan("module:migrate-rollback $name", ['APP_ENV' => 'production']);
    check("$name: in production, a rollback changes nothing when no one confirms", $status !== 0 && ran() === tables(...$names), $output);
    [$output, $status] = artisan("module:migrate-rollback $name --force", ['APP_ENV' => 'production']);
    check("$name: a rollback leaves the other modules", $status === 0 && ran() === tables(...$others), $output.json_encode(ran()));
    [$output, $status] = artisan("module:migrate-rollback $name --force");
    check("$name: a second rollback changes nothing", $status === 0 && ran() === tables(...$others), $output);
    [$output, $status] = artisan("module:migrate $name --force");
    check("$name: module:migrate runs them again", $status === 0 && ran() === tables(...$names), $output.json_encode(ran()));
    if (count($modules[$name]) === 2) {
        [$output, $status] = artisan("module:migrate-rollback $name --step=1");
        $left = array_values(array_diff(tables(...$names), [end($modules[$name])]));
        check("$name: --step=1 undoes only its last migration", $status === 0 && ran() === $left, $output.json_encode(ran()));
        artisan("module:migrate $name --force");
    }
}

foreach ($names as $name) {
    $others = array_values(array_diff($names, [$name]));
    [$output, $status] = artisan("module:migrate-status $name --json");
    $listed = array_column(json_decode($output, true)['modules'][0]['migrations'] ?? [], 'ran', 'name');
    check("$name: module:migrate-status --json lists its migrations as ran", $status === 0 && count($listed) === count($modules[$name]) && ! in_array(false, $listed, true), $output);
    [$output, $status] = artisan("module:migrate-reset $name --force");
    check("$name: module:migrate-reset undoes only its migrations", $status === 0 && ran() === tables(...$others), $output.json_encode(ran()));
    [$output, $status] = artisan("module:migrate-refresh $name --seed --force");
    check("$name: module:migrate-refresh --seed runs them again and seeds", $status === 0 && ran() === tables(...$names), $output.json_encode(ran()));
}

[$output, $status] = artisan('module:migrate-rollback --all --step=2 --force');
check('--all rolls back every module, in every language', $status === 0 && ran() === [], $output.json_encode(ran()));
[$output, $status] = artisan('module:migrate --all --force');
check('--all migrates every module, in every language', $status === 0 && ran() === tables(...$names), $output.json_encode(ran()));

// A PHP migration with the name of one of Blog's, in Go, would be taken as run.
$blog = basename((string) current(glob('Modules/Blog/database/migrations/*_create_blog_items_table.go')), '.go');
$copy = "Modules/Shop/database/migrations/{$blog}.php";
// Reset first: with the copy in place, Shop's reset would take Blog's record for its own.
artisan('module:migrate-reset Shop --force');
file_put_contents($copy, '<?php return new class extends Illuminate\\Database\\Migrations\\Migration {};');
[$output, $status] = artisan('module:migrate Shop --force');
check('Shop: a migration named like one in a Go module stops module:migrate', $status !== 0 && str_contains($output, "Module [Shop] and module [Blog] both have a migration named [{$blog}].") && ran() === array_values(array_diff(tables(...$names), $modules['Shop'])), $output.json_encode(ran()));
unlink($copy);
artisan('module:migrate Shop --force');

artisan('module:migrate-rollback Blog --force');
[$output, $status] = artisan('module:migrate Blog --seed --force');
check('Blog: module:migrate --seed migrates and seeds a Go module', $status === 0 && ran() === tables(...$names) && preg_match('/Database seeded|has no seeders/', $output) === 1, $output.json_encode(ran()));

[$output, $status] = artisan('module:exec go -- migrate:status');
check('module:exec runs a command of Laravel Go in the Go companion', $status === 0 && str_contains($output, $blog), $output);

foreach (['Payments' => 'payments', 'Blog' => 'blog'] as $name => $queue) {
    [$output, $status] = artisan("module:disable $name");
    check("$name: module:disable pauses its queue in its companion", $status === 0 && str_contains($output, ":{$queue}` paused."), $output);
    [$output, $status] = artisan("module:enable $name");
    check("$name: module:enable continues its queue", $status === 0 && str_contains($output, ":{$queue}`"), $output);
}

foreach (['Payments' => 'Refunds', 'Blog' => 'Comments'] as $name => $other) {
    artisan("module:migrate-rollback $name --force");
    [$output, $status] = artisan("module:delete $name --force");
    check("$name: module:delete deletes it", $status === 0 && ! is_dir("Modules/$name"), $output);
    [$output, $status] = artisan("module:migrate-rollback $other --force");
    check("$other: its companion still works without $name", $status === 0 && array_intersect(ran(), $modules[$other]) === [], $output.json_encode(ran()));
}

echo $failed ? "$failed failed\n" : "all passed\n";
exit($failed ? 1 : 0);
