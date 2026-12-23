<?php

namespace Nwidart\Modules\Commands\Database;

use Illuminate\Filesystem\Filesystem;
use Nwidart\Modules\Commands\BaseCommand;
use Nwidart\Modules\Exceptions\CompanionNotConfigured;
use Nwidart\Modules\Migrations\Migrator;
use Nwidart\Modules\Module;
use Nwidart\Modules\Support\Migrations\MigrationNames;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\NullOutput;

class MigrateCommand extends BaseCommand
{
    /**
     * The console command name.
     *
     * @var string
     */
    protected $name = 'module:migrate';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Migrate the migrations from the specified module or from all modules.';

    /**
     * @param  string  $name
     */
    #[\Override]
    public function executeAction($name): void
    {
        $module = $this->getModuleModel($name);

        $this->components->twoColumnDetail("Running Migration <fg=cyan;options=bold>{$module->getName()}</> Module");

        if (! $module->isPhp()) {
            if ($this->runInCompanion($module, $this->option('force') ? ['--force'] : [], ['pretend', 'database', 'subpath']) && $this->option('seed')) {
                $this->seed($module);
            }

            return;
        }

        $paths = $this->getMigrationPaths($module);

        if (is_null($paths)) {
            $this->markAsFailed();

            return;
        }

        $status = $this->call('migrate', array_filter([
            '--path' => $paths,
            '--database' => $this->option('database'),
            '--pretend' => $this->option('pretend'),
            '--force' => $this->option('force'),
            '--realpath' => true,
        ]));

        if ($status !== self::SUCCESS) {
            $this->markAsFailed();

            return;
        }

        if ($this->option('seed')) {
            $this->seed($module);
        }
    }

    /**
     * Stop before any module migrates when one of their migrations has the name of another's, in
     * any language, or of one of the app's. The second would be taken as already run.
     */
    #[\Override]
    protected function executeModules(): void
    {
        $output = $this->output->getOutput();

        try {
            // What a companion's build prints goes with the errors.
            $names = MigrationNames::collect($this->moduleRepository(), $this->laravel, $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : new NullOutput);
        } catch (CompanionNotConfigured|\RuntimeException $exception) {
            $this->components->error($exception->getMessage());
            $this->markAsFailed();

            return;
        }

        $clashes = array_merge(...array_map(
            fn ($name) => $names->clashes($this->getModuleModel($name)->getName()),
            array_values((array) $this->argument('module')),
        ));

        if ($clashes !== []) {
            foreach (array_unique($clashes) as $clash) {
                $this->components->error($clash);
            }

            $this->components->info('Nothing was migrated. Every database has one migrations table, where a second migration with a name that is already there would be taken as run. Rename one of them.');
            $this->markAsFailed();

            return;
        }

        parent::executeModules();
    }

    private function seed(Module $module): void
    {
        if ($this->call('module:seed', array_filter([
            'module' => $module->getName(),
            '--database' => $this->option('database'),
            '--force' => $this->option('force'),
        ])) !== self::SUCCESS) {
            $this->markAsFailed();
        }
    }

    /**
     * Get the migration paths of the module, or null when the given --subpath does not exist.
     *
     * @return array<int, string>|null
     */
    protected function getMigrationPaths(Module $module): ?array
    {
        $migrator = new Migrator($module, $this->getLaravel(), $this->option('subpath'));

        if ($subpath = $this->option('subpath')) {
            if (! $migrator->subpathExists()) {
                $this->components->error("Migration subpath [{$subpath}] does not exist in module [{$module->getName()}].");

                return null;
            }

            // a directory, a single migration file, or a glob pattern matching migration files
            $path = $migrator->getMigrationsPath();

            return is_dir($path) ? [$path] : $this->laravel->make(Filesystem::class)->glob($path);
        }

        // Always includes the module's own migration path, so a disabled module (whose
        // paths are not auto-registered) never falls back to migrating the whole app.
        return $migrator->getPaths();
    }

    /**
     * Get the console command options.
     *
     * @return array<int, array<int, mixed>>
     */
    #[\Override]
    protected function getOptions()
    {
        return [
            ['direction', 'd', InputOption::VALUE_OPTIONAL, 'The direction of ordering.', 'asc'],
            ['database', null, InputOption::VALUE_OPTIONAL, 'The database connection to use.'],
            ['pretend', null, InputOption::VALUE_NONE, 'Dump the SQL queries that would be run.'],
            ['force', null, InputOption::VALUE_NONE, 'Force the operation to run when in production.'],
            ['seed', null, InputOption::VALUE_NONE, 'Indicates if the seed task should be re-run.'],
            ['subpath', null, InputOption::VALUE_OPTIONAL, 'A migrations subdirectory, file, or glob pattern, relative to the module migrations directory'],
        ];
    }
}
