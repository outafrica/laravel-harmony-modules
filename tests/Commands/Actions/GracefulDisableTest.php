<?php

namespace Nwidart\Modules\Tests\Commands\Actions;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Nwidart\Modules\Contracts\ActivatorInterface;
use Nwidart\Modules\Tests\BaseTestCase;

class GracefulDisableTest extends BaseTestCase
{
    private string $calls;

    protected function setUp(): void
    {
        parent::setUp();
        $this->calls = base_path('companion-calls.log');
        @unlink($this->calls);

        foreach (['rust', 'go'] as $language) {
            config(["modules.companions.{$language}.path" => base_path("modules/.runtime/{$language}")]);
        }
        $this->companion();
        $this->artisan('module:make', ['name' => ['Payments'], '--lang' => 'rust', '--no-interaction' => true]);
        $this->artisan('module:make', ['name' => ['Shop'], '--no-interaction' => true]);

        config(['queue.default' => 'database', 'queue.connections.database' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default']]);
        Schema::create('jobs', function (Blueprint $table) {
            $table->id();
            $table->string('queue');
            $table->unsignedInteger('reserved_at')->nullable();
        });
        Sleep::fake();
    }

    protected function tearDown(): void
    {
        @unlink($this->calls);
        (new Filesystem)->deleteDirectory(base_path('modules/.runtime'));
        $this->artisan('module:delete', ['--all' => true, '--force' => true]);
        parent::tearDown();
    }

    /**
     * A companion that writes down each command and where it reads statuses, then exits with $status.
     */
    private function companion(int $status = 0): void
    {
        $script = 'file_put_contents(getenv("CALLS"), implode(" ", array_slice($argv, 1))." | ".getenv("MODULES_STATUSES").PHP_EOL, FILE_APPEND); exit('.$status.');';
        config(['modules.companions.rust.command' => [PHP_BINARY, '-r', $script, '--'], 'modules.companions.rust.environment' => ['CALLS' => $this->calls, 'DATABASE_URL' => 'sqlite:///test']]);
    }

    /** @return array<int, string> */
    private function calls(): array
    {
        return is_file($this->calls) ? file($this->calls, FILE_IGNORE_NEW_LINES) : [];
    }

    private function printed(): string
    {
        return $this->app[Kernel::class]->output();
    }

    public function test_disabling_pauses_the_modules_queue_and_enabling_continues_it()
    {
        $this->assertSame(0, $this->artisan('module:disable', ['module' => ['Payments']]));
        $this->assertSame(0, $this->artisan('module:enable', ['module' => ['Payments']]));

        $statuses = 'file:'.$this->app[ActivatorInterface::class]->getStatusesFilePath();
        $this->assertSame(["queue:pause payments --no-interaction | {$statuses}", "queue:continue payments --no-interaction | {$statuses}"], $this->calls());
    }

    public function test_a_php_module_has_no_companion_to_tell()
    {
        $this->assertSame(0, $this->artisan('module:disable', ['module' => ['Shop']]));
        $this->assertSame([], $this->calls());
    }

    public function test_the_module_is_disabled_even_when_its_queue_could_not_be_paused()
    {
        $this->companion(1);

        $this->assertSame(1, $this->artisan('module:disable', ['module' => ['Payments']]));
        $this->assertStringContainsString('The queue [payments] of module [Payments] could not be paused', $this->printed());
        $this->assertTrue($this->app['modules']->find('Payments')->isDisabled());

        $this->assertSame(1, $this->artisan('module:enable', ['module' => ['Payments']]));
        $this->assertStringContainsString('module:exec rust queue:continue payments', $this->printed());
    }

    public function test_wait_waits_for_running_requests_and_jobs()
    {
        config(['modules.companions.rust.timeout' => 30]);
        DB::table('jobs')->insert([['queue' => 'payments', 'reserved_at' => time()], ['queue' => 'payments', 'reserved_at' => null], ['queue' => 'other', 'reserved_at' => time()]]);
        $polls = 0;
        Sleep::whenFakingSleep(function () use (&$polls) {
            // The running job of Payments ends after the third second of polling.
            if (++$polls === 4) {
                DB::table('jobs')->where('queue', 'payments')->whereNotNull('reserved_at')->delete();
            }
        });

        $this->assertSame(0, $this->artisan('module:disable', ['module' => ['Payments'], '--wait' => true]));
        $printed = $this->printed();
        $this->assertStringContainsString('Waiting 30 seconds for requests that were already running.', $printed);
        $this->assertStringContainsString('The disabled modules have finished their work.', $printed);
        Sleep::assertSequence([Sleep::for(30)->seconds(), Sleep::for(1)->second(), Sleep::for(1)->second(), Sleep::for(1)->second()]);
    }

    public function test_wait_stops_after_the_timeout()
    {
        DB::table('jobs')->insert(['queue' => 'payments', 'reserved_at' => time()]);

        $this->assertSame(1, $this->artisan('module:disable', ['module' => ['Payments'], '--wait' => true, '--timeout' => 63]));
        $this->assertStringContainsString('Module [Payments] still runs 1 job after 63 seconds.', $this->printed());
        Sleep::assertSleptTimes(4);
    }

    public function test_wait_says_when_the_queue_cannot_tell()
    {
        config(['queue.connections.database.driver' => 'beanstalkd']);

        $this->assertSame(0, $this->artisan('module:disable', ['module' => ['Payments'], '--wait' => true]));
        $this->assertStringContainsString('cannot tell which jobs are running, so this does not wait for the jobs of module [Payments]', $this->printed());
    }

    public function test_without_wait_nothing_waits()
    {
        $this->artisan('module:disable', ['module' => ['Payments']]);
        Sleep::assertNeverSlept();
    }

    public function test_the_companion_reads_the_database_activators_table()
    {
        config(['modules.activator' => 'database', 'modules.activators.database.statuses-file' => base_path('statuses-test.json')]);
        $this->app->forgetInstance(ActivatorInterface::class);
        $this->artisan('module:statuses-table');
        (require glob(database_path('migrations/*_create_module_statuses_table.php'))[0])->up();
        array_map(unlink(...), glob(database_path('migrations/*_create_module_statuses_table.php')));

        $this->artisan('module:disable', ['module' => ['Payments']]);
        @unlink(base_path('statuses-test.json'));

        $this->assertSame(['queue:pause payments --no-interaction | table:module_statuses'], $this->calls());
    }
}
