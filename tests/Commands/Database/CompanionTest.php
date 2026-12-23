<?php

namespace Nwidart\Modules\Tests\Commands\Database;

use Illuminate\Contracts\Console\Kernel;
use Nwidart\Modules\Contracts\RepositoryInterface;
use Nwidart\Modules\Facades\Module;
use Nwidart\Modules\Tests\BaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class CompanionTest extends BaseTestCase
{
    /** What the companion below writes down: its arguments, folder and environment. */
    private string $record;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createModule('Payments');
        $file = base_path('modules/Payments/module.json');
        file_put_contents($file, json_encode(['language' => 'rust'] + json_decode(file_get_contents($file), true)));
        $this->app[RepositoryInterface::class]->resetModules();

        $this->record = tempnam(sys_get_temp_dir(), 'companion');
        $this->companion('exit(0);');
    }

    protected function tearDown(): void
    {
        Module::prohibitDestructiveCommands(false);
        $this->app['env'] = 'testing';
        $this->app[RepositoryInterface::class]->delete('Payments');
        unlink($this->record);
        parent::tearDown();
    }

    /**
     * @param  array<string, array<int, string>>  $names  The migration names of its modules, which module:migrate asks for first.
     */
    private function companion(string $then, array $settings = [], array $names = []): void
    {
        $list = var_export(json_encode((object) $names), true);
        $write = 'if (($argv[1] ?? null) === "module:migration-names") { echo '.$list.'; exit(0); } file_put_contents('.var_export($this->record, true).', json_encode(["arguments" => array_slice($argv, 1), "folder" => getcwd(), "environment" => getenv()]));';

        config(['modules.companions.rust' => ['command' => [PHP_BINARY, '-r', $write.$then, '--'], 'environment' => ['DATABASE_URL' => 'sqlite:///test'], ...$settings]]);
    }

    private function recorded(string $key): mixed
    {
        return json_decode((string) file_get_contents($this->record), true)[$key] ?? null;
    }

    public static function commands(): array
    {
        return [
            'migrate' => ['module:migrate', [], ['module:migrate', 'Payments', '--no-interaction']],
            'migrate with --force' => ['module:migrate', ['--force' => true], ['module:migrate', 'Payments', '--force', '--no-interaction']],
            // module:seed goes to the companion after the migrate. It records the last one.
            'migrate with --seed' => ['module:migrate', ['--seed' => true], ['module:seed', 'Payments', '--no-interaction']],
            // This command asks in production itself, so the companion must not ask again.
            'rollback' => ['module:migrate-rollback', [], ['module:migrate-rollback', 'Payments', '--force', '--no-interaction']],
            'rollback with --step' => ['module:migrate-rollback', ['--step' => '2'], ['module:migrate-rollback', 'Payments', '--step=2', '--force', '--no-interaction']],
            'reset' => ['module:migrate-reset', [], ['module:migrate-reset', 'Payments', '--force', '--no-interaction']],
            'status' => ['module:migrate-status', [], ['module:migrate-status', 'Payments', '--no-interaction']],
            'seed' => ['module:seed', [], ['module:seed', 'Payments', '--no-interaction']],
            'seed with --class and --force' => ['module:seed', ['--class' => 'first_post', '--force' => true], ['module:seed', 'Payments', '--class=first_post', '--force', '--no-interaction']],
            // Made of reset and migrate, which go to the companion one after the other. It records the last one.
            'refresh' => ['module:migrate-refresh', [], ['module:migrate', 'Payments', '--force', '--no-interaction']],
            'refresh with --seed' => ['module:migrate-refresh', ['--seed' => true], ['module:seed', 'Payments', '--force', '--no-interaction']],
        ];
    }

    #[DataProvider('commands')]
    public function test_a_module_in_another_language_runs_the_command_in_its_companion(string $command, array $options, array $arguments)
    {
        $this->assertSame(0, $this->artisan($command, ['module' => ['payments'], '--no-interaction' => true, ...$options]));
        $this->assertSame($arguments, $this->recorded('arguments'));
    }

    public function test_a_program_in_the_companions_folder_runs_once()
    {
        $folder = sys_get_temp_dir().'/companion-'.getmypid();
        mkdir($folder);
        file_put_contents("{$folder}/companion", "#!/bin/sh\n[ \"\$1\" = module:migration-names ] && { echo '{}'; exit 0; }\necho run >> '{$folder}/runs'\n");
        chmod("{$folder}/companion", 0755);

        try {
            foreach (range(1, 5) as $ignored) {
                $this->companion('', ['command' => './companion', 'path' => $folder]);
                $this->artisan('module:migrate', ['module' => ['Payments'], '--no-interaction' => true]);
            }
            usleep(300000);
            $this->assertCount(5, file("{$folder}/runs"));
        } finally {
            array_map('unlink', glob("{$folder}/*"));
            rmdir($folder);
        }
    }

    public function test_the_companions_output_and_failure_come_back()
    {
        $this->companion('echo "from the companion"; exit(3);');

        $this->assertSame(1, $this->artisan('module:migrate', ['module' => ['Payments'], '--no-interaction' => true]));
        $this->assertStringContainsString('from the companion', $this->app[Kernel::class]->output());
    }

    public function test_a_companion_gets_its_own_environment_and_not_the_apps()
    {
        config(['app.key' => 'base64:key']);
        putenv('COMPANION_TEST_SECRET=leaked');
        $_ENV['COMPANION_TEST_SECRET'] = $_SERVER['COMPANION_TEST_SECRET'] = 'leaked';

        try {
            $this->companion('', ['path' => sys_get_temp_dir(), 'environment' => ['DATABASE_URL' => 'sqlite://test', 'EMPTY' => null]]);
            $this->artisan('module:migrate', ['module' => ['Payments'], '--no-interaction' => true]);
        } finally {
            putenv('COMPANION_TEST_SECRET');
            unset($_ENV['COMPANION_TEST_SECRET'], $_SERVER['COMPANION_TEST_SECRET']);
        }

        $environment = $this->recorded('environment');
        $this->assertSame('sqlite://test', $environment['DATABASE_URL']);
        $this->assertSame(getenv('PATH'), $environment['PATH']);
        $this->assertArrayNotHasKey('COMPANION_TEST_SECRET', $environment);
        $this->assertSame('testing', $environment['APP_ENV']);
        $this->assertSame('base64:key', $environment['APP_KEY']);
        $this->assertArrayNotHasKey('EMPTY', $environment);
        $this->assertSame(realpath(sys_get_temp_dir()), realpath($this->recorded('folder')));
    }

    public function test_a_companion_gets_the_apps_default_database()
    {
        config(['database.default' => 'shop', 'database.connections.shop' => ['driver' => 'mysql', 'host' => 'db', 'port' => 3306, 'database' => 'shop', 'username' => 'app', 'password' => 'p@ss']]);
        $this->companion('', ['environment' => []]);

        $this->assertSame(0, $this->artisan('module:migrate', ['module' => ['Payments'], '--no-interaction' => true]));
        $this->assertSame('mysql://app:p%40ss@db:3306/shop', $this->recorded('environment')['DATABASE_URL']);
    }

    public function test_a_database_the_companion_cannot_use_stops_the_command()
    {
        // The tests' own database is in memory.
        $this->companion('', ['environment' => []]);

        $this->assertSame(1, $this->artisan('module:migrate', ['module' => ['Payments'], '--no-interaction' => true]));
        $this->assertStringContainsString('DATABASE_URL', $this->app[Kernel::class]->output());
        $this->assertNull($this->recorded('arguments'));
    }

    public function test_a_companion_that_was_never_made_is_an_error()
    {
        $this->companion('', ['path' => base_path('modules/.runtime/nothing')]);

        $this->assertSame(1, $this->artisan('module:migrate', ['module' => ['Payments'], '--no-interaction' => true]));
        $this->assertStringContainsString('does not exist', $this->app[Kernel::class]->output());
    }

    public function test_status_as_json_has_what_the_companion_lists()
    {
        $migrations = [['name' => '2026_01_01_000000_create_payments_table', 'ran' => true, 'batch' => 2]];
        $this->companion('echo '.var_export(json_encode($migrations)."\n", true).'; fwrite(STDERR, "a warning\n");');

        $this->assertSame(0, $this->artisan('module:migrate-status', ['module' => ['Payments'], '--json' => true, '--no-interaction' => true]));
        $this->assertSame(['module:migrate-status', 'Payments', '--json', '--no-interaction'], $this->recorded('arguments'));
        $document = json_decode($this->app[Kernel::class]->output(), true);
        $this->assertSame([['name' => 'Payments', 'migrations' => $migrations]], $document['modules']);
    }

    public function test_status_as_json_fails_when_the_companion_does()
    {
        $this->companion('echo "not json"; exit(2);');

        $this->assertSame(1, $this->artisan('module:migrate-status', ['module' => ['Payments'], '--json' => true, '--no-interaction' => true]));
    }

    public function test_a_prohibited_reset_never_reaches_the_companion()
    {
        Module::prohibitDestructiveCommands();
        $this->assertSame(1, $this->artisan('module:migrate-reset', ['module' => ['Payments'], '--force' => true]));
        $this->assertSame(1, $this->artisan('module:migrate-refresh', ['module' => ['Payments'], '--force' => true]));

        $this->assertNull($this->recorded('arguments'));
    }

    public function test_a_prohibited_or_unconfirmed_rollback_never_reaches_the_companion()
    {
        $this->app['env'] = 'production';
        $this->assertSame(1, $this->artisan('module:migrate-rollback', ['module' => ['Payments'], '--no-interaction' => true]));

        Module::prohibitDestructiveCommands();
        $this->assertSame(1, $this->artisan('module:migrate-rollback', ['module' => ['Payments'], '--force' => true]));

        $this->assertNull($this->recorded('arguments'));
    }

    public static function unsupported(): array
    {
        return [
            'an option' => ['module:migrate', ['--pretend' => true], '--pretend'],
            'a rollback option' => ['module:migrate-rollback', ['--database' => 'tenant'], '--database'],
            'a reset option' => ['module:migrate-reset', ['--pretend' => true], '--pretend'],
            'a status option' => ['module:migrate-status', ['--database' => 'tenant'], '--database'],
            'a seed option' => ['module:seed', ['--database' => 'tenant'], '--database'],
        ];
    }

    #[DataProvider('unsupported')]
    public function test_what_a_companion_cannot_do_is_an_error(string $command, array $options, string $named)
    {
        $this->assertSame(1, $this->artisan($command, ['module' => ['Payments'], ...$options]));
        $output = $this->app[Kernel::class]->output();
        $this->assertStringContainsString($named, $output);
        $this->assertStringContainsString('rust', $output);
        $this->assertNull($this->recorded('arguments'));
    }

    public function test_a_migration_with_the_name_of_one_of_the_apps_stops_the_migrate()
    {
        $folder = sys_get_temp_dir().'/app-migrations-'.getmypid();
        @mkdir($folder);
        file_put_contents("{$folder}/2026_01_01_000000_create_payments_table.php", '<?php return new class extends Illuminate\Database\Migrations\Migration {};');
        $this->app['migrator']->path($folder);
        $this->companion('', [], ['Payments' => ['2026_01_01_000000_create_payments_table']]);

        try {
            $this->assertSame(1, $this->artisan('module:migrate', ['module' => ['Payments'], '--no-interaction' => true]));
        } finally {
            array_map('unlink', glob("{$folder}/*"));
            rmdir($folder);
        }

        $output = $this->app[Kernel::class]->output();
        $this->assertStringContainsString('Module [Payments] and the app both have a migration named [2026_01_01_000000_create_payments_table].', $output);
        $this->assertStringContainsString('Nothing was migrated.', $output);
        $this->assertNull($this->recorded('arguments'));
    }

    public function test_a_php_module_and_a_rust_module_with_one_migration_name_stop_the_migrate_of_either()
    {
        $this->createModule('Blog');
        file_put_contents(base_path('modules/Blog/database/migrations/2026_01_01_000000_create_payments_table.php'), '<?php return new class extends Illuminate\Database\Migrations\Migration {};');
        $this->companion('', [], ['Payments' => ['2026_01_01_000000_create_payments_table']]);

        try {
            $this->assertSame(1, $this->artisan('module:migrate', ['module' => ['Blog'], '--no-interaction' => true]));
            $this->assertStringContainsString('Module [Blog] and module [Payments] both have a migration named [2026_01_01_000000_create_payments_table].', $this->app[Kernel::class]->output());

            // With --all, nothing runs at all.
            $this->assertSame(1, $this->artisan('module:migrate', ['--all' => true, '--no-interaction' => true]));
            $this->assertStringContainsString('Module [Payments] and module [Blog]', $this->app[Kernel::class]->output());
            $this->assertNull($this->recorded('arguments'));
        } finally {
            $this->app[RepositoryInterface::class]->delete('Blog');
        }
    }

    public function test_two_modules_of_a_companion_with_one_migration_name_stop_the_migrate()
    {
        $this->companion('', [], ['Payments' => ['2026_01_01_000000_create_payments_table'], 'Refunds' => ['2026_01_01_000000_create_payments_table']]);

        $this->assertSame(1, $this->artisan('module:migrate', ['module' => ['Payments'], '--no-interaction' => true]));
        $this->assertStringContainsString('Module [Payments] and module [Refunds]', $this->app[Kernel::class]->output());
        $this->assertNull($this->recorded('arguments'));
    }

    public function test_a_companion_that_cannot_list_its_migrations_stops_the_migrate()
    {
        config(['modules.companions.rust.command' => [PHP_BINARY, '-r', 'echo "not json";']]);

        $this->assertSame(1, $this->artisan('module:migrate', ['module' => ['Payments'], '--no-interaction' => true]));
        $this->assertStringContainsString('The rust companion could not list the migrations of its modules.', $this->app[Kernel::class]->output());
    }

    public function test_exec_runs_any_command_in_the_companion_and_returns_its_exit_code()
    {
        $this->companion('exit(4);');

        $this->assertSame(4, $this->artisan('module:exec', ['language' => 'rust', 'arguments' => ['queue:work', '--tries=3'], '--no-interaction' => true]));
        $this->assertSame(['queue:work', '--tries=3', '--no-interaction'], $this->recorded('arguments'));
    }

    public function test_exec_refuses_a_language_without_a_companion()
    {
        $this->assertSame(1, $this->artisan('module:exec', ['language' => 'php', 'arguments' => ['about']]));
        $this->assertStringContainsString('There is no companion for [php]', $this->app[Kernel::class]->output());

        config(['modules.companions' => []]);
        $this->assertSame(1, $this->artisan('module:exec', ['language' => 'go', 'arguments' => ['about']]));
        $this->assertStringContainsString('modules.companions.go', $this->app[Kernel::class]->output());
        $this->assertNull($this->recorded('arguments'));
    }

    public function test_a_language_without_a_companion_is_an_error()
    {
        config(['modules.companions' => []]);

        $this->assertSame(1, $this->artisan('module:migrate', ['module' => ['Payments']]));
        $this->assertStringContainsString('modules.companions.rust', $this->app[Kernel::class]->output());
    }
}
