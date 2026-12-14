<?php

namespace Nwidart\Modules\Tests\Commands;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Nwidart\Modules\Companion;
use Nwidart\Modules\Tests\BaseTestCase;

class ServeCommandTest extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'key', 'app.name' => 'My App', 'app.url' => 'https://example.test']);

        foreach (['rust' => 'Payments', 'go' => 'Blog'] as $language => $module) {
            config(["modules.companions.{$language}" => ['path' => base_path("modules/.runtime/{$language}"), 'port' => 8799, 'environment' => ['DATABASE_URL' => 'sqlite:///x']]]);
            $this->artisan('module:make', ['name' => [$module], '--lang' => $language, '--no-interaction' => true]);
        }
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory(base_path('modules/.runtime'));
        $this->artisan('module:delete', ['--all' => true, '--force' => true]);
        parent::tearDown();
    }

    private function companion(string $language, string $code, array $settings = []): void
    {
        config(["modules.companions.{$language}" => ['command' => [PHP_BINARY, '-r', $code, '--'], ...$settings] + config("modules.companions.{$language}")]);
    }

    public function test_it_runs_every_companion_until_one_stops_and_then_stops_the_others()
    {
        $file = base_path('modules/.runtime/stopped');
        $this->companion('rust', 'echo "args ", implode(" ", array_slice($argv, 1)), " env ", json_encode(getenv()); sleep(1); exit(3);');
        $this->companion('go', 'pcntl_async_signals(true); pcntl_signal(SIGTERM, function () { file_put_contents('.var_export($file, true).', "yes"); exit(0); }); while (true) { usleep(10000); }');

        $started = microtime(true);
        $this->assertNotSame(0, $this->artisan('module:serve'));
        $this->assertLessThan(8, microtime(true) - $started);
        $this->assertSame('yes', file_get_contents($file));

        $output = $this->app[Kernel::class]->output();
        $this->assertStringContainsString('args serve', $output);
        $this->assertStringContainsString('rust', $output);
        $this->assertStringContainsString('"SERVER_HOST":"127.0.0.1","SERVER_PORT":"8799"', $output);
        $this->assertStringContainsString('"MODULES_COMPANION_SECRET":"'.Companion::secret().'"', $output);
        // PHP, Rust and Go can't read each other's sessions, so each needs a cookie of its own.
        $this->assertStringContainsString('"SESSION_COOKIE":"my_app_rust_session"', $output);
    }

    public function test_it_can_run_one_language_and_builds_first()
    {
        $file = base_path('modules/.runtime/built');
        $this->companion('rust', 'exit(1);');
        $this->companion('go', 'echo file_get_contents('.var_export($file, true).'); exit(1);', ['build' => [PHP_BINARY, '-r', 'file_put_contents('.var_export($file, true).', "built first");']]);

        $this->artisan('module:serve', ['language' => ['go']]);
        $this->assertStringContainsString('built first', $this->app[Kernel::class]->output());
    }

    public function test_a_failed_build_stops_it()
    {
        $this->companion('rust', 'exit(0);');
        $this->companion('go', 'echo "started anyway";', ['build' => [PHP_BINARY, '-r', 'echo "does not compile"; exit(1);']]);

        $this->assertNotSame(0, $this->artisan('module:serve'));
        $output = $this->app[Kernel::class]->output();
        $this->assertStringContainsString('does not compile', $output);
        $this->assertStringNotContainsString('started anyway', $output);
    }

    public function test_it_says_when_there_is_nothing_to_run()
    {
        $this->artisan('module:delete', ['--all' => true, '--force' => true]);

        $this->assertNotSame(0, $this->artisan('module:serve'));
        $this->assertStringContainsString('--lang', $this->app[Kernel::class]->output());
    }
}
