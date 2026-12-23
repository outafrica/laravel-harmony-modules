<?php

namespace Nwidart\Modules\Tests\Activators;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Nwidart\Modules\Activators\DatabaseActivator;
use Nwidart\Modules\Contracts\ActivatorInterface;
use Nwidart\Modules\Tests\BaseTestCase;
use RuntimeException;

class DatabaseActivatorTest extends BaseTestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = base_path('modules_statuses_database_test.json');
        config(['modules.activators.database.statuses-file' => $this->file]);
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        (new Filesystem)->delete(glob(database_path('migrations/*_create_module_statuses_table.php')) ?: []);
        parent::tearDown();
    }

    private function migrate(): void
    {
        $this->assertSame(0, $this->artisan('module:statuses-table'));
        $migrations = glob(database_path('migrations/*_create_module_statuses_table.php'));
        $this->assertCount(1, $migrations);
        (require $migrations[0])->up();
    }

    private function module(string $name): TestModule
    {
        return new TestModule($this->app, $name, __DIR__.'/stubs/valid/Recipe');
    }

    public function test_it_keeps_statuses_in_the_table()
    {
        $this->migrate();
        $activator = new DatabaseActivator($this->app);

        $activator->enable($this->module('Blog'));
        $activator->disable($this->module('Shop'));

        $this->assertTrue($activator->hasStatus('Blog', true));
        $this->assertTrue($activator->hasStatus('blog', true));
        $this->assertTrue($activator->hasStatus('Shop', false));
        $this->assertTrue($activator->hasStatus('Unknown', false));
        $this->assertEquals([['name' => 'Blog', 'enabled' => 1], ['name' => 'Shop', 'enabled' => 0]], DB::table('module_statuses')->orderBy('name')->get(['name', 'enabled'])->map(fn ($row) => (array) $row)->all());

        // The copy for the Vite module loader.
        $this->assertSame(['Blog' => true, 'Shop' => false], json_decode(file_get_contents($this->file), true));
    }

    public function test_another_server_sees_a_change_at_its_next_request_or_job()
    {
        $this->migrate();
        $here = new DatabaseActivator($this->app);
        $there = new DatabaseActivator($this->app);
        $here->enable($this->module('Blog'));
        $this->assertTrue($there->hasStatus('Blog', true));

        $here->disable($this->module('Blog'));
        $this->assertTrue($there->hasStatus('Blog', true), 'It reads the table once per request, job or command.');

        event(new JobProcessing('database', new SyncJob($this->app, '{}', 'sync', 'default')));
        $this->assertTrue($there->hasStatus('Blog', false));

        $here->enable($this->module('Blog'));
        $there->refresh();
        $this->assertTrue($there->hasStatus('Blog', true));
    }

    public function test_letter_case_has_one_status()
    {
        $this->migrate();
        $activator = new DatabaseActivator($this->app);
        $activator->setActiveByName('blog', true);
        $activator->setActiveByName('BLOG', false);

        $this->assertSame(['BLOG' => false], $activator->getStatuses());
    }

    public function test_delete_and_reset()
    {
        $this->migrate();
        $activator = new DatabaseActivator($this->app);
        $activator->enable($this->module('Blog'));
        $activator->enable($this->module('Shop'));

        $activator->delete($this->module('blog'));
        $this->assertSame(['Shop' => true], $activator->getStatuses());

        $activator->reset();
        $this->assertSame([], $activator->getStatuses());
    }

    public function test_the_migration_keeps_the_statuses_of_the_file()
    {
        file_put_contents($this->file, json_encode(['Blog' => true, 'Shop' => false, 'blog' => false]));
        $this->migrate();

        $this->assertSame(['Blog' => true, 'Shop' => false], (new DatabaseActivator($this->app))->getStatuses());
    }

    public function test_before_the_table_exists_it_reads_the_file_and_says_how_to_make_the_table()
    {
        file_put_contents($this->file, json_encode(['Blog' => true]));
        $activator = new DatabaseActivator($this->app);

        $this->assertFalse(Schema::hasTable('module_statuses'));
        $this->assertTrue($activator->hasStatus('Blog', true));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Run [php artisan module:statuses-table] and [php artisan migrate]');
        $activator->disable($this->module('Blog'));
    }

    public function test_the_table_name_comes_from_the_config()
    {
        config(['modules.activators.database.table' => 'statuses_of_modules']);
        $this->assertSame(0, $this->artisan('module:statuses-table'));
        $migration = glob(database_path('migrations/*_create_statuses_of_modules_table.php'));
        $this->assertCount(1, $migration);
        (require $migration[0])->up();
        unlink($migration[0]);

        (new DatabaseActivator($this->app))->enable($this->module('Blog'));
        $this->assertSame(1, DB::table('statuses_of_modules')->count());
    }

    public function test_the_app_can_use_it()
    {
        $this->migrate();
        config(['modules.activator' => 'database']);
        $this->app->forgetInstance(ActivatorInterface::class);

        $this->assertInstanceOf(DatabaseActivator::class, $this->app->make(ActivatorInterface::class));
    }
}
