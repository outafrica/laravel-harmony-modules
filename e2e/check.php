<?php

// Migrates and rolls back one module at a time, and checks the tables and records after each step.
// run.sh runs it.

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

chdir($argv[1]);
require 'vendor/autoload.php';
(require 'bootstrap/app.php')->make(Kernel::class)->bootstrap();

$modules = [
    'Shop' => ['2026_12_12_080000_create_products_table' => 'products', '2026_12_12_120000_create_product_tags_table' => 'product_tags'],
    'Payments' => ['2026_12_12_100000_create_payments_table' => 'payments'],
    'Refunds' => ['2026_12_12_090000_create_refunds_table' => 'refunds', '2026_12_12_110000_create_refund_notes_table' => 'refund_notes'],
    'Blog' => ['2026_12_12_100001_create_posts_table' => 'posts'],
    'Comments' => ['2026_12_12_090001_create_comments_table' => 'comments', '2026_12_12_110001_create_comment_votes_table' => 'comment_votes'],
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

/** The modules' migrations that are recorded and whose table exists. Anything half done is an error. */
function ran(): array
{
    global $modules;
    $recorded = Schema::hasTable('migrations') ? DB::table('migrations')->pluck('migration')->all() : [];
    $ran = [];
    foreach (array_merge(...array_values($modules)) as $migration => $table) {
        if (in_array($migration, $recorded, true) !== Schema::hasTable($table)) {
            return ["half done: $migration"];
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
    $tables = array_merge(...array_map(fn ($name) => array_values($modules[$name]), $names));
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

[$output, $status] = artisan('module:migrate-rollback --all --step=2 --force');
check('--all rolls back every module, in every language', $status === 0 && ran() === [], $output.json_encode(ran()));
[$output, $status] = artisan('module:migrate --all --force');
check('--all migrates every module, in every language', $status === 0 && ran() === tables(...$names), $output.json_encode(ran()));

echo $failed ? "$failed failed\n" : "all passed\n";
exit($failed ? 1 : 0);
