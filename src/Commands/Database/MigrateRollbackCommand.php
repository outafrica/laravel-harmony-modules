<?php

namespace Nwidart\Modules\Commands\Database;

use Illuminate\Console\Prohibitable;
use Nwidart\Modules\Commands\BaseCommand;
use Nwidart\Modules\Contracts\ConfirmableCommand;
use Nwidart\Modules\Migrations\Migrator;
use Symfony\Component\Console\Input\InputOption;

class MigrateRollbackCommand extends BaseCommand implements ConfirmableCommand
{
    // Its own prohibition flag: BaseCommand's flag is shared by all its subclasses.
    use Prohibitable;

    /**
     * The console command name.
     *
     * @var string
     */
    protected $name = 'module:migrate-rollback';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Rollback the modules migrations.';

    /**
     * @param  string  $name
     */
    #[\Override]
    public function executeAction($name): void
    {
        $module = $this->getModuleModel($name);

        if (! $module->isPhp()) {
            // This command has already asked in production.
            $step = $this->option('step') === null ? [] : ['--step='.$this->option('step')];
            $this->runInCompanion($module, [...$step, '--force'], ['pretend', 'database', 'subpath']);

            return;
        }

        $steps = $this->option('step') === null ? null : (int) $this->option('step');
        $migrator = new Migrator($module, $this->getLaravel(), $this->option('subpath'));

        if (! $migrator->subpathExists()) {
            $this->components->error("Migration subpath [{$this->option('subpath')}] does not exist in module [{$module->getName()}].");
            $this->markAsFailed();

            return;
        }

        $database = $this->option('database');

        if (! empty($database)) {
            $migrator->setDatabase($database);
        }

        if ($this->option('pretend')) {
            $this->pretend($migrator->rollback(pretend: true, steps: $steps), $module->getName());

            return;
        }

        $migrated = $migrator->rollback(steps: $steps);

        if (count($migrated)) {
            foreach ($migrated as $migration) {
                $this->components->task("Rollback: <info>{$migration}</info>");
            }

            return;
        }

        $this->components->warn("Nothing to rollback on module <fg=cyan;options=bold>{$module->getName()}</>");

    }

    #[\Override]
    protected function canProceed(): bool
    {
        $step = $this->option('step');

        if ($step !== null && (! ctype_digit((string) $step) || (int) $step < 1)) {
            $this->components->error('--step must be a whole number, 1 or more.');

            return false;
        }

        return parent::canProceed();
    }

    /**
     * Show the SQL each migration would run, without running it.
     *
     * @param  array<string, array<int, string>>  $queries
     */
    protected function pretend(array $queries, string $module): void
    {
        if (empty($queries)) {
            $this->components->warn("Nothing to rollback on module <fg=cyan;options=bold>{$module}</>");

            return;
        }

        foreach ($queries as $migration => $sql) {
            $this->components->twoColumnDetail($migration);
            $this->components->bulletList($sql);
        }
    }

    #[\Override]
    public function getInfo(): ?string
    {
        return null;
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
            ['direction', 'd', InputOption::VALUE_OPTIONAL, 'The direction of ordering.', 'desc'],
            ['database', null, InputOption::VALUE_OPTIONAL, 'The database connection to use.'],
            ['pretend', null, InputOption::VALUE_NONE, 'Dump the SQL queries that would be run.'],
            ['step', null, InputOption::VALUE_REQUIRED, 'How many of each module\'s migrations to undo, instead of its latest batch.'],
            ['subpath', null, InputOption::VALUE_OPTIONAL, 'A migrations subdirectory, file, or glob pattern, relative to the module migrations directory'],
        ];
    }
}
